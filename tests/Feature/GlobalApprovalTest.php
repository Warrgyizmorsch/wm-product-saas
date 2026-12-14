<?php

namespace Tests\Feature;

use App\Core\Tenant\TenantContext;
use App\Domains\Inventory\Models\StockAdjustment;
use App\Domains\Inventory\Models\StockTransfer;
use App\Domains\Inventory\Models\Warehouse;
use App\Models\Access\Permission;
use App\Models\Access\Role;
use App\Models\Access\UserPermissionOverride;
use App\Models\Access\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private Tenant $tenantB;
    private User $ownerA;
    private User $salesExecA;
    private User $ownerB;
    private Warehouse $warehouseA;
    private Warehouse $warehouseA2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->tenantA = Tenant::create([
            'name' => 'Acme Minerals',
            'slug' => 'acme-mfg',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        $this->tenantB = Tenant::create([
            'name' => 'Beta Minerals',
            'slug' => 'beta-ind',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        app(TenantContext::class)->set($this->tenantA);
        $this->ownerA = $this->makeUser($this->tenantA, 'owner@acme.test', 'tenant_owner');
        $this->salesExecA = $this->makeUser($this->tenantA, 'sales@acme.test', 'sales_executive');

        $this->warehouseA = Warehouse::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Main Warehouse',
            'code' => 'WH-ACME-1',
            'status' => 'active',
        ]);
        $this->warehouseA2 = Warehouse::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Packing Warehouse',
            'code' => 'WH-ACME-2',
            'status' => 'active',
        ]);

        app(TenantContext::class)->set($this->tenantB);
        $this->ownerB = $this->makeUser($this->tenantB, 'owner@beta.test', 'tenant_owner');

        app(TenantContext::class)->set($this->tenantA);
        $this->withHeaders(['X-Tenant' => $this->tenantA->slug]);
    }

    private function makeUser(Tenant $tenant, string $email, ?string $roleSlug): User
    {
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password'),
        ]);

        if ($roleSlug !== null) {
            $role = Role::query()->whereNull('tenant_id')->where('slug', $roleSlug)->first();
            if ($role) {
                UserRole::create([
                    'user_id' => $user->id,
                    'role_id' => $role->id,
                    'tenant_id' => $tenant->id,
                ]);
            }
        }

        return $user;
    }

    /** @test */
    public function unauthenticated_user_cannot_access_the_approval_endpoint(): void
    {
        $this->getJson('/global-approvals')->assertStatus(401);
    }

    /** @test */
    public function strict_tenant_isolation_prevents_tenant_a_approvals_from_appearing_for_tenant_b_user(): void
    {
        app(TenantContext::class)->set($this->tenantA);

        StockAdjustment::create([
            'tenant_id' => $this->tenantA->id,
            'adjustment_number' => 'ADJ-ACME-001',
            'warehouse_id' => $this->warehouseA->id,
            'adjustment_date' => now()->toDateString(),
            'reason' => 'Opening verification',
            'status' => 'pending',
            'created_by' => $this->ownerA->id,
        ]);

        $this->actingAs($this->ownerA);
        $this->getJson('/global-approvals')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('items.0.title', 'ADJ-ACME-001');

        app(TenantContext::class)->set($this->tenantB);
        $this->withHeaders(['X-Tenant' => $this->tenantB->slug]);
        $this->actingAs($this->ownerB);

        $this->getJson('/global-approvals')
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('items', []);
    }

    /** @test */
    public function user_without_approval_permission_receives_zero_approvals(): void
    {
        app(TenantContext::class)->set($this->tenantA);

        StockAdjustment::create([
            'tenant_id' => $this->tenantA->id,
            'adjustment_number' => 'ADJ-ACME-002',
            'warehouse_id' => $this->warehouseA->id,
            'adjustment_date' => now()->toDateString(),
            'reason' => 'Stock recount',
            'status' => 'pending',
            'created_by' => $this->ownerA->id,
        ]);

        $this->actingAs($this->salesExecA);
        $this->getJson('/global-approvals')
            ->assertOk()
            ->assertJson(['count' => 0, 'items' => []]);
    }

    /** @test */
    public function current_approver_sees_pending_inventory_transfer_and_adjustment_approvals(): void
    {
        app(TenantContext::class)->set($this->tenantA);

        StockAdjustment::create([
            'tenant_id' => $this->tenantA->id,
            'adjustment_number' => 'ADJ-APPR-01',
            'warehouse_id' => $this->warehouseA->id,
            'adjustment_date' => now()->toDateString(),
            'reason' => 'Physical verification',
            'status' => 'pending',
            'created_by' => $this->ownerA->id,
        ]);

        StockTransfer::create([
            'tenant_id' => $this->tenantA->id,
            'transfer_number' => 'TRF-APPR-01',
            'from_warehouse_id' => $this->warehouseA->id,
            'to_warehouse_id' => $this->warehouseA2->id,
            'transfer_date' => now()->toDateString(),
            'status' => 'pending',
            'created_by' => $this->ownerA->id,
        ]);

        $this->actingAs($this->ownerA);
        $response = $this->getJson('/global-approvals');

        $response->assertOk()->assertJsonPath('count', 2);
        $types = array_column($response->json('items'), 'type');
        $this->assertContains('Stock Adjustment', $types);
        $this->assertContains('Stock Transfer', $types);
    }

    /** @test */
    public function user_with_permission_override_denial_cannot_see_the_approval(): void
    {
        app(TenantContext::class)->set($this->tenantA);

        StockAdjustment::create([
            'tenant_id' => $this->tenantA->id,
            'adjustment_number' => 'ADJ-OVERRIDE-01',
            'warehouse_id' => $this->warehouseA->id,
            'adjustment_date' => now()->toDateString(),
            'reason' => 'Cycle count',
            'status' => 'pending',
            'created_by' => $this->ownerA->id,
        ]);

        foreach (['inventory.adjustments.manage', 'inventory.stock.manage'] as $permName) {
            $perm = Permission::query()->where('name', $permName)->first();
            if ($perm) {
                UserPermissionOverride::create([
                    'user_id' => $this->ownerA->id,
                    'permission_id' => $perm->id,
                    'allowed' => false,
                    'tenant_id' => $this->tenantA->id,
                ]);
            }
        }

        $this->actingAs($this->ownerA);
        $this->getJson('/global-approvals')
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('items', []);
    }

    /** @test */
    public function maximum_header_result_limit_is_respected_while_count_reflects_total_actionable(): void
    {
        app(TenantContext::class)->set($this->tenantA);

        for ($i = 1; $i <= 7; $i++) {
            StockAdjustment::create([
                'tenant_id' => $this->tenantA->id,
                'adjustment_number' => "ADJ-BULK-00{$i}",
                'warehouse_id' => $this->warehouseA->id,
                'adjustment_date' => now()->toDateString(),
                'reason' => "Batch recount {$i}",
                'status' => 'pending',
                'created_by' => $this->ownerA->id,
            ]);
        }

        $this->actingAs($this->ownerA);
        $response = $this->getJson('/global-approvals');

        $response->assertOk();
        $this->assertEquals(7, $response->json('count'));
        $this->assertCount(5, $response->json('items'));
    }

    /** @test */
    public function returned_approval_urls_resolve_to_valid_existing_routes(): void
    {
        app(TenantContext::class)->set($this->tenantA);

        $adj = StockAdjustment::create([
            'tenant_id' => $this->tenantA->id,
            'adjustment_number' => 'ADJ-ROUTE-01',
            'warehouse_id' => $this->warehouseA->id,
            'adjustment_date' => now()->toDateString(),
            'reason' => 'Route verify',
            'status' => 'pending',
            'created_by' => $this->ownerA->id,
        ]);

        $this->actingAs($this->ownerA);
        $response = $this->getJson('/global-approvals');

        $response->assertOk()
            ->assertJsonPath('items.0.url', route('inventory.adjustments.show', $adj->id))
            ->assertJsonStructure([
                'count',
                'items' => [
                    '*' => ['module', 'type', 'title', 'subtitle', 'url', 'icon', 'time'],
                ],
            ]);
    }
}

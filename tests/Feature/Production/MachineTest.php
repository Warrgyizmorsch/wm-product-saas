<?php

namespace Tests\Feature\Production;

use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Production\Models\Machine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MachineTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private Tenant $tenantB;
    private User $adminA;
    private Warehouse $warehouseA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = Tenant::create([
            'name' => 'Tenant A',
            'slug' => 'tenant-a',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        $this->adminA = User::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Admin A',
            'email' => 'admina@example.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $this->warehouseA = Warehouse::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Plant 1 Warehouse',
            'code' => 'WH-PLANT-1',
            'status' => 'active',
        ]);

        $this->tenantB = Tenant::create([
            'name' => 'Tenant B',
            'slug' => 'tenant-b',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);
    }

    public function test_tenant_isolation_on_plants(): void
    {
        Machine::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Plant Tenant A',
            'code' => 'PLT-A',
            'status' => 'active',
        ]);

        Machine::create([
            'tenant_id' => $this->tenantB->id,
            'name' => 'Plant Tenant B',
            'code' => 'PLT-B',
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->adminA)
            ->withHeader('X-Tenant', 'tenant-a')
            ->get(route('production.plants.index'));

        $response->assertOk();
        $response->assertSee('Plant Tenant A');
        $response->assertDontSee('Plant Tenant B');
    }

    public function test_successful_plant_creation_with_default_warehouse_and_optional_capacity(): void
    {
        $response = $this->actingAs($this->adminA)
            ->withHeader('X-Tenant', 'tenant-a')
            ->post(route('production.plants.store'), [
                'name' => 'Raymond Mill Plant 1',
                'code' => 'PLT-RAY-1',
                'machine_type' => 'Grinding Mill',
                'default_warehouse_id' => $this->warehouseA->id,
                'status' => 'active',
            ]);

        $response->assertRedirect(route('production.plants.index'));
        $this->assertDatabaseHas('production_machines', [
            'tenant_id' => $this->tenantA->id,
            'default_warehouse_id' => $this->warehouseA->id,
            'name' => 'Raymond Mill Plant 1',
            'code' => 'PLT-RAY-1',
        ]);
    }

    public function test_cross_tenant_default_warehouse_is_rejected(): void
    {
        $foreignWarehouse = Warehouse::create([
            'tenant_id' => $this->tenantB->id,
            'name' => 'Foreign WH',
            'code' => 'WH-B',
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->adminA)
            ->withHeader('X-Tenant', 'tenant-a')
            ->post(route('production.plants.store'), [
                'name' => 'Bad Plant',
                'code' => 'PLT-BAD',
                'default_warehouse_id' => $foreignWarehouse->id,
                'status' => 'active',
            ]);

        $response->assertSessionHasErrors(['default_warehouse_id']);
    }

    public function test_bulk_status_and_delete_actions_on_plants(): void
    {
        $p1 = Machine::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Plant 1',
            'code' => 'PLT-1',
            'status' => 'inactive',
        ]);
        $p2 = Machine::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Plant 2',
            'code' => 'PLT-2',
            'status' => 'inactive',
        ]);

        $this->actingAs($this->adminA)
            ->withHeader('X-Tenant', 'tenant-a')
            ->post(route('production.plants.bulk-action'), [
                'action' => 'activate',
                'ids' => [$p1->id, $p2->id],
            ])
            ->assertRedirect();

        $this->assertEquals('active', $p1->refresh()->status);
        $this->assertEquals('active', $p2->refresh()->status);

        $this->actingAs($this->adminA)
            ->withHeader('X-Tenant', 'tenant-a')
            ->post(route('production.plants.bulk-action'), [
                'action' => 'deactivate',
                'ids' => [$p1->id, $p2->id],
            ])
            ->assertRedirect();

        $this->assertEquals('inactive', $p1->refresh()->status);
        $this->assertEquals('inactive', $p2->refresh()->status);

        $this->actingAs($this->adminA)
            ->withHeader('X-Tenant', 'tenant-a')
            ->post(route('production.plants.bulk-action'), [
                'action' => 'delete',
                'ids' => [$p1->id, $p2->id],
            ])
            ->assertRedirect();

        $this->assertSoftDeleted('production_machines', ['id' => $p1->id]);
        $this->assertSoftDeleted('production_machines', ['id' => $p2->id]);
    }

    public function test_plant_detail_page_renders_overview_and_daily_logs_section(): void
    {
        $plant = Machine::create([
            'tenant_id' => $this->tenantA->id,
            'default_warehouse_id' => $this->warehouseA->id,
            'name' => 'Jaw Crusher 01',
            'code' => 'PLT-CRUSH-01',
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->adminA)
            ->withHeader('X-Tenant', 'tenant-a')
            ->get(route('production.plants.show', $plant->id));

        $response->assertOk();
        $response->assertSee('Plant Overview');
        $response->assertSee('Jaw Crusher 01');
        $response->assertSee('PLT-CRUSH-01');
        $response->assertSee('Plant 1 Warehouse');
        $response->assertSee('Daily Production Logs');
    }
}

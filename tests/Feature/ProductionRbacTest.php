<?php

namespace Tests\Feature;

use App\Domains\CRM\Models\Customer;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Production\Models\Machine;
use App\Domains\Sales\Models\SalesOrder;
use App\Models\Access\Role;
use App\Models\Access\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionRbacTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $productionManager;
    private User $salesExecutive;
    private Product $product;
    private Uom $uom;
    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Test Tenant',
            'slug' => 'test-tenant',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        $this->seed(RbacSeeder::class);

        $this->productionManager = $this->createUserWithRole('pm@example.com', 'production_manager');
        $this->salesExecutive = $this->createUserWithRole('exec@example.com', 'sales_executive');

        $this->uom = Uom::create(['tenant_id' => $this->tenant->id, 'name' => 'Metric Ton', 'code' => 'MT']);
        $this->warehouse = Warehouse::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Main Godown',
            'code' => 'WH-MAIN',
            'status' => 'active',
        ]);
        $this->product = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Calcium Carbonate 25kg',
            'sku' => 'CALC-25',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'variation_type' => 'Single',
            'status' => 'active',
            'selling_price' => 5000,
            'cost_price' => 3000,
            'unit_cost' => 3000,
            'uom_id' => $this->uom->id,
        ]);
    }

    private function createUserWithRole(string $email, string $roleSlug): User
    {
        $user = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password'),
        ]);

        $role = Role::query()->whereNull('tenant_id')->where('slug', $roleSlug)->firstOrFail();

        UserRole::create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'tenant_id' => $this->tenant->id,
        ]);

        return $user;
    }

    /** @test */
    public function role_without_plant_manage_permission_cannot_create_plant(): void
    {
        $response = $this->actingAs($this->salesExecutive)
            ->withHeader('X-Tenant', 'test-tenant')
            ->get(route('production.plants.create'));

        $response->assertForbidden();
    }

    /** @test */
    public function production_manager_can_create_plant(): void
    {
        $response = $this->actingAs($this->productionManager)
            ->withHeader('X-Tenant', 'test-tenant')
            ->get(route('production.plants.create'));

        $response->assertOk();
    }

    /** @test */
    public function role_without_production_permission_cannot_access_daily_plant_logs_or_create_them(): void
    {
        $plant = Machine::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Mill Plant 1',
            'code' => 'PLANT-01',
            'status' => 'active',
        ]);

        $this->actingAs($this->salesExecutive)
            ->withHeader('X-Tenant', 'test-tenant')
            ->get(route('production.logs.index'))
            ->assertForbidden();

        $this->actingAs($this->salesExecutive)
            ->withHeader('X-Tenant', 'test-tenant')
            ->post(route('production.logs.store'), [
                'plant_id' => $plant->id,
                'log_date' => now()->toDateString(),
                'log_mode' => 'daily',
                'entries' => [
                    [
                        'product_id' => $this->product->id,
                        'supervisor_name' => 'Ramesh',
                        'running_hours' => 8,
                        'labor_type' => 'count',
                        'labor_value' => 5,
                        'produced_qty_mt' => 2.5,
                    ],
                ],
            ])
            ->assertForbidden();
    }

    /** @test */
    public function production_manager_can_access_simplified_production_screens(): void
    {
        $customer = Customer::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Acme Customer',
            'status' => 'active',
        ]);
        SalesOrder::create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'sales_order_number' => 'SO-RBAC-01',
            'order_date' => now()->toDateString(),
            'status' => 'Confirmed',
            'total_amount' => 10000,
        ]);

        $this->actingAs($this->productionManager)
            ->withHeader('X-Tenant', 'test-tenant')
            ->get(route('production.dashboard'))
            ->assertOk();

        $this->actingAs($this->productionManager)
            ->withHeader('X-Tenant', 'test-tenant')
            ->get(route('production.orders.index'))
            ->assertOk();

        $this->actingAs($this->productionManager)
            ->withHeader('X-Tenant', 'test-tenant')
            ->get(route('production.logs.index'))
            ->assertOk();

        $this->actingAs($this->productionManager)
            ->withHeader('X-Tenant', 'test-tenant')
            ->get(route('production.plants.index'))
            ->assertOk();

        $this->actingAs($this->productionManager)
            ->withHeader('X-Tenant', 'test-tenant')
            ->get(route('production.shifts.index'))
            ->assertOk();
    }

    /** @test */
    public function super_admin_has_access_to_all_production_routes(): void
    {
        $superAdmin = $this->createUserWithRole('superadmin@example.com', 'super_admin');

        foreach (['production.dashboard', 'production.orders.index', 'production.logs.index', 'production.plants.index', 'production.shifts.index'] as $routeName) {
            $this->actingAs($superAdmin)
                ->withHeader('X-Tenant', 'test-tenant')
                ->get(route($routeName))
                ->assertOk();
        }
    }
}

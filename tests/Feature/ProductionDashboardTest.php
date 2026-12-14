<?php

namespace Tests\Feature;

use App\Domains\CRM\Models\Customer;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\PlantProductionEntry;
use App\Domains\Production\Models\PlantProductionLog;
use App\Domains\Sales\Models\SalesOrder;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_dashboard_renders_metrics_blind_orders_and_daily_logs(): void
    {
        $tenant = Tenant::factory()->create(['plan' => 'enterprise']);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);

        $uom = Uom::create(['tenant_id' => $tenant->id, 'name' => 'Metric Ton', 'code' => 'MT']);
        $wh = Warehouse::create(['tenant_id' => $tenant->id, 'name' => 'Main Godown', 'code' => 'WH-1', 'status' => 'active']);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Quartz Powder 50kg',
            'sku' => 'QTZ-50',
            'type' => 'finished_good',
            'uom_id' => $uom->id,
            'bag_size_kg' => 50,
            'selling_price' => 4500,
        ]);

        $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Alpha Buyer', 'status' => 'active']);
        $so = SalesOrder::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'sales_order_number' => 'SO-PROD-2026-01',
            'order_date' => now()->toDateString(),
            'status' => 'Confirmed',
            'subtotal' => 84321.55,
            'total_amount' => 84321.55,
        ]);
        $so->items()->create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'warehouse_id' => $wh->id,
            'item_name' => $product->name,
            'quantity' => 10,
            'unit_price' => 8432.15,
            'amount' => 84321.55,
        ]);

        $plant = Machine::create([
            'tenant_id' => $tenant->id,
            'name' => 'Ball Mill Plant 1',
            'code' => 'PLANT-BM-1',
            'status' => 'active',
            'default_warehouse_id' => $wh->id,
        ]);

        $log = PlantProductionLog::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'log_date' => now()->toDateString(),
            'log_mode' => 'daily',
            'warehouse_id' => $wh->id,
            'created_by' => $user->id,
        ]);
        PlantProductionEntry::create([
            'tenant_id' => $tenant->id,
            'plant_production_log_id' => $log->id,
            'sales_order_id' => $so->id,
            'product_id' => $product->id,
            'supervisor_name' => 'Suresh Kumar',
            'running_hours' => 8,
            'units_consumed' => 150,
            'labor_type' => 'count',
            'labor_value' => 6,
            'produced_qty_mt' => 4.5,
            'bag_size_kg' => 50,
            'bags_count' => 90,
        ]);

        $response = $this->actingAs($user)
            ->withHeader('X-Tenant', $tenant->slug)
            ->get(route('production.dashboard'));

        $response->assertOk();
        $response->assertSee('Production Dashboard');
        $response->assertSee('SO-PROD-2026-01');
        $response->assertSee('Ball Mill Plant 1');
        $response->assertSee('4.5 MT');
        // Must stay blind to SO pricing/totals
        $response->assertDontSee('84,321');
        $response->assertDontSee('84321');
        $response->assertDontSee('8,432');
    }

    public function test_unauthenticated_user_is_redirected_from_production_dashboard(): void
    {
        $tenant = Tenant::factory()->create(['plan' => 'enterprise']);

        $this->withHeader('X-Tenant', $tenant->slug)
            ->get(route('production.dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_tenant_isolation_on_production_dashboard(): void
    {
        $tenantA = Tenant::factory()->create(['plan' => 'enterprise']);
        $tenantB = Tenant::factory()->create(['plan' => 'enterprise']);
        $userA = User::factory()->create(['tenant_id' => $tenantA->id, 'role' => 'admin']);

        $custB = Customer::create(['tenant_id' => $tenantB->id, 'name' => 'Beta Buyer', 'status' => 'active']);
        SalesOrder::create([
            'tenant_id' => $tenantB->id,
            'customer_id' => $custB->id,
            'sales_order_number' => 'SO-SECRET-BETA',
            'order_date' => now()->toDateString(),
            'status' => 'Confirmed',
            'total_amount' => 1000,
        ]);

        $response = $this->actingAs($userA)
            ->withHeader('X-Tenant', $tenantA->slug)
            ->get(route('production.dashboard'));

        $response->assertOk();
        $response->assertDontSee('SO-SECRET-BETA');
    }
}

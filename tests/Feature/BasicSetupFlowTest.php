<?php

namespace Tests\Feature;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Navigation\MenuBuilder;
use App\Core\Tenant\TenantContext;
use App\Domains\CRM\Models\Customer;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\PlantProductionLog;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\Sales\Models\DispatchOrder;
use App\Domains\Sales\Models\SalesOrder;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BasicSetupFlowTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Warehouse $warehouse;
    private Uom $mtUom;
    private Uom $kgUom;
    private Uom $bagUom;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create([
            'name' => 'Mineral Works Co',
            'slug' => 'mineral-works',
            'plan' => 'enterprise',
            'status' => 'active',
        ]);

        $this->admin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Plant Owner',
            'email' => 'owner@mineralworks.test',
            'role' => 'admin',
        ]);

        $this->warehouse = Warehouse::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Main Plant Godown',
            'code' => 'WH-MAIN',
            'status' => 'active',
            'is_default' => true,
        ]);

        $this->mtUom = Uom::create(['tenant_id' => $this->tenant->id, 'name' => 'Metric Tons', 'code' => 'MT']);
        $this->kgUom = Uom::create(['tenant_id' => $this->tenant->id, 'name' => 'Kilograms', 'code' => 'KG']);
        $this->bagUom = Uom::create(['tenant_id' => $this->tenant->id, 'name' => 'Bags', 'code' => 'Bag']);

        $this->customer = Customer::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Bharat Paints Pvt Ltd',
            'email' => 'purchase@bharatpaints.test',
            'status' => 'active',
        ]);
    }

    public function test_simplified_navigation_puts_do_and_transporters_in_sales_and_strips_extra_production_tabs(): void
    {
        $this->actingAs($this->admin);
        app(\App\Core\Tenant\TenantContext::class)->set($this->tenant);

        $builder = app(MenuBuilder::class);
        $flattenLabels = function (array $items): array {
            $labels = [];
            foreach ($items as $item) {
                $labels[] = $item['label'];
                foreach ($item['children'] ?? [] as $child) {
                    $labels[] = $child['label'];
                }
            }
            return $labels;
        };

        $salesLabels = $flattenLabels($builder->navigation($this->admin, 'sales.orders.index')['items']);
        $invLabels = $flattenLabels($builder->navigation($this->admin, 'inventory.products.index')['items']);
        $prodLabels = $flattenLabels($builder->navigation($this->admin, 'production.orders.index')['items']);

        $this->assertContains('Dispatch Orders', $salesLabels);
        $this->assertContains('Transporters Master', $salesLabels);
        $this->assertNotContains('Dispatch Orders', $invLabels);
        $this->assertNotContains('Transporters Master', $invLabels);

        $this->assertSame([
            'Production Dashboard',
            'Sales Orders to Produce',
            'Daily Plant Logs',
            'Plants',
            'Shifts',
        ], $prodLabels);
    }

    public function test_product_family_head_rolls_up_child_bags_in_mt_and_kg_and_is_excluded_from_sellable(): void
    {
        $headProduct = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Product A (Calcium Powder)',
            'sku' => 'PROD-A-HEAD',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'variation_type' => 'Variant',
            'is_family_head' => true,
            'uom_id' => $this->mtUom->id,
            'status' => 'active',
        ]);

        $child25 = Product::create([
            'tenant_id' => $this->tenant->id,
            'parent_id' => $headProduct->id,
            'name' => 'Product A - 25 kg Bags',
            'sku' => 'PROD-A-25',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'variation_type' => 'Single',
            'is_family_head' => false,
            'bag_size_kg' => 25,
            'uom_id' => $this->mtUom->id,
            'status' => 'active',
        ]);

        $child50 = Product::create([
            'tenant_id' => $this->tenant->id,
            'parent_id' => $headProduct->id,
            'name' => 'Product A - 50 kg Bags',
            'sku' => 'PROD-A-50',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'variation_type' => 'Single',
            'is_family_head' => false,
            'bag_size_kg' => 50,
            'uom_id' => $this->mtUom->id,
            'status' => 'active',
        ]);

        // 5 bags x 25kg = 125kg = 0.125 MT; 10 bags x 50kg = 500kg = 0.500 MT
        StockService::recordInflow($this->tenant->id, $child25->id, $this->warehouse->id, 0.125, 4000, 'Opening');
        StockService::recordInflow($this->tenant->id, $child50->id, $this->warehouse->id, 0.500, 4000, 'Opening');

        $headProduct->refresh();
        $child25->refresh();
        $child50->refresh();

        $this->assertEquals(5.0, $child25->bagsCount(0.125));
        $this->assertEquals(125.0, $child25->toKilograms(0.125));
        $this->assertEquals(10.0, $child50->bagsCount(0.500));
        $this->assertEquals(500.0, $child50->toKilograms(0.500));

        // Parent Head Product rolls up dynamically without holding direct stock
        $this->assertEquals(0.625, round((float) $headProduct->total_stock, 4));
        $this->assertEquals(625.0, $headProduct->toKilograms((float) $headProduct->total_stock));

        $sellableIds = Product::where('tenant_id', $this->tenant->id)->sellable()->pluck('id')->all();
        $this->assertNotContains($headProduct->id, $sellableIds);
        $this->assertContains($child25->id, $sellableIds);
        $this->assertContains($child50->id, $sellableIds);
    }

    public function test_blind_sales_order_production_queue_hides_rates_and_amounts(): void
    {
        $product = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Dolomite 50kg Pack',
            'sku' => 'DOLO-50',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'variation_type' => 'Single',
            'bag_size_kg' => 50,
            'uom_id' => $this->mtUom->id,
            'selling_price' => 8888,
            'status' => 'active',
        ]);

        $so = SalesOrder::create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'sales_order_number' => 'SO-BLIND-101',
            'order_date' => now()->toDateString(),
            'status' => 'Confirmed',
            'subtotal' => 83419.77,
            'tax' => 15015.56,
            'total_amount' => 98435.33,
        ]);

        $so->items()->create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouse->id,
            'item_name' => $product->name,
            'quantity' => 8.0,
            'unit_price' => 10427.47,
            'tax_rate' => 18,
            'amount' => 83419.77,
        ]);

        $indexResp = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->get(route('production.orders.index'));

        $indexResp->assertOk();
        $indexResp->assertSee('SO-BLIND-101');
        $indexResp->assertSee('Dolomite 50kg Pack');
        $indexResp->assertDontSee('83419');
        $indexResp->assertDontSee('83,419');
        $indexResp->assertDontSee('98435');
        $indexResp->assertDontSee('98,435');
        $indexResp->assertDontSee('10427');
        $indexResp->assertDontSee('10,427');

        $showResp = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->get(route('production.orders.show', $so->id));

        $showResp->assertOk();
        $showResp->assertSee('SO-BLIND-101');
        $showResp->assertSee('Dolomite 50kg Pack');
        $showResp->assertSee('8,000 kg');
        $showResp->assertSee('160 bags');
        $showResp->assertDontSee('10427');
        $showResp->assertDontSee('10,427');
        $showResp->assertDontSee('98435');
        $showResp->assertDontSee('98,435');
        $showResp->assertDontSee('83419');

        $jsonResp = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->getJson(route('production.logs.so-items', ['sales_order_id' => $so->id]));

        $jsonResp->assertOk();
        $first = $jsonResp->json('items.0');
        $this->assertArrayNotHasKey('unit_price', $first);
        $this->assertArrayNotHasKey('total_amount', $first);
        $this->assertEquals(8.0, (float) $first['ordered_qty_mt']);
    }

    public function test_daily_plant_production_log_updates_stock_auto_deducts_bags_and_reverses_on_delete(): void
    {
        $rawOre = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Raw Calcite Lumps',
            'sku' => 'RM-CALC',
            'type' => 'raw_material',
            'item_type' => 'Goods',
            'uom_id' => $this->mtUom->id,
            'cost_price' => 1200,
            'status' => 'active',
        ]);

        $emptyBag25 = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Empty 25 kg HDPE Bag',
            'sku' => 'PB-25',
            'type' => 'raw_material',
            'item_type' => 'Goods',
            'bag_size_kg' => 25,
            'uom_id' => $this->bagUom->id,
            'cost_price' => 12,
            'status' => 'active',
        ]);

        $head = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Calcite Powder Head',
            'sku' => 'CALC-HEAD',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'variation_type' => 'Variant',
            'is_family_head' => true,
            'uom_id' => $this->mtUom->id,
            'status' => 'active',
        ]);

        $child25 = Product::create([
            'tenant_id' => $this->tenant->id,
            'parent_id' => $head->id,
            'name' => 'Calcite Powder 25kg Bag',
            'sku' => 'CALC-25KG',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'bag_size_kg' => 25,
            'bag_product_id' => $emptyBag25->id,
            'uom_id' => $this->mtUom->id,
            'cost_price' => 3000,
            'selling_price' => 5500,
            'status' => 'active',
        ]);

        StockService::recordInflow($this->tenant->id, $rawOre->id, $this->warehouse->id, 20.0, 1200, 'Purchase');
        StockService::recordInflow($this->tenant->id, $emptyBag25->id, $this->warehouse->id, 100.0, 12, 'Purchase');

        $plant = Machine::create([
            'tenant_id' => $this->tenant->id,
            'default_warehouse_id' => $this->warehouse->id,
            'name' => 'Raymond Mill 1',
            'code' => 'PLANT-01',
            'status' => 'active',
        ]);

        $shift = ProductionShift::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Day Shift',
            'code' => 'DAY',
            'start_time' => '08:00',
            'end_time' => '20:00',
            'active' => true,
        ]);

        $so = SalesOrder::create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'sales_order_number' => 'SO-LOG-01',
            'order_date' => now()->toDateString(),
            'status' => 'Confirmed',
            'subtotal' => 27500,
            'total_amount' => 27500,
        ]);
        $soItem = $so->items()->create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $child25->id,
            'warehouse_id' => $this->warehouse->id,
            'item_name' => $child25->name,
            'quantity' => 5.0,
            'unit_price' => 5500,
            'amount' => 27500,
        ]);

        // Head Product cannot be produced directly
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('production.logs.store'), [
                'plant_id' => $plant->id,
                'log_date' => now()->toDateString(),
                'log_mode' => 'daily',
                'entries' => [
                    [
                        'product_id' => $head->id,
                        'supervisor_name' => 'Suresh',
                        'running_hours' => 6,
                        'units_consumed' => 120,
                        'labor_type' => 'count',
                        'labor_value' => 4,
                        'produced_qty_mt' => 1.0,
                    ],
                ],
            ])
            ->assertSessionHasErrors(['entries.0.product_id']);

        // Valid Shift Production Log: 0.125 MT => 5 bags auto deducted; 0.130 MT ore consumed
        $response = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('production.logs.store'), [
                'plant_id' => $plant->id,
                'log_date' => now()->toDateString(),
                'log_mode' => 'shift',
                'shift_id' => $shift->id,
                'warehouse_id' => $this->warehouse->id,
                'entries' => [
                    [
                        'sales_order_id' => $so->id,
                        'sales_order_item_id' => $soItem->id,
                        'product_id' => $child25->id,
                        'supervisor_name' => 'Mahesh',
                        'running_hours' => 8.5,
                        'units_consumed' => 210,
                        'labor_type' => 'cost',
                        'labor_value' => 3200,
                        'produced_qty_mt' => 0.125,
                        'packing_type' => 'Manual',
                        'bag_size_kg' => 25,
                        'raw_materials' => [
                            ['product_id' => $rawOre->id, 'quantity_mt' => 0.130],
                        ],
                    ],
                ],
            ]);

        $response->assertRedirect();
        $log = PlantProductionLog::latest('id')->firstOrFail();

        $this->assertEquals('shift', $log->log_mode);
        $entry = $log->entries->firstOrFail();
        $this->assertEquals('Mahesh', $entry->supervisor_name);
        $this->assertEquals(5.0, (float) $entry->bags_count);
        $this->assertEquals(5.0, (float) $entry->bag_qty_consumed);
        $this->assertEquals(210.0, (float) $entry->units_consumed);

        // Verify inventory movements
        $this->assertEquals(19.87, round(StockService::getAvailableStock($rawOre->id, $this->warehouse->id), 4));
        $this->assertEquals(95.0, round(StockService::getAvailableStock($emptyBag25->id, $this->warehouse->id), 4));
        $this->assertEquals(0.125, round(StockService::getAvailableStock($child25->id, $this->warehouse->id), 4));
        $this->assertEquals(0.125, round((float) $head->refresh()->total_stock, 4));
        $this->assertEquals(0.125, round((float) $soItem->refresh()->produced_qty, 4));

        // Deleting log reverses all stock movements and SO produced_qty
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->delete(route('production.logs.destroy', $log->id))
            ->assertRedirect(route('production.logs.index'));

        $this->assertEquals(20.0, round(StockService::getAvailableStock($rawOre->id, $this->warehouse->id), 4));
        $this->assertEquals(100.0, round(StockService::getAvailableStock($emptyBag25->id, $this->warehouse->id), 4));
        $this->assertEquals(0.0, round(StockService::getAvailableStock($child25->id, $this->warehouse->id), 4));
        $this->assertEquals(0.0, round((float) $soItem->refresh()->produced_qty, 4));
    }

    public function test_one_click_dispatch_order_deducts_stock_and_auto_creates_posted_invoice(): void
    {
        $fg = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Silica Flour 50kg Bag',
            'sku' => 'SIL-50',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'bag_size_kg' => 50,
            'uom_id' => $this->mtUom->id,
            'selling_price' => 4000,
            'cost_price' => 2500,
            'unit_cost' => 2500,
            'status' => 'active',
        ]);

        StockService::recordInflow($this->tenant->id, $fg->id, $this->warehouse->id, 10.0, 2500, 'Production');

        $so = SalesOrder::create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'sales_order_number' => 'SO-DISP-AUTO-01',
            'order_date' => now()->toDateString(),
            'status' => 'Confirmed',
            'tax_type' => 'item_wise_tax',
            'subtotal' => 20000,
            'tax' => 3600,
            'total_amount' => 23600,
        ]);

        $soItem = $so->items()->create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $fg->id,
            'warehouse_id' => $this->warehouse->id,
            'item_name' => $fg->name,
            'quantity' => 5.0,
            'unit_price' => 4000.0,
            'tax_rate' => 18.0,
            'amount' => 20000.0,
            'status' => 'Pending',
        ]);

        $response = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('sales.dispatches.store'), [
                'sales_order_id' => $so->id,
                'customer_id' => $this->customer->id,
                'dispatch_date' => now()->toDateString(),
                'vehicle_number' => 'RJ-14-GA-4567',
                'driver_name' => 'Vikram',
                'auto_dispatch' => 1,
                'items' => [
                    [
                        'sales_order_item_id' => $soItem->id,
                        'product_id' => $fg->id,
                        'warehouse_id' => $this->warehouse->id,
                        'quantity' => 5.0,
                    ],
                ],
            ]);

        $dispatch = DispatchOrder::latest('id')->firstOrFail();
        $response->assertRedirect(route('sales.dispatches.show', $dispatch->id));

        $dispatch->refresh();
        $so->refresh();
        $soItem->refresh();

        $this->assertEquals('Shipped', $dispatch->status);
        $this->assertEquals(5.0, round(StockService::getAvailableStock($fg->id, $this->warehouse->id), 4));

        // Auto-created invoice assertions
        $this->assertNotNull($dispatch->invoice_id);
        $invoice = $dispatch->invoice;
        $this->assertNotNull($invoice);
        $this->assertEquals('Posted', $invoice->status);
        $this->assertEquals($so->id, $invoice->sales_order_id);
        $this->assertEquals(20000.0, (float) $invoice->subtotal);
        $this->assertEquals(3600.0, (float) $invoice->tax_amount);
        $this->assertEquals(23600.0, (float) $invoice->total_amount);

        $this->assertEquals(5.0, (float) $soItem->invoiced_qty);
        $this->assertNotNull($dispatch->items->first()?->invoice_item_id);
        $this->assertEquals('Completed', $so->status);
    }

    public function test_branch_scoping_isolates_plants_products_warehouses_and_logs_with_nos_bags(): void
    {
        app(TenantContext::class)->set($this->tenant);

        $nosUom = Uom::create(['tenant_id' => $this->tenant->id, 'name' => 'Numbers', 'code' => 'NOS']);

        $rcm = Company::create(['tenant_id' => $this->tenant->id, 'company_name' => 'RCM', 'status' => 1]);
        $colorX = Company::create(['tenant_id' => $this->tenant->id, 'company_name' => 'ColorX', 'status' => 1]);

        $rcmBranch = Branch::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'name' => 'Default Branch', 'code' => 'RCM-DEF', 'status' => 1]);
        $cxBranch1 = Branch::create(['tenant_id' => $this->tenant->id, 'company_id' => $colorX->id, 'name' => 'Branch 1', 'code' => 'CX-B1', 'status' => 1]);

        $rcmWh = Warehouse::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'branch_id' => $rcmBranch->id, 'name' => 'RCM WH', 'code' => 'WH-RCM', 'status' => 'active']);
        $cxWh = Warehouse::create(['tenant_id' => $this->tenant->id, 'company_id' => $colorX->id, 'branch_id' => $cxBranch1->id, 'name' => 'ColorX B1 WH', 'code' => 'WH-CX1', 'status' => 'active']);

        $rcmPlant = Machine::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $rcm->id,
            'branch_id' => $rcmBranch->id,
            'default_warehouse_id' => $rcmWh->id,
            'name' => 'RCM Mill 1',
            'code' => 'RCM-M1',
            'status' => 'active',
        ]);
        $cxPlant = Machine::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $colorX->id,
            'branch_id' => $cxBranch1->id,
            'default_warehouse_id' => $cxWh->id,
            'name' => 'ColorX Mill 1',
            'code' => 'CX-M1',
            'status' => 'active',
        ]);

        $rcmOre = Product::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'branch_id' => $rcmBranch->id, 'name' => 'RCM Raw Material', 'sku' => 'RM-RCM-1', 'type' => 'raw_material', 'uom_id' => $this->mtUom->id, 'status' => 'active']);
        $rcmBag50 = Product::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'branch_id' => $rcmBranch->id, 'family' => 'PB', 'name' => 'Empty 50 kg Bag', 'sku' => 'PB-50-RCM', 'type' => 'raw_material', 'bag_size_kg' => 50, 'uom_id' => $nosUom->id, 'status' => 'active']);
        $cxBag50 = Product::create(['tenant_id' => $this->tenant->id, 'company_id' => $colorX->id, 'branch_id' => $cxBranch1->id, 'family' => 'PB', 'name' => 'Empty 50 kg Bag', 'sku' => 'PB-50-CX', 'type' => 'raw_material', 'bag_size_kg' => 50, 'uom_id' => $nosUom->id, 'status' => 'active']);

        $rcmHead = Product::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'branch_id' => $rcmBranch->id, 'name' => 'RCM Dolomite', 'sku' => 'FG-RCM-HEAD', 'type' => 'finished_good', 'is_family_head' => true, 'uom_id' => $this->mtUom->id, 'status' => 'active']);
        $rcmChild50 = Product::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'branch_id' => $rcmBranch->id, 'parent_id' => $rcmHead->id, 'name' => 'RCM Dolomite 50 kg', 'sku' => 'FG-RCM-50', 'type' => 'finished_good', 'bag_size_kg' => 50, 'bag_product_id' => $rcmBag50->id, 'uom_id' => $this->mtUom->id, 'status' => 'active']);

        StockService::recordInflow($this->tenant->id, $rcmOre->id, $rcmWh->id, 10.0, 1200, 'Seed Opening');
        StockService::recordInflow($this->tenant->id, $rcmBag50->id, $rcmWh->id, 100.0, 18, 'Seed Opening');
        StockService::recordInflow($this->tenant->id, $cxBag50->id, $cxWh->id, 100.0, 18, 'Seed Opening');

        // Active Company/Branch context strictly isolates Plants, Products, and Warehouses
        app(CompanyContext::class)->set($rcm);
        app(BranchContext::class)->set($rcmBranch);

        $this->assertEquals([$rcmPlant->id], Machine::query()->pluck('id')->all());
        $this->assertEquals([$rcmWh->id], Warehouse::query()->where('code', 'like', 'WH-%')->where('code', '!=', 'WH-MAIN')->pluck('id')->all());
        $this->assertEquals([$rcmBag50->id], Product::query()->where('sku', 'like', 'PB-50-%')->pluck('id')->all());

        app(CompanyContext::class)->set($colorX);
        app(BranchContext::class)->set($cxBranch1);
        $this->assertEquals([$cxPlant->id], Machine::query()->pluck('id')->all());
        $this->assertEquals([$cxBag50->id], Product::query()->where('sku', 'like', 'PB-50-%')->pluck('id')->all());

        app(CompanyContext::class)->clear();
        app(BranchContext::class)->clear();

        // Logging on RCM plant deducts RCM NOS empty bags (1.0 MT = 20 x 50 kg bags) and stamps RCM company/branch
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('production.logs.store'), [
                'plant_id' => $rcmPlant->id,
                'log_date' => now()->toDateString(),
                'log_mode' => 'daily',
                'warehouse_id' => $rcmWh->id,
                'entries' => [
                    [
                        'product_id' => $rcmChild50->id,
                        'supervisor_name' => 'Suresh RCM',
                        'running_hours' => 4.0,
                        'units_consumed' => 80,
                        'labor_type' => 'count',
                        'labor_value' => 5,
                        'produced_qty_mt' => 1.0,
                        'packing_type' => 'Machine',
                        'bag_size_kg' => 50,
                        'raw_materials' => [
                            ['product_id' => $rcmOre->id, 'quantity_mt' => 1.05],
                        ],
                    ],
                ],
            ])
            ->assertRedirect();

        $log = PlantProductionLog::latest('id')->firstOrFail();
        $this->assertEquals($rcm->id, $log->company_id);
        $this->assertEquals($rcmBranch->id, $log->branch_id);
        $this->assertEquals(80.0, round(StockService::getAvailableStock($rcmBag50->id, $rcmWh->id), 4));
        $this->assertEquals(100.0, round(StockService::getAvailableStock($cxBag50->id, $cxWh->id), 4));

        // Branch filter on Production Logs index separates RCM logs from ColorX Branch 1
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->get(route('production.logs.index', ['branch_id' => $rcmBranch->id]))
            ->assertOk()
            ->assertSee('RCM — Default Branch')
            ->assertSee('ColorX — Branch 1')
            ->assertSee('RCM Dolomite 50 kg');

        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->get(route('production.logs.index', ['branch_id' => $cxBranch1->id]))
            ->assertOk()
            ->assertDontSee('RCM Dolomite 50 kg')
            ->assertSee("No daily plant production logs recorded yet");
    }

    public function test_database_seeder_seeds_clean_rcm_and_colorx_master_data_and_drops_obsolete_tables(): void
    {
        foreach ([
            'projects',
            'leads',
            'quotations',
            'production_boms',
            'routings',
            'production_work_centers',
            'production_orders',
            'production_quality_inspections',
            'visitors',
            'visitor_passes',
            'payroll_runs',
            'payroll_payslips',
            'purchase_requisitions',
            'purchase_requisition_items',
            'purchase_rfqs',
            'stock_reservations',
            'product_families',
        ] as $droppedTable) {
            $this->assertFalse(Schema::hasTable($droppedTable), "Obsolete table [{$droppedTable}] should have been dropped.");
        }

        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $demoTenant = Tenant::query()->where('slug', config('tenancy.local_fallback_slug') ?: 'demo')->firstOrFail();
        app(TenantContext::class)->set($demoTenant);

        $superAdmins = User::withoutGlobalScopes()->where('tenant_id', $demoTenant->id)->get();
        $this->assertCount(1, $superAdmins);
        $this->assertEquals('admin@example.com', $superAdmins->first()->email);
        $this->assertEquals('super_admin', $superAdmins->first()->role);

        $rcm = Company::withoutGlobalScopes()->where('tenant_id', $demoTenant->id)->where('company_name', 'RCM')->firstOrFail();
        $colorX = Company::withoutGlobalScopes()->where('tenant_id', $demoTenant->id)->where('company_name', 'ColorX')->firstOrFail();
        $this->assertEquals(2, Company::withoutGlobalScopes()->where('tenant_id', $demoTenant->id)->count());

        $rcmBranches = Branch::withoutGlobalScopes()->where('tenant_id', $demoTenant->id)->where('company_id', $rcm->id)->get();
        $cxBranches = Branch::withoutGlobalScopes()->where('tenant_id', $demoTenant->id)->where('company_id', $colorX->id)->orderBy('code')->get();
        $this->assertCount(1, $rcmBranches);
        $this->assertCount(2, $cxBranches);

        $this->assertEquals(3, Machine::withoutGlobalScopes()->where('tenant_id', $demoTenant->id)->where('branch_id', $rcmBranches[0]->id)->count());
        $this->assertEquals(4, Machine::withoutGlobalScopes()->where('tenant_id', $demoTenant->id)->where('branch_id', $cxBranches[0]->id)->count());
        $this->assertEquals(3, Machine::withoutGlobalScopes()->where('tenant_id', $demoTenant->id)->where('branch_id', $cxBranches[1]->id)->count());

        $nosUom = Uom::withoutGlobalScopes()->where('tenant_id', $demoTenant->id)->whereRaw('LOWER(code) = ?', ['nos'])->firstOrFail();
        $mtUom = Uom::withoutGlobalScopes()->where('tenant_id', $demoTenant->id)->whereRaw('LOWER(code) = ?', ['mt'])->firstOrFail();

        foreach ([$rcmBranches[0], $cxBranches[0], $cxBranches[1]] as $branch) {
            $rms = Product::withoutGlobalScopes()
                ->where('tenant_id', $demoTenant->id)
                ->where('branch_id', $branch->id)
                ->where('type', 'raw_material')
                ->where('sku', 'like', 'RM-%')
                ->get();
            $this->assertCount(4, $rms);
            $this->assertTrue($rms->every(fn ($p) => $p->uom_id === $mtUom->id));

            $bags = Product::withoutGlobalScopes()
                ->where('tenant_id', $demoTenant->id)
                ->where('branch_id', $branch->id)
                ->where('sku', 'like', 'PB-%')
                ->with('uom')
                ->get();
            $this->assertCount(4, $bags);
            $this->assertTrue($bags->every(fn ($p) => $p->uom_id === $nosUom->id));
            $bag1000 = $bags->firstWhere('weight', 1000.0);
            $this->assertNotNull($bag1000);
            $this->assertStringContainsString('100 NOS', $bag1000->formatStockBreakdown());
            $this->assertStringNotContainsString('MT', $bag1000->formatStockBreakdown());

            $heads = Product::withoutGlobalScopes()
                ->where('tenant_id', $demoTenant->id)
                ->where('branch_id', $branch->id)
                ->where('type', 'finished_good')
                ->where('is_family_head', true)
                ->get();
            $this->assertCount(5, $heads);
            $this->assertEquals(3.5, round((float) $heads->first()->total_stock, 4));
            $this->assertEquals('Weight', $heads->first()->attributes_config[0]['name'] ?? null);

            $children = Product::withoutGlobalScopes()
                ->where('tenant_id', $demoTenant->id)
                ->where('branch_id', $branch->id)
                ->where('type', 'finished_good')
                ->where('is_family_head', false)
                ->whereNotNull('parent_id')
                ->get();
            $this->assertCount(20, $children);
            $this->assertTrue($children->every(fn ($p) => $p->uom_id === $mtUom->id && $p->bag_product_id !== null && (float) $p->weight > 0));
        }

        // No sales/purchase/accounting transactions seeded
        foreach (['sales_orders', 'invoices', 'dispatch_orders', 'purchase_orders', 'vendor_bills', 'journals'] as $txTable) {
            $this->assertEquals(0, DB::table($txTable)->where('tenant_id', $demoTenant->id)->count(), "Expected 0 rows in [{$txTable}].");
        }
    }

    public function test_creating_variant_product_with_weight_attribute_auto_matches_nos_empty_bag_and_shows_clean_ui(): void
    {
        app(TenantContext::class)->set($this->tenant);
        $nosUom = Uom::create(['tenant_id' => $this->tenant->id, 'name' => 'Numbers', 'code' => 'NOS']);

        $emptyBag25 = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Empty 25 kg Bag',
            'sku' => 'PB-25-TEST',
            'type' => 'raw_material',
            'uom_id' => $nosUom->id,
            'weight' => 25,
            'weight_unit' => 'kg',
            'status' => 'active',
        ]);
        StockService::recordInflow($this->tenant->id, $emptyBag25->id, $this->warehouse->id, 100.0, 12, 'Seed Opening');

        $this->assertSame('100 NOS (25 kg capacity)', $emptyBag25->refresh()->formatStockBreakdown());

        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('inventory.products.store'), [
                'name' => 'Calcite Powder',
                'variation_type' => 'Variant',
                'supplier_method' => 'manufacture',
                'type' => 'finished_good',
                'uom_id' => $this->mtUom->id,
                'selling_price' => 6000,
                'cost_price' => 3500,
                'attributes' => [
                    ['name' => 'Color', 'options' => ['White']],
                    ['name' => 'Weight', 'options' => ['25kg']],
                ],
                'variants' => [
                    [
                        'attributes' => 'Color: White, Weight: 25kg',
                        'sku' => 'CALC-WHT-25',
                        'selling_price' => 6200,
                        'cost_price' => 3600,
                        'opening_stock' => 2.0,
                        'reorder_point' => 0.5,
                    ],
                ],
            ])
            ->assertRedirect(route('inventory.products.index'));

        $variant = Product::where('sku', 'CALC-WHT-25')->firstOrFail();
        $this->assertEquals(25.0, (float) $variant->weight);
        $this->assertEquals($emptyBag25->id, $variant->resolveEmptyBagProduct()?->id);

        // Grouped vs All SKUs view mode on products index & Edit no hardcoded Red/Blue fallback
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->get(route('inventory.products.index', ['view' => 'all']))
            ->assertOk()
            ->assertSee('CALC-WHT-25')
            ->assertSee('100 NOS (25 kg capacity)');

        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->get(route('inventory.products.create'))
            ->assertOk()
            ->assertDontSee('value="Red"')
            ->assertDontSee('value="Blue"');
    }
}

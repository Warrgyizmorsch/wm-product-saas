<?php

namespace Tests\Feature;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Navigation\MenuBuilder;
use App\Core\Tenant\TenantContext;
use App\Domains\Accounting\Models\AccountingPeriod;
use App\Domains\Accounting\Models\ChartOfAccount;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Accounting\Models\Journal;
use App\Domains\CRM\Models\Customer;
use App\Domains\Purchase\Models\Vendor;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Services\VendorBillService;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Services\DispatchOrderService;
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
        $transporterLabels = $flattenLabels($builder->navigation($this->admin, 'transporters.index')['items']);
        $invLabels = $flattenLabels($builder->navigation($this->admin, 'inventory.products.index')['items']);
        $prodLabels = $flattenLabels($builder->navigation($this->admin, 'production.orders.index')['items']);

        $this->assertContains('Dispatch Orders', $salesLabels);
        $this->assertNotContains('Transporters Master', $salesLabels);
        $this->assertContains('Transporters Master', $transporterLabels);
        $this->assertNotContains('Dispatch Orders', $invLabels);
        $this->assertNotContains('Transporters Master', $invLabels);

        $this->assertSame([
            'Production Dashboard',
            'Sales Orders to Produce',
            'Daily Plant Logs',
            'Cost Report',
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
                        'raw_materials' => [
                            ['product_id' => $rawOre->id, 'quantity_mt' => 1.0],
                        ],
                    ],
                ],
            ])
            ->assertSessionHasErrors(['entries.0.bag_size_kg']);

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

    private function seedBasicCoaForCompany(int $tenantId, int $companyId, int $branchId): void
    {
        $accounts = [
            ['code' => '1100', 'name' => 'Accounts Receivable', 'type' => 'Asset', 'normal_balance' => 'debit'],
            ['code' => '1200', 'name' => 'Inventory', 'type' => 'Asset', 'normal_balance' => 'debit'],
            ['code' => '1310', 'name' => 'GST Input Credit', 'type' => 'Asset', 'normal_balance' => 'debit'],
            ['code' => '2010', 'name' => 'Accounts Payable', 'type' => 'Liability', 'normal_balance' => 'credit'],
            ['code' => '2100', 'name' => 'Duties and Taxes', 'type' => 'Liability', 'normal_balance' => 'credit'],
            ['code' => '2200', 'name' => 'GST Output Payable', 'type' => 'Liability', 'normal_balance' => 'credit'],
            ['code' => '4000', 'name' => 'Sales Revenue', 'type' => 'Revenue', 'normal_balance' => 'credit'],
            ['code' => '5000', 'name' => 'Cost of Goods Sold', 'type' => 'Expense', 'normal_balance' => 'debit'],
        ];

        foreach ($accounts as $acc) {
            ChartOfAccount::withoutGlobalScopes()->firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'code' => $acc['code'],
                ],
                [
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'name' => $acc['name'],
                    'type' => $acc['type'],
                    'normal_balance' => $acc['normal_balance'],
                    'is_active' => true,
                ]
            );
        }

        $fy = FiscalYear::withoutGlobalScopes()->firstOrCreate(
            [
                'tenant_id' => $tenantId,
                'name' => 'FY ' . now()->year . ' C' . $companyId,
            ],
            [
                'company_id' => $companyId,
                'start_date' => now()->startOfYear(),
                'end_date' => now()->endOfYear(),
                'status' => 'open',
            ]
        );

        AccountingPeriod::withoutGlobalScopes()->firstOrCreate(
            [
                'tenant_id' => $tenantId,
                'fiscal_year_id' => $fy->id,
                'name' => now()->format('F Y') . ' C' . $companyId,
            ],
            [
                'company_id' => $companyId,
                'period_number' => now()->month,
                'start_date' => now()->startOfMonth(),
                'end_date' => now()->endOfMonth(),
                'status' => 'open',
            ]
        );
    }

    public function test_inter_company_sales_invoice_requires_target_branch_and_auto_creates_posted_vendor_bill_with_single_deduction(): void
    {
        app(TenantContext::class)->set($this->tenant);

        $rcm = Company::create(['tenant_id' => $this->tenant->id, 'company_name' => 'RCM', 'company_code' => 'RCM', 'is_active' => true]);
        $rcmBranch = Branch::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'name' => 'Default Branch', 'code' => 'RCM-DEF', 'is_default' => true]);
        $rcmWh = Warehouse::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'branch_id' => $rcmBranch->id, 'name' => 'RCM Godown', 'code' => 'WH-RCM', 'is_active' => true]);

        $colorX = Company::create(['tenant_id' => $this->tenant->id, 'company_name' => 'ColorX', 'company_code' => 'CLX', 'is_active' => true]);
        $clxB1 = Branch::create(['tenant_id' => $this->tenant->id, 'company_id' => $colorX->id, 'name' => 'Branch 1', 'code' => 'CLX-B1', 'is_default' => true]);
        $clxB2 = Branch::create(['tenant_id' => $this->tenant->id, 'company_id' => $colorX->id, 'name' => 'Branch 2', 'code' => 'CLX-B2', 'is_default' => false]);
        Warehouse::create(['tenant_id' => $this->tenant->id, 'company_id' => $colorX->id, 'branch_id' => $clxB1->id, 'name' => 'ColorX B1 Godown', 'code' => 'WH-CLX1', 'is_active' => true]);
        $clxWh2 = Warehouse::create(['tenant_id' => $this->tenant->id, 'company_id' => $colorX->id, 'branch_id' => $clxB2->id, 'name' => 'ColorX B2 Godown', 'code' => 'WH-CLX2', 'is_active' => true]);

        $this->seedBasicCoaForCompany($this->tenant->id, $rcm->id, $rcmBranch->id);
        $this->seedBasicCoaForCompany($this->tenant->id, $colorX->id, $clxB1->id);

        $rcmProduct = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $rcm->id,
            'branch_id' => $rcmBranch->id,
            'name' => 'Dolomite 25kg',
            'sku' => 'DOL-25',
            'type' => 'finished_good',
            'uom_id' => $this->mtUom->id,
            'selling_price' => 5000,
            'cost_price' => 3500,
            'is_active' => true,
        ]);

        $clxProduct = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $colorX->id,
            'branch_id' => $clxB2->id,
            'name' => 'Dolomite 25kg',
            'sku' => 'DOL-25-CLX',
            'type' => 'finished_good',
            'uom_id' => $this->mtUom->id,
            'selling_price' => 5200,
            'cost_price' => 3600,
            'is_active' => true,
        ]);

        app(StockService::class)->recordInflow($this->tenant->id, $rcmProduct->id, $rcmWh->id, 20.0, 3500, 'OpeningStock', 1);

        $selfCustomer = Customer::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $rcm->id,
            'branch_id' => $rcmBranch->id,
            'name' => 'ColorX',
            'company_name' => 'ColorX',
            'is_self_company' => true,
            'self_company_id' => $colorX->id,
            'status' => 'active',
        ]);

        app(TenantContext::class)->set($this->tenant);
        app(CompanyContext::class)->set($rcm);
        app(BranchContext::class)->set($rcmBranch);

        // 1. Target branch is required when Customer is a self-company with branches
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->withSession([
                'active_company_id' => $rcm->id,
                'active_company_name' => $rcm->company_name,
                'active_branch_id' => $rcmBranch->id,
                'active_branch_name' => $rcmBranch->name,
            ])
            ->post(route('sales.invoices.store'), [
                'customer_id' => $selfCustomer->id,
                'invoice_number' => 'INV-IC-001',
                'invoice_date' => now()->toDateString(),
                'due_date' => now()->addDays(15)->toDateString(),
                'items' => [
                    [
                        'product_id' => $rcmProduct->id,
                        'item_name' => 'Dolomite 25kg',
                        'description' => 'Dolomite 25kg',
                        'quantity' => 5,
                        'unit_price' => 5000,
                    ],
                ],
            ])
            ->assertSessionHasErrors('inter_company_target_branch_id');

        // 2. Posting via Dispatch Order -> Auto-Invoice -> Auto-Posted Purchase Invoice in ColorX Branch 2
        $so = SalesOrder::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $rcm->id,
            'branch_id' => $rcmBranch->id,
            'sales_order_number' => 'SO-IC-001',
            'customer_id' => $selfCustomer->id,
            'order_date' => now()->toDateString(),
            'status' => 'Confirmed',
            'total_amount' => 25000,
        ]);
        $soItem = $so->items()->create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $rcmProduct->id,
            'item_name' => 'Dolomite 25kg',
            'quantity' => 5,
            'unit_price' => 5000,
            'amount' => 25000,
            'total_price' => 25000,
        ]);

        $dispatch = DispatchOrder::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $rcm->id,
            'branch_id' => $rcmBranch->id,
            'dispatch_number' => 'DO-IC-001',
            'sales_order_id' => $so->id,
            'inter_company_target_branch_id' => $clxB2->id,
            'dispatch_date' => now()->toDateString(),
            'status' => 'Confirmed',
        ]);
        $dispatch->items()->create([
            'tenant_id' => $this->tenant->id,
            'sales_order_item_id' => $soItem->id,
            'product_id' => $rcmProduct->id,
            'warehouse_id' => $rcmWh->id,
            'quantity_dispatched' => 5,
        ]);

        app(DispatchOrderService::class)->shipDispatchOrder($dispatch);

        // RCM stock deducted ONCE: 20 - 5 = 15
        $this->assertEquals(15.0, (float) app(StockService::class)->getAvailableStock($rcmProduct->id, $rcmWh->id));
        // ColorX Branch 2 stock added ONCE: 0 + 5 = 5
        $this->assertEquals(5.0, (float) app(StockService::class)->getAvailableStock($clxProduct->id, $clxWh2->id));

        $invoice = Invoice::withoutGlobalScopes()->where('company_id', $rcm->id)->firstOrFail();
        $bill = VendorBill::withoutGlobalScopes()->where('company_id', $colorX->id)->firstOrFail();

        $this->assertEquals('Posted', $invoice->status);
        $this->assertTrue((bool) $invoice->is_inter_company);
        $this->assertEquals('synced', $invoice->inter_company_status);
        $this->assertEquals($bill->bill_number, $invoice->inter_company_linked_order_number);

        $this->assertEquals('Unpaid', $bill->status);
        $this->assertEquals($clxB2->id, (int) $bill->branch_id);
        $this->assertTrue((bool) $bill->is_inter_company);
        $this->assertEquals('synced', $bill->inter_company_status);
        $this->assertEquals($invoice->invoice_number, $bill->inter_company_linked_order_number);

        // Exactly 1 sales invoice, 1 purchase bill, and zero duplicate journals
        $this->assertEquals(1, Invoice::withoutGlobalScopes()->count());
        $this->assertEquals(1, VendorBill::withoutGlobalScopes()->count());
        $this->assertEquals(1, Journal::withoutGlobalScopes()->where('company_id', $rcm->id)->where('reference_type', 'Invoice')->count());
        $this->assertEquals(1, Journal::withoutGlobalScopes()->where('company_id', $colorX->id)->whereIn('reference_type', ['vendor_bill', 'VendorBill'])->count());
    }

    public function test_inter_company_purchase_invoice_auto_creates_pending_dispatch_sales_invoice_without_deducting_stock_until_do_ships(): void
    {
        app(TenantContext::class)->set($this->tenant);

        $rcm = Company::create(['tenant_id' => $this->tenant->id, 'company_name' => 'RCM', 'company_code' => 'RCM', 'is_active' => true]);
        $rcmBranch = Branch::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'name' => 'Default Branch', 'code' => 'RCM-DEF', 'is_default' => true]);
        $rcmWh = Warehouse::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'branch_id' => $rcmBranch->id, 'name' => 'RCM Godown', 'code' => 'WH-RCM', 'is_active' => true]);

        $colorX = Company::create(['tenant_id' => $this->tenant->id, 'company_name' => 'ColorX', 'company_code' => 'CLX', 'is_active' => true]);
        $clxB1 = Branch::create(['tenant_id' => $this->tenant->id, 'company_id' => $colorX->id, 'name' => 'Branch 1', 'code' => 'CLX-B1', 'is_default' => true]);
        $clxB2 = Branch::create(['tenant_id' => $this->tenant->id, 'company_id' => $colorX->id, 'name' => 'Branch 2', 'code' => 'CLX-B2', 'is_default' => false]);
        $clxWh2 = Warehouse::create(['tenant_id' => $this->tenant->id, 'company_id' => $colorX->id, 'branch_id' => $clxB2->id, 'name' => 'ColorX B2 Godown', 'code' => 'WH-CLX2', 'is_active' => true]);

        $this->seedBasicCoaForCompany($this->tenant->id, $rcm->id, $rcmBranch->id);
        $this->seedBasicCoaForCompany($this->tenant->id, $colorX->id, $clxB2->id);

        $rcmProduct = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $rcm->id,
            'branch_id' => $rcmBranch->id,
            'name' => 'Calcite 50kg',
            'sku' => 'CAL-50',
            'type' => 'finished_good',
            'uom_id' => $this->mtUom->id,
            'selling_price' => 4500,
            'cost_price' => 3000,
            'is_active' => true,
        ]);

        $clxProduct = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $colorX->id,
            'branch_id' => $clxB2->id,
            'name' => 'Calcite 50kg',
            'sku' => 'CAL-50-CLX',
            'type' => 'finished_good',
            'uom_id' => $this->mtUom->id,
            'selling_price' => 4700,
            'cost_price' => 3100,
            'is_active' => true,
        ]);

        app(StockService::class)->recordInflow($this->tenant->id, $rcmProduct->id, $rcmWh->id, 20.0, 3000, 'OpeningStock', 1);

        $selfVendor = Vendor::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $colorX->id,
            'branch_id' => $clxB2->id,
            'name' => 'RCM',
            'company_name' => 'RCM',
            'is_self_company' => true,
            'status' => 'active',
        ]);

        app(TenantContext::class)->set($this->tenant);
        app(CompanyContext::class)->set($colorX);
        app(BranchContext::class)->set($clxB2);

        $bill = app(VendorBillService::class)->storeBill([
            'vendor_id' => $selfVendor->id,
            'warehouse_id' => $clxWh2->id,
            'inter_company_target_branch_id' => $rcmBranch->id,
            'bill_date' => now()->toDateString(),
            'due_date' => now()->addDays(15)->toDateString(),
            'discount_type' => 'without_discount',
            'tax_type' => 'without_tax',
            'items' => [
                [
                    'product_id' => $clxProduct->id,
                    'description' => 'Calcite 50kg',
                    'quantity' => 4,
                    'unit_price' => 4500,
                    'warehouse_id' => $clxWh2->id,
                ],
            ],
        ], $this->tenant->id);

        // Buyer stock increases immediately, Seller stock MUST NOT be deducted yet
        $this->assertEquals(4.0, (float) app(StockService::class)->getAvailableStock($clxProduct->id, $clxWh2->id));
        $this->assertEquals(20.0, (float) app(StockService::class)->getAvailableStock($rcmProduct->id, $rcmWh->id));

        $bill->refresh();
        $salesInvoice = Invoice::withoutGlobalScopes()->where('company_id', $rcm->id)->firstOrFail();

        $this->assertEquals('Posted', $salesInvoice->status);
        $this->assertTrue((bool) $salesInvoice->is_inter_company);
        $this->assertEquals('pending_dispatch', $salesInvoice->inter_company_status);
        $this->assertEquals('pending_dispatch', $bill->inter_company_status);

        // Pending-dispatch warning shows on RCM Dashboard, Products, Invoices & prefill DO page
        app(CompanyContext::class)->set($rcm);
        app(BranchContext::class)->set($rcmBranch);

        $rcmSession = [
            'active_company_id' => $rcm->id,
            'active_company_name' => $rcm->company_name,
            'active_branch_id' => $rcmBranch->id,
            'active_branch_name' => $rcmBranch->name,
        ];

        $this->actingAs($this->admin)->withHeader('X-Tenant', $this->tenant->slug)->withSession($rcmSession)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee($salesInvoice->invoice_number)
            ->assertSee('Create Dispatch Order');

        $this->actingAs($this->admin)->withHeader('X-Tenant', $this->tenant->slug)->withSession($rcmSession)
            ->get(route('inventory.products.index'))
            ->assertOk()
            ->assertSee($salesInvoice->invoice_number);

        $this->actingAs($this->admin)->withHeader('X-Tenant', $this->tenant->slug)->withSession($rcmSession)
            ->get(route('sales.invoices.show', $salesInvoice->id))
            ->assertOk()
            ->assertSee('Dispatch Order Needed');

        $this->actingAs($this->admin)->withHeader('X-Tenant', $this->tenant->slug)->withSession($rcmSession)
            ->get(route('sales.dispatches.create', ['invoice_id' => $salesInvoice->id]))
            ->assertOk()
            ->assertSee($salesInvoice->invoice_number);

        // Create & ship DO linked to the auto-created Sales Invoice
        $dispatch = DispatchOrder::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $rcm->id,
            'branch_id' => $rcmBranch->id,
            'dispatch_number' => 'DO-IC-002',
            'invoice_id' => $salesInvoice->id,
            'dispatch_date' => now()->toDateString(),
            'status' => 'Confirmed',
        ]);
        $dispatch->items()->create([
            'tenant_id' => $this->tenant->id,
            'invoice_item_id' => $salesInvoice->items->first()->id,
            'product_id' => $rcmProduct->id,
            'warehouse_id' => $rcmWh->id,
            'quantity_dispatched' => 4,
        ]);

        app(DispatchOrderService::class)->shipDispatchOrder($dispatch);

        // Seller stock deducted ONCE: 20 - 4 = 16
        $this->assertEquals(16.0, (float) app(StockService::class)->getAvailableStock($rcmProduct->id, $rcmWh->id));
        // Zero duplicate invoices or bills
        $this->assertEquals(1, Invoice::withoutGlobalScopes()->count());
        $this->assertEquals(1, VendorBill::withoutGlobalScopes()->count());

        $salesInvoice->refresh();
        $bill->refresh();
        $this->assertEquals('synced', $salesInvoice->inter_company_status);
        $this->assertNull($salesInvoice->inter_company_warning);
        $this->assertEquals('synced', $bill->inter_company_status);
        $this->assertNull($bill->inter_company_warning);

        $this->actingAs($this->admin)->withHeader('X-Tenant', $this->tenant->slug)->withSession($rcmSession)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Stock Not Yet Deducted');
    }

    public function test_normal_external_customer_dispatch_order_deducts_stock_once_without_inter_company_duplication(): void
    {
        $rcm = Company::create(['tenant_id' => $this->tenant->id, 'company_name' => 'RCM', 'company_code' => 'RCM', 'is_active' => true]);
        $rcmBranch = Branch::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'name' => 'Default Branch', 'code' => 'RCM-DEF', 'is_default' => true]);
        $rcmWh = Warehouse::create(['tenant_id' => $this->tenant->id, 'company_id' => $rcm->id, 'branch_id' => $rcmBranch->id, 'name' => 'RCM Godown', 'code' => 'WH-RCM', 'is_active' => true]);

        $this->seedBasicCoaForCompany($this->tenant->id, $rcm->id, $rcmBranch->id);

        $product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $rcm->id,
            'branch_id' => $rcmBranch->id,
            'name' => 'Quartz 50kg',
            'sku' => 'QTZ-50',
            'type' => 'finished_good',
            'uom_id' => $this->mtUom->id,
            'selling_price' => 4000,
            'cost_price' => 2800,
            'is_active' => true,
        ]);
        app(StockService::class)->recordInflow($this->tenant->id, $product->id, $rcmWh->id, 10.0, 2800, 'OpeningStock', 1);

        $extCustomer = Customer::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $rcm->id,
            'branch_id' => $rcmBranch->id,
            'name' => 'External Buyer',
            'is_self_company' => false,
            'status' => 'active',
        ]);

        app(TenantContext::class)->set($this->tenant);
        app(CompanyContext::class)->set($rcm);
        app(BranchContext::class)->set($rcmBranch);

        $so = SalesOrder::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $rcm->id,
            'branch_id' => $rcmBranch->id,
            'sales_order_number' => 'SO-EXT-001',
            'customer_id' => $extCustomer->id,
            'order_date' => now()->toDateString(),
            'status' => 'Confirmed',
            'total_amount' => 12000,
        ]);
        $soItem = $so->items()->create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $product->id,
            'item_name' => 'Quartz 50kg',
            'quantity' => 3,
            'unit_price' => 4000,
            'amount' => 12000,
            'total_price' => 12000,
        ]);

        $dispatch = DispatchOrder::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $rcm->id,
            'branch_id' => $rcmBranch->id,
            'dispatch_number' => 'DO-EXT-001',
            'sales_order_id' => $so->id,
            'dispatch_date' => now()->toDateString(),
            'status' => 'Confirmed',
        ]);
        $dispatch->items()->create([
            'tenant_id' => $this->tenant->id,
            'sales_order_item_id' => $soItem->id,
            'product_id' => $product->id,
            'warehouse_id' => $rcmWh->id,
            'quantity_dispatched' => 3,
        ]);

        app(DispatchOrderService::class)->shipDispatchOrder($dispatch);

        $this->assertEquals(7.0, (float) app(StockService::class)->getAvailableStock($product->id, $rcmWh->id));
        $this->assertEquals(1, Invoice::withoutGlobalScopes()->count());
        $this->assertEquals(0, VendorBill::withoutGlobalScopes()->count());
        $this->assertEquals(1, Journal::withoutGlobalScopes()->where('company_id', $rcm->id)->where('reference_type', 'Invoice')->count());
    }

    public function test_production_log_uses_header_products_bag_only_dropdown_and_percentage_vs_fixed_kg_validation(): void
    {
        $rmA = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Dolomite Lumps A',
            'sku' => 'RM-DOL-A',
            'type' => 'raw_material',
            'item_type' => 'Goods',
            'uom_id' => $this->mtUom->id,
            'cost_price' => 1200,
            'status' => 'active',
        ]);
        $rmB = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Calcite Lumps B',
            'sku' => 'RM-CAL-B',
            'type' => 'raw_material',
            'item_type' => 'Goods',
            'uom_id' => $this->mtUom->id,
            'cost_price' => 1400,
            'status' => 'active',
        ]);
        $emptyBag50 = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Empty 50 kg Bag',
            'sku' => 'PB-50-TEST',
            'family' => 'PB',
            'type' => 'raw_material',
            'item_type' => 'Goods',
            'bag_size_kg' => 50,
            'uom_id' => $this->bagUom->id,
            'cost_price' => 18,
            'status' => 'active',
        ]);
        $head = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Mineral Blend Header',
            'sku' => 'FG-BLEND-HEAD',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'variation_type' => 'Variant',
            'is_family_head' => true,
            'uom_id' => $this->mtUom->id,
            'status' => 'active',
        ]);
        $child50 = Product::create([
            'tenant_id' => $this->tenant->id,
            'parent_id' => $head->id,
            'name' => 'Mineral Blend (Weight: 50 kg)',
            'sku' => 'FG-BLEND-50',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'weight' => 50,
            'bag_size_kg' => 50,
            'bag_product_id' => $emptyBag50->id,
            'uom_id' => $this->mtUom->id,
            'cost_price' => 3000,
            'selling_price' => 5000,
            'status' => 'active',
        ]);

        StockService::recordInflow($this->tenant->id, $rmA->id, $this->warehouse->id, 20.0, 1200, 'Opening');
        StockService::recordInflow($this->tenant->id, $rmB->id, $this->warehouse->id, 20.0, 1400, 'Opening');
        StockService::recordInflow($this->tenant->id, $emptyBag50->id, $this->warehouse->id, 200.0, 18, 'Opening');

        $plant = Machine::create([
            'tenant_id' => $this->tenant->id,
            'default_warehouse_id' => $this->warehouse->id,
            'name' => 'Mill Alpha',
            'code' => 'PLT-ALPHA',
            'status' => 'active',
        ]);
        $shift = ProductionShift::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Day Shift',
            'code' => 'DAY-1',
            'start_time' => '08:00:00',
            'end_time' => '20:00:00',
            'active' => true,
        ]);

        // 1. Verify dropdown separation on create view
        $createResp = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->get(route('production.logs.create'))
            ->assertOk();

        $finishedList = $createResp->viewData('finishedProducts');
        $emptyBagsList = $createResp->viewData('emptyBags');
        $rawMaterialsList = $createResp->viewData('rawMaterials');

        $this->assertTrue($finishedList->contains('id', $head->id));
        $this->assertFalse($finishedList->contains('id', $child50->id));
        $this->assertFalse($finishedList->contains('id', $emptyBag50->id));

        $this->assertTrue($emptyBagsList->contains('id', $emptyBag50->id));
        $this->assertFalse($emptyBagsList->contains('id', $rmA->id));

        $this->assertTrue($rawMaterialsList->contains('id', $rmA->id));
        $this->assertFalse($rawMaterialsList->contains('id', $emptyBag50->id));

        // 2. Percentage mode != 100% MUST be rejected
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('production.logs.store'), [
                'plant_id' => $plant->id,
                'log_date' => now()->toDateString(),
                'log_mode' => 'shift',
                'shift_id' => $shift->id,
                'warehouse_id' => $this->warehouse->id,
                'entries' => [
                    [
                        'product_id' => $head->id,
                        'supervisor_name' => 'Ramesh',
                        'running_hours' => 8,
                        'units_consumed' => 120,
                        'labor_type' => 'count',
                        'labor_value' => 4,
                        'produced_qty_mt' => 1.0,
                        'packing_type' => 'Machine',
                        'bag_size_kg' => 50,
                        'bag_product_id' => $emptyBag50->id,
                        'rm_input_mode' => 'percentage',
                        'raw_materials' => [
                            ['product_id' => $rmA->id, 'input_value' => 20],
                            ['product_id' => $rmB->id, 'input_value' => 70],
                        ],
                    ],
                ],
            ])
            ->assertSessionHasErrors('entries.0.raw_materials');

        // 3. Percentage mode == 100% with Header Product + bag_size_kg = 50 succeeds and resolves to child50
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('production.logs.store'), [
                'plant_id' => $plant->id,
                'log_date' => now()->toDateString(),
                'log_mode' => 'shift',
                'shift_id' => $shift->id,
                'warehouse_id' => $this->warehouse->id,
                'entries' => [
                    [
                        'product_id' => $head->id,
                        'supervisor_name' => 'Ramesh',
                        'running_hours' => 8,
                        'units_consumed' => 120,
                        'labor_type' => 'count',
                        'labor_value' => 4,
                        'produced_qty_mt' => 1.0,
                        'packing_type' => 'Machine',
                        'bag_size_kg' => 50,
                        'bag_product_id' => $emptyBag50->id,
                        'rm_input_mode' => 'percentage',
                        'raw_materials' => [
                            ['product_id' => $rmA->id, 'input_value' => 20],
                            ['product_id' => $rmB->id, 'input_value' => 80],
                        ],
                    ],
                ],
            ])
            ->assertRedirect();

        $this->assertEquals(1.0, (float) StockService::getAvailableStock($child50->id, $this->warehouse->id));
        $this->assertEquals(180.0, (float) StockService::getAvailableStock($emptyBag50->id, $this->warehouse->id));
        $this->assertEquals(19.8, (float) StockService::getAvailableStock($rmA->id, $this->warehouse->id));
        $this->assertEquals(19.2, (float) StockService::getAvailableStock($rmB->id, $this->warehouse->id));

        // 4. Fixed KG mode allows any amount (e.g. 950 kg for 1.0 MT produced, without matching 1,000 kg)
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('production.logs.store'), [
                'plant_id' => $plant->id,
                'log_date' => now()->toDateString(),
                'log_mode' => 'daily',
                'warehouse_id' => $this->warehouse->id,
                'entries' => [
                    [
                        'product_id' => $head->id,
                        'supervisor_name' => 'Suresh',
                        'running_hours' => 6,
                        'units_consumed' => 90,
                        'labor_type' => 'count',
                        'labor_value' => 3,
                        'produced_qty_mt' => 1.0,
                        'packing_type' => 'Manual',
                        'bag_size_kg' => 50,
                        'bag_product_id' => $emptyBag50->id,
                        'rm_input_mode' => 'fixed_kg',
                        'raw_materials' => [
                            ['product_id' => $rmA->id, 'input_value' => 950],
                        ],
                    ],
                ],
            ])
            ->assertRedirect();

        $this->assertEquals(18.85, round((float) StockService::getAvailableStock($rmA->id, $this->warehouse->id), 4));
    }

    public function test_landed_cost_voucher_selects_purchase_invoices_and_updates_stock_valuation_on_post(): void
    {
        app(TenantContext::class)->set($this->tenant);

        $co = Company::create(['tenant_id' => $this->tenant->id, 'company_name' => 'RCM', 'company_code' => 'RCM', 'is_active' => true]);
        $br = Branch::create(['tenant_id' => $this->tenant->id, 'company_id' => $co->id, 'name' => 'Default Branch', 'code' => 'RCM-DEF', 'is_default' => true]);
        $wh = Warehouse::create(['tenant_id' => $this->tenant->id, 'company_id' => $co->id, 'branch_id' => $br->id, 'name' => 'Main Warehouse', 'code' => 'WH-RCM-LC', 'is_active' => true]);
        $this->seedBasicCoaForCompany($this->tenant->id, $co->id, $br->id);

        $rm = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $co->id,
            'branch_id' => $br->id,
            'name' => 'Dolomite Lumps LC',
            'sku' => 'RM-DOL-LC',
            'type' => 'raw_material',
            'uom_id' => $this->mtUom->id,
            'cost_price' => 1500,
            'is_active' => true,
        ]);

        $vendor = Vendor::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $co->id,
            'branch_id' => $br->id,
            'name' => 'Udaipur Mines',
            'status' => 'active',
        ]);

        app(CompanyContext::class)->set($co);
        app(BranchContext::class)->set($br);

        $bill = app(VendorBillService::class)->storeBill([
            'vendor_id' => $vendor->id,
            'warehouse_id' => $wh->id,
            'vendor_invoice_number' => 'UM-INV-501',
            'bill_date' => now()->toDateString(),
            'due_date' => now()->addDays(15)->toDateString(),
            'discount_type' => 'without_discount',
            'tax_type' => 'without_tax',
            'items' => [
                [
                    'product_id' => $rm->id,
                    'warehouse_id' => $wh->id,
                    'description' => 'Dolomite Lumps LC',
                    'quantity' => 10,
                    'unit_price' => 1500,
                ],
            ],
        ], $this->tenant->id);

        $session = [
            'active_company_id' => $co->id,
            'active_company_name' => $co->company_name,
            'active_branch_id' => $br->id,
            'active_branch_name' => $br->name,
        ];

        // 1. Create screen offers Purchase Invoices (not GRNs)
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->withSession($session)
            ->get(route('purchase.landed-costs.create'))
            ->assertOk()
            ->assertSee('Select Purchase Invoice(s)')
            ->assertSee($bill->bill_number)
            ->assertDontSee('Select GRN(s)');

        // 2. Preview bill items endpoint returns the Purchase Invoice's item
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->withSession($session)
            ->getJson(route('purchase.landed-costs.get-bill-items', ['bill_ids' => [$bill->id]]))
            ->assertOk()
            ->assertJsonPath('items.0.bill_number', $bill->bill_number)
            ->assertJsonPath('items.0.received_qty', 10)
            ->assertJsonPath('items.0.unit_rate', 1500);

        // 3. Create & Post Landed Cost Voucher with ₹2,000 freight -> unit cost increases from 1500 to 1700
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->withSession($session)
            ->post(route('purchase.landed-costs.store'), [
                'voucher_date' => now()->toDateString(),
                'bill_ids' => [$bill->id],
                'expenses' => [
                    [
                        'cost_head' => 'Freight & Transport',
                        'amount' => 2000,
                        'tax_rate' => 0,
                        'gst_type' => 'cgst_sgst',
                        'allocation_basis' => 'by_qty',
                    ],
                ],
            ])
            ->assertRedirect();

        $voucher = \App\Domains\Purchase\Models\LandedCostVoucher::latest('id')->firstOrFail();

        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->withSession($session)
            ->post(route('purchase.landed-costs.post', $voucher->id))
            ->assertRedirect();

        $voucher->refresh();
        $this->assertEquals('Posted', $voucher->status);

        $txn = \App\Domains\Inventory\Models\StockTransaction::where('reference_type', 'VendorBill')
            ->where('reference_id', $bill->id)
            ->where('product_id', $rm->id)
            ->firstOrFail();
        $this->assertEquals(1700.0, round((float) $txn->unit_cost, 2));

        $whStock = \App\Domains\Inventory\Models\ProductWarehouseStock::where('product_id', $rm->id)
            ->where('warehouse_id', $wh->id)
            ->firstOrFail();
        $this->assertEquals(1700.0, round((float) $whStock->unit_cost, 2));
    }

    public function test_production_log_requires_at_least_one_input_and_can_consume_master_finished_good_with_explicit_or_auto_pack_selection(): void
    {
        $emptyBag50 = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Empty 50 kg Bag',
            'sku' => 'PB-50-REPACK',
            'family' => 'PB',
            'type' => 'raw_material',
            'item_type' => 'Goods',
            'bag_size_kg' => 50,
            'uom_id' => $this->bagUom->id,
            'cost_price' => 18,
            'status' => 'active',
        ]);

        // Master FG 1 (input finished good with 50 kg and 500 kg pack variants)
        $fgInputHead = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Input Grade Head',
            'sku' => 'FG-IN-HEAD',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'variation_type' => 'Variant',
            'is_family_head' => true,
            'uom_id' => $this->mtUom->id,
            'status' => 'active',
        ]);
        $fgIn50 = Product::create([
            'tenant_id' => $this->tenant->id,
            'parent_id' => $fgInputHead->id,
            'name' => 'Input Grade (50 kg)',
            'sku' => 'FG-IN-50',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'weight' => 50,
            'bag_size_kg' => 50,
            'uom_id' => $this->mtUom->id,
            'cost_price' => 3000,
            'status' => 'active',
        ]);
        $fgIn500 = Product::create([
            'tenant_id' => $this->tenant->id,
            'parent_id' => $fgInputHead->id,
            'name' => 'Input Grade (500 kg)',
            'sku' => 'FG-IN-500',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'weight' => 500,
            'bag_size_kg' => 500,
            'uom_id' => $this->mtUom->id,
            'cost_price' => 2900,
            'status' => 'active',
        ]);

        // Master FG 2 (output product)
        $fgOutHead = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Output Blend Head',
            'sku' => 'FG-OUT-HEAD',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'variation_type' => 'Variant',
            'is_family_head' => true,
            'uom_id' => $this->mtUom->id,
            'status' => 'active',
        ]);
        $fgOut50 = Product::create([
            'tenant_id' => $this->tenant->id,
            'parent_id' => $fgOutHead->id,
            'name' => 'Output Blend (50 kg)',
            'sku' => 'FG-OUT-50',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'weight' => 50,
            'bag_size_kg' => 50,
            'bag_product_id' => $emptyBag50->id,
            'uom_id' => $this->mtUom->id,
            'cost_price' => 3500,
            'status' => 'active',
        ]);

        StockService::recordInflow($this->tenant->id, $fgIn50->id, $this->warehouse->id, 2.0, 3000, 'Opening');
        StockService::recordInflow($this->tenant->id, $fgIn500->id, $this->warehouse->id, 3.0, 2900, 'Opening');
        StockService::recordInflow($this->tenant->id, $emptyBag50->id, $this->warehouse->id, 200.0, 18, 'Opening');

        $plant = Machine::create([
            'tenant_id' => $this->tenant->id,
            'default_warehouse_id' => $this->warehouse->id,
            'name' => 'Blender 1',
            'code' => 'PLT-BLD-1',
            'status' => 'active',
        ]);

        // 1. Missing raw_materials must be rejected
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('production.logs.store'), [
                'plant_id' => $plant->id,
                'log_date' => now()->toDateString(),
                'log_mode' => 'daily',
                'warehouse_id' => $this->warehouse->id,
                'entries' => [
                    [
                        'product_id' => $fgOutHead->id,
                        'supervisor_name' => 'Karan',
                        'running_hours' => 4,
                        'units_consumed' => 50,
                        'labor_type' => 'count',
                        'labor_value' => 2,
                        'produced_qty_mt' => 1.0,
                        'packing_type' => 'Manual',
                        'bag_size_kg' => 50,
                        'raw_materials' => [],
                    ],
                ],
            ])
            ->assertSessionHasErrors('entries.0.raw_materials');

        // 2. Consume Master FG explicitly selecting 50 kg pack (1.0 MT)
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('production.logs.store'), [
                'plant_id' => $plant->id,
                'log_date' => now()->toDateString(),
                'log_mode' => 'daily',
                'warehouse_id' => $this->warehouse->id,
                'entries' => [
                    [
                        'product_id' => $fgOutHead->id,
                        'supervisor_name' => 'Karan',
                        'running_hours' => 4,
                        'units_consumed' => 50,
                        'labor_type' => 'count',
                        'labor_value' => 2,
                        'produced_qty_mt' => 1.0,
                        'packing_type' => 'Manual',
                        'bag_size_kg' => 50,
                        'bag_product_id' => $emptyBag50->id,
                        'rm_input_mode' => 'fixed_kg',
                        'raw_materials' => [
                            ['product_id' => $fgInputHead->id, 'consume_variant_id' => $fgIn50->id, 'input_value' => 1000],
                        ],
                    ],
                ],
            ])
            ->assertRedirect();

        $this->assertEquals(1.0, round(StockService::getAvailableStock($fgIn50->id, $this->warehouse->id), 4));
        $this->assertEquals(3.0, round(StockService::getAvailableStock($fgIn500->id, $this->warehouse->id), 4));

        // 3. Consume Master FG with auto-selection (1500 kg = 1.5 MT, fits 500 kg pack cleanly and only 500 kg pack has >= 1.5 MT)
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('production.logs.store'), [
                'plant_id' => $plant->id,
                'log_date' => now()->toDateString(),
                'log_mode' => 'daily',
                'warehouse_id' => $this->warehouse->id,
                'entries' => [
                    [
                        'product_id' => $fgOutHead->id,
                        'supervisor_name' => 'Karan',
                        'running_hours' => 5,
                        'units_consumed' => 60,
                        'labor_type' => 'count',
                        'labor_value' => 2,
                        'produced_qty_mt' => 1.5,
                        'packing_type' => 'Manual',
                        'bag_size_kg' => 50,
                        'bag_product_id' => $emptyBag50->id,
                        'rm_input_mode' => 'percentage',
                        'raw_materials' => [
                            ['product_id' => $fgInputHead->id, 'input_value' => 100],
                        ],
                    ],
                ],
            ])
            ->assertRedirect();

        $this->assertEquals(1.5, round(StockService::getAvailableStock($fgIn500->id, $this->warehouse->id), 4));
        $this->assertEquals(2.5, round(StockService::getAvailableStock($fgOut50->id, $this->warehouse->id), 4));
    }

    public function test_production_batch_tracking_and_cost_report_calculates_materials_bags_electricity_and_labor(): void
    {
        $uomMt = \App\Domains\Inventory\Models\Uom::firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'code' => 'MT'],
            ['name' => 'Metric Ton', 'is_default' => true]
        );
        $uomNos = \App\Domains\Inventory\Models\Uom::firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'code' => 'NOS'],
            ['name' => 'Numbers']
        );

        $rm = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Cost Test Raw Stone',
            'sku' => 'RM-COST-1',
            'type' => 'raw_material',
            'item_type' => 'Goods',
            'uom_id' => $uomMt->id,
            'cost_price' => 5000,
            'status' => 'active',
        ]);
        StockService::recordInflow($this->tenant->id, $rm->id, $this->warehouse->id, 10.0, 5000, 'Opening Stock', 1);

        $bag50 = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Cost Test Empty 50kg Bag',
            'sku' => 'PB-COST-50',
            'family' => 'PB',
            'type' => 'raw_material',
            'item_type' => 'Goods',
            'uom_id' => $uomNos->id,
            'bag_size_kg' => 50,
            'cost_price' => 15,
            'status' => 'active',
        ]);
        StockService::recordInflow($this->tenant->id, $bag50->id, $this->warehouse->id, 200, 15, 'Opening Stock', 2);

        $fg = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Cost Test FG 50kg',
            'sku' => 'FG-COST-50',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'uom_id' => $uomMt->id,
            'bag_size_kg' => 50,
            'bag_product_id' => $bag50->id,
            'cost_price' => 7777, // Static master cost stays untouched for reporting-only mode
            'status' => 'active',
        ]);

        $plant = \App\Domains\Production\Models\Machine::create([
            'tenant_id' => $this->tenant->id,
            'default_warehouse_id' => $this->warehouse->id,
            'name' => 'Cost Plant 1',
            'code' => 'PLT-COST-1',
            'status' => 'active',
        ]);

        $shift = \App\Domains\Production\Models\ProductionShift::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Morning Cost Shift',
            'code' => 'SHF-COST-1',
            'start_time' => '06:00',
            'end_time' => '14:00',
            'active' => true,
        ]);

        config()->set('production.electricity_rate_per_unit', 20.0);

        // Log with explicit batch + auto-generated batch in 2 entries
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
                        'product_id' => $fg->id,
                        'batch_number' => 'LOT-MANUAL-001',
                        'supervisor_name' => 'Ravi',
                        'running_hours' => 8,
                        'units_consumed' => 60, // 60 * 20 = 1200 electricity
                        'labor_type' => 'cost',
                        'labor_value' => 800,
                        'produced_qty_mt' => 2.0, // 40 bags @ 15 = 600; 2 MT RM @ 5000 = 10000 -> total 12600 (6300/MT)
                        'packing_type' => 'Manual',
                        'bag_size_kg' => 50,
                        'bag_product_id' => $bag50->id,
                        'rm_input_mode' => 'percentage',
                        'raw_materials' => [
                            ['product_id' => $rm->id, 'input_value' => 100],
                        ],
                    ],
                    [
                        'product_id' => $fg->id,
                        'batch_number' => '', // Auto-generated
                        'supervisor_name' => 'Amit',
                        'running_hours' => 4,
                        'units_consumed' => 10,
                        'labor_type' => 'count',
                        'labor_value' => 3,
                        'produced_qty_mt' => 1.0,
                        'packing_type' => 'Manual',
                        'bag_size_kg' => 50,
                        'bag_product_id' => $bag50->id,
                        'rm_input_mode' => 'percentage',
                        'raw_materials' => [
                            ['product_id' => $rm->id, 'input_value' => 100],
                        ],
                    ],
                ],
            ]);

        $response->assertRedirect();

        $manualEntry = \App\Domains\Production\Models\PlantProductionEntry::where('tenant_id', $this->tenant->id)
            ->where('batch_number', 'LOT-MANUAL-001')
            ->firstOrFail();

        $autoEntry = \App\Domains\Production\Models\PlantProductionEntry::where('tenant_id', $this->tenant->id)
            ->where('id', '!=', $manualEntry->id)
            ->where('product_id', $fg->id)
            ->firstOrFail();

        $this->assertNotEmpty($autoEntry->batch_number);
        $this->assertStringStartsWith('B-', $autoEntry->batch_number);

        // Verify inventory cost of FG stayed untouched at static cost_price (reporting only)
        $fgStock = \App\Domains\Inventory\Models\ProductWarehouseStock::where('tenant_id', $this->tenant->id)
            ->where('product_id', $fg->id)
            ->where('warehouse_id', $this->warehouse->id)
            ->firstOrFail();
        $this->assertEquals(7777.0, round((float) $fgStock->unit_cost, 2));

        // Verify Cost Report filtered by explicit batch number
        $reportRes = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->get(route('production.reports.cost', ['batch_number' => 'LOT-MANUAL-001', 'shift_id' => $shift->id]));

        $reportRes->assertOk();
        $rows = $reportRes->viewData('rows');
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('LOT-MANUAL-001', $row['batch_number']);
        $this->assertEquals(10000.0, $row['materials_cost']);
        $this->assertEquals(600.0, $row['bag_cost']);
        $this->assertEquals(1200.0, $row['electricity_cost']);
        $this->assertEquals(800.0, $row['labor_cost']);
        $this->assertEquals(12600.0, $row['total_cost']);
        $this->assertEquals(6300.0, $row['cost_per_mt']);
        $this->assertEquals(6.3, $row['cost_per_kg']);
    }

    public function test_standalone_qc_parameters_excel_entry_validation_and_report(): void
    {
        $uomMt = \App\Domains\Inventory\Models\Uom::firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'code' => 'MT'],
            ['name' => 'Metric Ton', 'is_default' => true]
        );
        $prod = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'QC Test Powder',
            'sku' => 'FG-QC-1',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'uom_id' => $uomMt->id,
            'status' => 'active',
        ]);
        $plant = \App\Domains\Production\Models\Machine::create([
            'tenant_id' => $this->tenant->id,
            'default_warehouse_id' => $this->warehouse->id,
            'name' => 'QC Mill 1',
            'code' => 'PLT-QC-1',
            'status' => 'active',
        ]);
        $shift = \App\Domains\Production\Models\ProductionShift::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Day QC Shift',
            'code' => 'SHF-QC-1',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'active' => true,
        ]);

        // 1. Create standalone Range + Pass/Fail QC parameters
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('qc.parameters.store'), [
                'name' => 'Whiteness',
                'type' => 'range',
                'unit' => '%',
                'min_value' => 93,
                'max_value' => 97,
                'sort_order' => 10,
                'is_active' => 1,
            ])->assertRedirect();

        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('qc.parameters.store'), [
                'name' => 'Contamination',
                'type' => 'pass_fail',
                'sort_order' => 20,
                'is_active' => 1,
            ])->assertRedirect();

        $whiteness = \App\Domains\QC\Models\QcParameter::where('tenant_id', $this->tenant->id)->where('name', 'Whiteness')->firstOrFail();
        $contam = \App\Domains\QC\Models\QcParameter::where('tenant_id', $this->tenant->id)->where('name', 'Contamination')->firstOrFail();

        // 2. Strict validation: Pass/Fail parameter rejects non-Pass/Fail input
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('qc.logs.store'), [
                'test_date' => now()->toDateString(),
                'source_type' => 'in_production',
                'product_id' => $prod->id,
                'plant_id' => $plant->id,
                'entry_mode' => 'shift',
                'parameter_ids' => [$whiteness->id, $contam->id],
                'rows' => [
                    [
                        'shift_id' => $shift->id,
                        'values' => [
                            $whiteness->id => '95.5',
                            $contam->id => '999',
                        ],
                    ],
                ],
            ])->assertSessionHasErrors("rows.0.values.{$contam->id}");

        // 3. Save valid Excel sheet (1 passing row + 1 failing row)
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('qc.logs.store'), [
                'test_date' => now()->toDateString(),
                'source_type' => 'in_production',
                'product_id' => $prod->id,
                'plant_id' => $plant->id,
                'batch_number' => 'INPROD-QC-01',
                'entry_mode' => 'shift',
                'parameter_ids' => [$whiteness->id, $contam->id],
                'rows' => [
                    [
                        'shift_id' => $shift->id,
                        'values' => [
                            $whiteness->id => '95.2',
                            $contam->id => 'Pass',
                        ],
                    ],
                    [
                        'shift_id' => $shift->id,
                        'values' => [
                            $whiteness->id => '90.0',
                            $contam->id => 'Fail',
                        ],
                    ],
                ],
            ])->assertRedirect();

        // 4. Verify QC Report filters by date + shift and computes Green (pass) / Red (fail) counts
        $report = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->get(route('qc.reports.index', [
                'test_date' => now()->toDateString(),
                'shift_id' => $shift->id,
            ]));

        $report->assertOk();
        $this->assertSame(2, $report->viewData('rows')->count());
        $this->assertSame(2, $report->viewData('passedChecks'));
        $this->assertSame(2, $report->viewData('failedChecks'));
        $report->assertSee('bg-soft-success');
        $report->assertSee('bg-soft-danger');
    }

    public function test_stock_correction_validates_warehouse_inventory_excludes_head_products_and_transfers_cleanly(): void
    {
        $rm = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'SC Raw Stone',
            'sku' => 'RM-SC-1',
            'type' => 'raw_material',
            'item_type' => 'Goods',
            'uom_id' => $this->mtUom->id,
            'cost_price' => 1500,
            'status' => 'active',
        ]);
        $emptyBag = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Empty 25 kg Bag',
            'sku' => 'PB-25-SC',
            'family' => 'PB',
            'type' => 'raw_material',
            'item_type' => 'Goods',
            'uom_id' => $this->bagUom->id,
            'status' => 'active',
        ]);
        $fgHead = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'SC Finished Head',
            'sku' => 'FG-SC-HEAD',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'variation_type' => 'Variant',
            'is_family_head' => true,
            'uom_id' => $this->mtUom->id,
            'status' => 'active',
        ]);
        $fg25 = Product::create([
            'tenant_id' => $this->tenant->id,
            'parent_id' => $fgHead->id,
            'name' => 'SC Finished (Weight: 25 kg)',
            'sku' => 'FG-SC-25KG',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'bag_size_kg' => 25,
            'weight' => 25,
            'uom_id' => $this->mtUom->id,
            'cost_price' => 3000,
            'status' => 'active',
        ]);
        $fg50 = Product::create([
            'tenant_id' => $this->tenant->id,
            'parent_id' => $fgHead->id,
            'name' => 'SC Finished (Weight: 50 kg)',
            'sku' => 'FG-SC-50KG',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'bag_size_kg' => 50,
            'weight' => 50,
            'uom_id' => $this->mtUom->id,
            'cost_price' => 3000,
            'status' => 'active',
        ]);

        // Only 5 MT of RM in warehouse; 0 MT of FG25 / FG50
        StockService::recordInflow($this->tenant->id, $rm->id, $this->warehouse->id, 5.0, 1500, 'Opening Stock', 1);

        // 1. Form excludes Head FGs and Empty Bags, and exposes live warehouse stock map
        $createRes = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->get(route('stock-corrections.create'));

        $createRes->assertOk();
        $productIds = $createRes->viewData('products')->pluck('id')->all();
        $this->assertContains($rm->id, $productIds);
        $this->assertContains($fg25->id, $productIds);
        $this->assertContains($fg50->id, $productIds);
        $this->assertNotContains($fgHead->id, $productIds);
        $this->assertNotContains($emptyBag->id, $productIds);

        $whStocks = $createRes->viewData('warehouseStocks');
        $this->assertEquals(5.0, $whStocks[(string) $this->warehouse->id][(string) $rm->id]);

        // 2. Rejects 25,000 MT when warehouse only has 5 MT
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('stock-corrections.store'), [
                'warehouse_id' => $this->warehouse->id,
                'from_product_id' => $rm->id,
                'to_product_id' => $fg50->id,
                'from_quantity' => 25000,
                'to_quantity' => 25000,
                'action' => 'submit',
            ])->assertSessionHasErrors('from_quantity');

        // 3. Rejects source product with 0 inventory
        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('stock-corrections.store'), [
                'warehouse_id' => $this->warehouse->id,
                'from_product_id' => $fg25->id,
                'to_product_id' => $fg50->id,
                'from_quantity' => 1,
                'action' => 'submit',
            ])->assertSessionHasErrors('from_quantity');

        // 4. Valid 2.0 MT conversion without any reference (optional) -> submit -> approve -> complete
        $storeRes = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('stock-corrections.store'), [
                'warehouse_id' => $this->warehouse->id,
                'from_product_id' => $rm->id,
                'to_product_id' => $fg50->id,
                'from_quantity' => 2.0,
                'reason' => 'Direct mineral grade transfer',
                'action' => 'submit',
            ]);
        $storeRes->assertRedirect();

        $sc = \App\Domains\StockCorrection\Models\StockCorrection::where('tenant_id', $this->tenant->id)->latest('id')->firstOrFail();
        $this->assertSame('submitted', $sc->status);
        $this->assertEquals(2.0, (float) $sc->from_quantity);
        $this->assertEquals(2.0, (float) $sc->to_quantity);
        $this->assertEquals(2000.0, (float) $sc->quantity_kg);

        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('stock-corrections.approve', $sc->id))
            ->assertRedirect();

        $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('stock-corrections.complete', $sc->id))
            ->assertRedirect();

        $this->assertEquals(3.0, round(StockService::getAvailableStock($rm->id, $this->warehouse->id, $this->tenant->id), 4));
        $this->assertEquals(2.0, round(StockService::getAvailableStock($fg50->id, $this->warehouse->id, $this->tenant->id), 4));
    }

    public function test_dispatch_order_can_be_created_for_self_generated_invoice_without_sales_order(): void
    {
        $fg = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'IC Calcite 50kg',
            'sku' => 'IC-CALC-50',
            'type' => 'finished_good',
            'item_type' => 'Goods',
            'weight' => 50,
            'uom_id' => $this->mtUom->id,
            'cost_price' => 3000,
            'selling_price' => 5000,
            'status' => 'active',
        ]);

        StockService::recordInflow($this->tenant->id, $fg->id, $this->warehouse->id, 10.0, 3000, 'Opening Stock', 1);

        $invoice = \App\Domains\Sales\Models\Invoice::create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'sales_order_id' => null,
            'invoice_number' => 'INV-SELF-DO-001',
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->toDateString(),
            'subtotal' => 25000,
            'tax_amount' => 0,
            'total_amount' => 25000,
            'status' => 'Posted',
            'inter_company_pending_dispatch' => true,
        ]);

        $invoiceItem = $invoice->items()->create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $fg->id,
            'warehouse_id' => $this->warehouse->id,
            'description' => $fg->name,
            'quantity' => 5.0,
            'unit_price' => 5000,
            'total_amount' => 25000,
        ]);

        // 1. Opening DO create with ?invoice_id=... renders invoice & its items cleanly without requiring SO
        $createRes = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->get(route('sales.dispatches.create', ['invoice_id' => $invoice->id]));

        $createRes->assertOk();
        $createRes->assertSee('INV-SELF-DO-001');
        $createRes->assertSee('IC Calcite 50kg');

        // 2. Submitting DO with invoice_id and sales_order_id = null succeeds, deducts stock, and completes pending DO
        $storeRes = $this->actingAs($this->admin)
            ->withHeader('X-Tenant', $this->tenant->slug)
            ->post(route('sales.dispatches.store'), [
                'dispatch_mode' => 'mr',
                'sales_order_id' => null,
                'invoice_id' => $invoice->id,
                'dispatch_date' => now()->toDateString(),
                'auto_dispatch' => '1',
                'items' => [
                    [
                        'invoice_item_id' => $invoiceItem->id,
                        'product_id' => $fg->id,
                        'warehouse_id' => $this->warehouse->id,
                        'quantity' => 5.0,
                    ],
                ],
            ]);

        $storeRes->assertRedirect();
        $storeRes->assertSessionHasNoErrors();

        $do = \App\Domains\Sales\Models\DispatchOrder::where('invoice_id', $invoice->id)->first();
        $this->assertNotNull($do);
        $this->assertNull($do->sales_order_id);
        $this->assertEquals($this->customer->id, $do->customer_id);
        $this->assertSame('Shipped', $do->status);

        $invoice->refresh();
        $this->assertFalse((bool) $invoice->inter_company_pending_dispatch);
        $this->assertEquals(5.0, round(StockService::getAvailableStock($fg->id, $this->warehouse->id, $this->tenant->id), 4));
        $this->assertEquals(1, \App\Domains\Sales\Models\Invoice::where('tenant_id', $this->tenant->id)->count());
    }
}

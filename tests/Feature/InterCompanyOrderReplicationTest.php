<?php

namespace Tests\Feature;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Tenant\TenantContext;
use App\Domains\CRM\Models\Customer;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Sales\Models\SalesOrder;
use App\Models\Access\Role;
use App\Models\Access\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class InterCompanyOrderReplicationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Tenant $otherTenant;
    private Company $companyA;
    private Company $companyB;
    private Company $otherTenantCompany;
    private Branch $branchA;
    private Branch $branchB;
    private User $user;
    private Product $product;
    private Warehouse $warehouseA;
    private Warehouse $warehouseB;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->seed(\Database\Seeders\RbacSeeder::class);

        $suffix = substr(str_replace('.', '', uniqid('', true)), -6);

        $this->tenant = Tenant::create([
            'name' => 'InterCo Tenant ' . $suffix,
            'slug' => 'interco-tenant-' . $suffix,
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        $this->otherTenant = Tenant::create([
            'name' => 'External Tenant ' . $suffix,
            'slug' => 'external-tenant-' . $suffix,
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        app(TenantContext::class)->set($this->tenant);

        $this->companyA = Company::create([
            'tenant_id' => $this->tenant->id,
            'company_name' => 'Alpha Manufacturing Ltd ' . $suffix,
            'legal_name' => 'Alpha Manufacturing Private Limited ' . $suffix,
            'gst_number' => '08AAAAA1111A1Z5',
            'address' => 'Plot 10, RIICO Industrial Area, Jaipur',
            'city' => 'Jaipur',
            'state' => 'Rajasthan',
            'country' => 'India',
            'currency' => 'INR',
            'email' => 'alpha-' . $suffix . '@example.com',
            'phone' => '9876543210',
        ]);

        $this->companyB = Company::create([
            'tenant_id' => $this->tenant->id,
            'company_name' => 'Beta Distribution Pvt Ltd ' . $suffix,
            'legal_name' => 'Beta Distribution Private Limited ' . $suffix,
            'gst_number' => '24BBBBB2222B1Z8',
            'address' => 'Plot 42, GIDC Estate, Ahmedabad',
            'city' => 'Ahmedabad',
            'state' => 'Gujarat',
            'country' => 'India',
            'currency' => 'INR',
            'email' => 'beta-' . $suffix . '@example.com',
            'phone' => '9123456789',
        ]);

        app(TenantContext::class)->set($this->otherTenant);
        $this->otherTenantCompany = Company::create([
            'company_name' => 'Foreign Tenant Corp ' . $suffix,
            'legal_name' => 'Foreign Tenant Corp Pvt Ltd',
            'gst_number' => '27CCCCC3333C1Z1',
            'state' => 'Maharashtra',
            'currency' => 'INR',
        ]);
        app(TenantContext::class)->set($this->tenant);

        $this->branchA = Branch::create([
            'company_id' => $this->companyA->id,
            'name' => 'Alpha HQ ' . $suffix,
            'code' => 'AHQ-' . $suffix,
            'status' => true,
        ]);

        $this->branchB = Branch::create([
            'company_id' => $this->companyB->id,
            'name' => 'Beta HQ ' . $suffix,
            'code' => 'BHQ-' . $suffix,
            'status' => true,
        ]);

        $role = Role::query()->whereNull('tenant_id')->where('slug', 'tenant_owner')->first()
            ?? Role::query()->whereNull('tenant_id')->where('slug', 'super_admin')->firstOrFail();

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA->id,
            'role_id' => $role->id,
            'name' => 'InterCo Admin ' . $suffix,
            'email' => 'interco_admin_' . $suffix . '@example.com',
            'password' => bcrypt('password'),
        ]);

        UserRole::create([
            'user_id' => $this->user->id,
            'role_id' => $role->id,
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branchA->id,
        ]);

        $this->warehouseA = Warehouse::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA->id,
            'name' => 'Alpha Main Warehouse ' . $suffix,
            'code' => 'AWH-' . $suffix,
            'status' => 'active',
        ]);

        $this->warehouseB = Warehouse::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->companyB->id,
            'branch_id' => $this->branchB->id,
            'name' => 'Beta Main Warehouse ' . $suffix,
            'code' => 'BWH-' . $suffix,
            'status' => 'active',
        ]);

        $this->product = Product::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->companyA->id,
            'name' => 'Industrial Valve ' . $suffix,
            'sku' => 'IV-' . $suffix,
            'selling_price' => 500,
            'cost_price' => 300,
            'gst_rate' => 18,
            'status' => 'active',
        ]);

        app(CompanyContext::class)->set($this->companyA);
        app(BranchContext::class)->set($this->branchA);
    }

    private function actAsCompanyA()
    {
        \Laravel\Sanctum\Sanctum::actingAs($this->user, ['*']);

        return $this->actingAs($this->user)
            ->withSession([
                'tenant_id' => $this->tenant->id,
                'company_id' => $this->companyA->id,
                'branch_id' => $this->branchA->id,
            ])
            ->withHeaders([
                'X-Company-Id' => (string) $this->companyA->id,
            ]);
    }

    public function test_live_self_company_check_endpoint_verifies_existing_and_missing_companies_within_tenant(): void
    {
        $responseFound = $this->actAsCompanyA()->getJson(route('crm.self-companies.check', [
            'self_company_id' => $this->companyB->id,
            'company_name' => $this->companyB->company_name,
        ]));

        $responseFound->assertOk()
            ->assertJson([
                'found' => true,
                'company' => [
                    'id' => $this->companyB->id,
                    'company_name' => $this->companyB->company_name,
                ],
                'warning' => null,
            ]);

        $responseByName = $this->actAsCompanyA()->getJson(route('api.crm.self-companies.check', [
            'company_name' => $this->companyB->company_name,
        ]));

        $responseByName->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('company.id', $this->companyB->id);

        $responseCrossTenant = $this->actAsCompanyA()->getJson(route('crm.self-companies.check', [
            'self_company_id' => $this->otherTenantCompany->id,
            'company_name' => $this->otherTenantCompany->company_name,
        ]));

        $responseCrossTenant->assertOk()
            ->assertJsonPath('found', false);
        $this->assertNotEmpty($responseCrossTenant->json('warning'));

        $responseMissing = $this->actAsCompanyA()->getJson(route('crm.self-companies.check', [
            'company_name' => 'NonExistent Subsidiary Pvt Ltd',
        ]));

        $responseMissing->assertOk()
            ->assertJsonPath('found', false);
        $this->assertStringContainsString('not found', strtolower((string) $responseMissing->json('warning')));
    }

    public function test_logging_customer_account_and_vendor_as_self_company_saves_with_warning_and_reflects_company_deletion(): void
    {
        // 1. Save a missing self-company customer via web POST (must NOT block saving)
        $respCust = $this->actAsCompanyA()->post(route('crm.customers.store'), [
            'name' => 'Missing Co Contact',
            'company_name' => 'Ghost Subsidiary Pvt Ltd',
            'email' => 'ghost-cust-' . uniqid() . '@example.com',
            'phone' => '9876500001',
            'status' => 'active',
            'is_self_company' => '1',
        ]);
        $respCust->assertRedirect(route('crm.customers.index'));
        $respCust->assertSessionHas('warning');

        $missingCustomer = Customer::withoutGlobalScopes()
            ->where('tenant_id', $this->tenant->id)
            ->where('company_name', 'Ghost Subsidiary Pvt Ltd')
            ->firstOrFail();

        $this->assertTrue((bool) $missingCustomer->is_self_company);
        $this->assertNull($missingCustomer->self_company_id);
        $this->assertFalse($missingCustomer->resolveSelfCompanyStatus()['found']);

        // Customer index & show render Company Not Found badge/banner
        $this->actAsCompanyA()->get(route('crm.customers.index'))
            ->assertOk()
            ->assertSee('Company Not Found');
        $this->actAsCompanyA()->get(route('crm.customers.show', $missingCustomer))
            ->assertOk()
            ->assertSee('Self Company Not Found in Database');

        // 2. Save a valid self-company Vendor via web POST, then verify list/show and deletion fallback
        $respVendor = $this->actAsCompanyA()->post(route('purchase.vendors.store'), [
            'name' => 'Beta Supplier Division',
            'company_name' => $this->companyB->company_name,
            'email' => 'beta-vend-' . uniqid() . '@example.com',
            'phone' => '9876500002',
            'status' => 'active',
            'is_self_company' => '1',
            'self_company_id' => $this->companyB->id,
        ]);
        $respVendor->assertRedirect();

        $linkedVendor = Vendor::withoutGlobalScopes()
            ->where('tenant_id', $this->tenant->id)
            ->where('company_name', $this->companyB->company_name)
            ->firstOrFail();

        $this->assertTrue((bool) $linkedVendor->is_self_company);
        $this->assertSame($this->companyB->id, (int) $linkedVendor->self_company_id);
        $this->assertTrue($linkedVendor->resolveSelfCompanyStatus()['found']);

        $this->actAsCompanyA()->get(route('purchase.vendors.index'))
            ->assertOk()
            ->assertSee('Self Company');
        $this->actAsCompanyA()->get(route('purchase.vendors.show', $linkedVendor))
            ->assertOk()
            ->assertSee('Internal Self Company Linked');

        // 3. Save a valid self-company Customer via web POST
        $respCustLinked = $this->actAsCompanyA()->post(route('crm.customers.store'), [
            'name' => 'Beta Distribution Contact',
            'company_name' => $this->companyB->company_name,
            'email' => 'beta-cust-' . uniqid() . '@example.com',
            'phone' => '9876500003',
            'status' => 'active',
            'is_self_company' => '1',
            'self_company_id' => $this->companyB->id,
        ]);
        $respCustLinked->assertRedirect(route('crm.customers.index'));

        $linkedCustomer = Customer::withoutGlobalScopes()
            ->where('tenant_id', $this->tenant->id)
            ->where('company_name', $this->companyB->company_name)
            ->where('company_id', $this->companyA->id)
            ->firstOrFail();

        $this->assertTrue($linkedCustomer->resolveSelfCompanyStatus()['found']);
        $this->actAsCompanyA()->get(route('crm.customers.show', $linkedCustomer))
            ->assertOk()
            ->assertSee('Internal Self Company Linked');

        // 4. Delete Company B from DB -> linkedVendor and linkedCustomer dynamically show Company Not Found!
        $this->companyB->delete();

        $linkedVendor->refresh();
        $linkedCustomer->refresh();
        $this->assertFalse($linkedVendor->resolveSelfCompanyStatus()['found']);
        $this->assertFalse($linkedCustomer->resolveSelfCompanyStatus()['found']);

        $this->actAsCompanyA()->get(route('purchase.vendors.index'))
            ->assertOk()
            ->assertSee('Company Not Found');
        $this->actAsCompanyA()->get(route('purchase.vendors.show', $linkedVendor))
            ->assertOk()
            ->assertSee('Self Company Not Found in Database');
    }

    public function test_company_a_sales_order_for_existing_company_b_holds_draft_and_generates_draft_po_in_company_b(): void
    {
        $customerB = Customer::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA->id,
            'name' => 'Beta Distribution Buyer',
            'company_name' => $this->companyB->company_name,
            'email' => $this->companyB->email,
            'phone' => '9123456789',
            'gstin' => $this->companyB->gst_number,
            'billing_address' => $this->companyB->address,
            'status' => 'active',
            'is_self_company' => true,
            'self_company_id' => $this->companyB->id,
        ]);

        $resp = $this->actAsCompanyA()->postJson(route('api.sales.orders.store'), [
            'customer_id' => $customerB->id,
            'order_date' => now()->format('Y-m-d'),
            'status' => 'Confirmed', // Must be forced to Draft (held for approval) for self-company orders
            'warehouse_id' => $this->warehouseA->id,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => 5,
                    'unit_price' => 450,
                    'tax_rate' => 18,
                ],
            ],
        ]);

        $resp->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('warning', null)
            ->assertJsonPath('inter_company.status', 'synced')
            ->assertJsonPath('inter_company.target_company_id', $this->companyB->id);

        $soId = (int) $resp->json('data.id');
        $poId = (int) $resp->json('inter_company.linked_order_id');

        $so = SalesOrder::withoutGlobalScopes()->with('items')->findOrFail($soId);
        $this->assertSame($this->companyA->id, (int) $so->company_id);
        $this->assertSame('Draft', $so->status);
        $this->assertTrue((bool) $so->is_inter_company);
        $this->assertSame('outgoing', $so->inter_company_direction);
        $this->assertSame('synced', $so->inter_company_status);
        $this->assertSame($this->companyB->id, (int) $so->inter_company_target_company_id);
        $this->assertSame($poId, (int) $so->inter_company_linked_order_id);

        $po = PurchaseOrder::withoutGlobalScopes()->with('items')->findOrFail($poId);
        $this->assertSame($this->companyB->id, (int) $po->company_id);
        $this->assertSame($this->branchB->id, (int) $po->branch_id);
        $this->assertSame('Draft', $po->status);
        $this->assertTrue((bool) $po->is_inter_company);
        $this->assertSame('incoming', $po->inter_company_direction);
        $this->assertSame('synced', $po->inter_company_status);
        $this->assertSame($this->companyA->id, (int) $po->inter_company_target_company_id);
        $this->assertSame($so->id, (int) $po->inter_company_linked_order_id);
        $this->assertSame($so->sales_order_number, $po->inter_company_linked_order_number);

        $this->assertCount(1, $po->items);
        $this->assertSame($this->product->id, (int) $po->items->first()->product_id);
        $this->assertEquals(5.0, (float) $po->items->first()->quantity);
        $this->assertEquals(450.0, (float) $po->items->first()->rate);

        // Assert no infinite loop generated additional SO or PO
        $this->assertSame(1, SalesOrder::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(1, PurchaseOrder::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());

        // Verify SO show page renders replication banner
        $this->actAsCompanyA()->get(route('sales.orders.show', $so))
            ->assertOk()
            ->assertSee('Inter-Company Order Replicated')
            ->assertSee($po->purchase_order_number);

        // Switch context to Company B and verify incoming Draft PO & approval queue rendering
        app(CompanyContext::class)->set($this->companyB);
        app(BranchContext::class)->set($this->branchB);

        $this->actingAs($this->user)
            ->withSession([
                'tenant_id' => $this->tenant->id,
                'company_id' => $this->companyB->id,
                'branch_id' => $this->branchB->id,
            ])
            ->withHeaders(['X-Company-Id' => (string) $this->companyB->id])
            ->get(route('purchase.orders.show', $po))
            ->assertOk()
            ->assertSee('Auto-Generated Inter-Company Purchase Order (Held for Approval)')
            ->assertSee($so->sales_order_number);

        app(CompanyContext::class)->set($this->companyA);
        app(BranchContext::class)->set($this->branchA);
    }

    public function test_company_a_purchase_order_for_existing_company_b_holds_draft_and_generates_draft_so_in_company_b(): void
    {
        $vendorB = Vendor::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA->id,
            'code' => 'VEND-IC-' . uniqid(),
            'name' => 'Beta Supplier Corp',
            'company_name' => $this->companyB->company_name,
            'email' => $this->companyB->email,
            'phone' => '9123456789',
            'gstin' => $this->companyB->gst_number,
            'address' => $this->companyB->address,
            'status' => 'active',
            'is_self_company' => true,
            'self_company_id' => $this->companyB->id,
        ]);

        $resp = $this->actAsCompanyA()->postJson(route('api.purchase.orders.store'), [
            'vendor_id' => $vendorB->id,
            'date' => now()->format('Y-m-d'),
            'location' => $this->warehouseA->name,
            'discount_type' => 'without_discount',
            'tax_type' => 'item_wise_tax',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'warehouse_id' => $this->warehouseA->id,
                    'quantity' => 8,
                    'unit_price' => 320,
                    'tax_rate' => 18,
                ],
            ],
        ]);

        $resp->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('warning', null)
            ->assertJsonPath('inter_company.status', 'synced')
            ->assertJsonPath('inter_company.target_company_id', $this->companyB->id);

        $poId = (int) $resp->json('data.id');
        $soId = (int) $resp->json('inter_company.linked_order_id');

        $po = PurchaseOrder::withoutGlobalScopes()->findOrFail($poId);
        $this->assertSame($this->companyA->id, (int) $po->company_id);
        $this->assertSame('Draft', $po->status);
        $this->assertTrue((bool) $po->is_inter_company);
        $this->assertSame('outgoing', $po->inter_company_direction);
        $this->assertSame('synced', $po->inter_company_status);
        $this->assertSame($soId, (int) $po->inter_company_linked_order_id);

        $so = SalesOrder::withoutGlobalScopes()->with('items')->findOrFail($soId);
        $this->assertSame($this->companyB->id, (int) $so->company_id);
        $this->assertSame($this->branchB->id, (int) $so->branch_id);
        $this->assertSame('Draft', $so->status);
        $this->assertTrue((bool) $so->is_inter_company);
        $this->assertSame('incoming', $so->inter_company_direction);
        $this->assertSame('synced', $so->inter_company_status);
        $this->assertSame($this->companyA->id, (int) $so->inter_company_target_company_id);
        $this->assertSame($po->id, (int) $so->inter_company_linked_order_id);
        $this->assertSame($po->purchase_order_number, $so->inter_company_linked_order_number);

        $this->assertCount(1, $so->items);
        $this->assertSame($this->product->id, (int) $so->items->first()->product_id);
        $this->assertEquals(8.0, (float) $so->items->first()->quantity);
        $this->assertEquals(320.0, (float) $so->items->first()->unit_price);

        $this->assertSame(1, PurchaseOrder::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(1, SalesOrder::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());

        // Switch context to Company B and verify incoming Draft SO rendering
        app(CompanyContext::class)->set($this->companyB);
        app(BranchContext::class)->set($this->branchB);

        $this->actingAs($this->user)
            ->withSession([
                'tenant_id' => $this->tenant->id,
                'company_id' => $this->companyB->id,
                'branch_id' => $this->branchB->id,
            ])
            ->withHeaders(['X-Company-Id' => (string) $this->companyB->id])
            ->get(route('sales.orders.show', $so))
            ->assertOk()
            ->assertSee('Auto-Generated Inter-Company Sales Order (Held for Approval)')
            ->assertSee($po->purchase_order_number);

        app(CompanyContext::class)->set($this->companyA);
        app(BranchContext::class)->set($this->branchA);
    }

    public function test_orders_for_missing_or_deleted_self_company_stay_in_company_a_with_warning_and_no_replication(): void
    {
        $customerGhost = Customer::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA->id,
            'name' => 'Removed Sister Co Customer',
            'company_name' => $this->companyB->company_name,
            'email' => 'removed-co@example.com',
            'status' => 'active',
            'is_self_company' => true,
            'self_company_id' => $this->companyB->id,
        ]);

        $vendorGhost = Vendor::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA->id,
            'code' => 'VEND-GHOST-' . uniqid(),
            'name' => 'Removed Sister Co Vendor',
            'company_name' => $this->companyB->company_name,
            'email' => 'removed-vend@example.com',
            'status' => 'active',
            'is_self_company' => true,
            'self_company_id' => $this->companyB->id,
        ]);

        // Delete Company B before orders are placed!
        $this->companyB->delete();

        // 1. Place SO from Company A against deleted Company B
        $soResp = $this->actAsCompanyA()->postJson(route('api.sales.orders.store'), [
            'customer_id' => $customerGhost->id,
            'order_date' => now()->format('Y-m-d'),
            'status' => 'Confirmed',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => 3,
                    'unit_price' => 400,
                    'tax_rate' => 18,
                ],
            ],
        ]);

        $soResp->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('inter_company.status', 'company_not_found');
        $this->assertNotEmpty($soResp->json('warning'));

        $so = SalesOrder::withoutGlobalScopes()->findOrFail((int) $soResp->json('data.id'));
        $this->assertSame($this->companyA->id, (int) $so->company_id);
        $this->assertSame('Draft', $so->status);
        $this->assertTrue((bool) $so->is_inter_company);
        $this->assertSame('company_not_found', $so->inter_company_status);
        $this->assertNull($so->inter_company_linked_order_id);

        // No PO created anywhere in tenant
        $this->assertSame(0, PurchaseOrder::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());

        $this->actAsCompanyA()->get(route('sales.orders.index'))
            ->assertOk()
            ->assertSee('Company Not Found');
        $this->actAsCompanyA()->get(route('sales.orders.show', $so))
            ->assertOk()
            ->assertSee('Warning: Target Company Not Found');

        // 2. Place PO from Company A against deleted Company B
        $poResp = $this->actAsCompanyA()->postJson(route('api.purchase.orders.store'), [
            'vendor_id' => $vendorGhost->id,
            'date' => now()->format('Y-m-d'),
            'location' => $this->warehouseA->name,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => 4,
                    'unit_price' => 250,
                    'tax_rate' => 18,
                ],
            ],
        ]);

        $poResp->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('inter_company.status', 'company_not_found');
        $this->assertNotEmpty($poResp->json('warning'));

        $po = PurchaseOrder::withoutGlobalScopes()->findOrFail((int) $poResp->json('data.id'));
        $this->assertSame($this->companyA->id, (int) $po->company_id);
        $this->assertTrue((bool) $po->is_inter_company);
        $this->assertSame('company_not_found', $po->inter_company_status);
        $this->assertNull($po->inter_company_linked_order_id);

        // Still only the original 1 SO (no SO generated for deleted Company B)
        $this->assertSame(1, SalesOrder::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());

        $this->actAsCompanyA()->get(route('purchase.orders.index'))
            ->assertOk()
            ->assertSee('Company Not Found');
        $this->actAsCompanyA()->get(route('purchase.orders.show', $po))
            ->assertOk()
            ->assertSee('Warning: Target Company Not Found');
    }

    public function test_external_non_self_company_orders_do_not_replicate(): void
    {
        $extCustomer = Customer::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA->id,
            'name' => 'External Client',
            'status' => 'active',
            'is_self_company' => false,
        ]);

        $extVendor = Vendor::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA->id,
            'code' => 'VEND-EXT-' . uniqid(),
            'name' => 'External Supplier',
            'status' => 'active',
            'is_self_company' => false,
        ]);

        $soResp = $this->actAsCompanyA()->postJson(route('api.sales.orders.store'), [
            'customer_id' => $extCustomer->id,
            'order_date' => now()->format('Y-m-d'),
            'status' => 'Confirmed',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => 2,
                    'unit_price' => 500,
                ],
            ],
        ]);
        $soResp->assertCreated()->assertJsonPath('warning', null);

        $so = SalesOrder::withoutGlobalScopes()->findOrFail((int) $soResp->json('data.id'));
        $this->assertSame('Confirmed', $so->status);
        $this->assertFalse((bool) $so->is_inter_company);
        $this->assertSame(0, PurchaseOrder::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());

        $poResp = $this->actAsCompanyA()->postJson(route('api.purchase.orders.store'), [
            'vendor_id' => $extVendor->id,
            'date' => now()->format('Y-m-d'),
            'location' => $this->warehouseA->name,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => 2,
                    'unit_price' => 300,
                ],
            ],
        ]);
        $poResp->assertCreated()->assertJsonPath('warning', null);

        $po = PurchaseOrder::withoutGlobalScopes()->findOrFail((int) $poResp->json('data.id'));
        $this->assertFalse((bool) $po->is_inter_company);
        $this->assertSame(1, SalesOrder::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());
    }
}

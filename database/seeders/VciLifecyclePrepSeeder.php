<?php

namespace Database\Seeders;

use App\Core\Tenant\TenantRunner;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Production\Services\QualityInspectionService;
use App\Domains\Purchase\Models\PurchaseRequisition;
use App\Domains\Purchase\Models\PurchaseRequisitionItem;
use App\Domains\Purchase\Services\PurchaseRequisitionService;
use App\Domains\Purchase\Services\VendorBillService;
use App\Domains\Weighbridge\Models\WeighbridgeTicket;
use App\Domains\Weighbridge\Services\WeighbridgeService;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Seeds Part B Steps 1-10 of docs/vci_demo_verification_guide.md on top of an already-seeded VciDemoSeeder database,
 * leaving the system ready to test Production (Joint Run, DCS, Costing, Lab/CoA) and Sales (Dispatch, Invoice, Receipt)
 * from the frontend.
 *
 * Run:
 *   php artisan db:seed --class=VciLifecyclePrepSeeder
 */
class VciLifecyclePrepSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::query()->orderBy('id')->first();
        if (! $tenant) {
            $this->command?->error('No tenant found. Run VciDemoSeeder first.');

            return;
        }

        $company = Company::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderBy('id')->firstOrFail();
        $branch = Branch::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('company_id', $company->id)->orderBy('id')->firstOrFail();

        if (DB::table('purchase_orders')->where('tenant_id', $tenant->id)->where('purchase_order_number', 'PO-C')->exists()) {
            $this->command?->warn('PO-C already exists. VciLifecyclePrepSeeder appears to have already run.');

            return;
        }

        app(TenantRunner::class)->run($tenant, function () use ($tenant, $company, $branch): void {
            $wasUnguarded = Model::isUnguarded();
            Model::reguard();

            try {
                DB::transaction(function () use ($tenant, $company, $branch): void {
                    $this->cleanupPartialPrep((int) $tenant->id);
                    $this->seedPrep($tenant, $company, $branch);
                });
            } finally {
                if ($wasUnguarded) {
                    Model::unguard();
                }
            }

            (new VciStampPlantScopeSeeder())->stamp((int) $tenant->id, (int) $company->id, (int) $branch->id);
        });

        $this->command?->info('VciLifecyclePrepSeeder done. Ready for Step 11 (Production Run 70 MT) and Step 13 (Dispatch SO-106).');
    }

    private function seedPrep(Tenant $tenant, Company $company, Branch $branch): void
    {
        $now = now();
        $today = $now->toDateString();
        $scope = ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id];
        $stamp = ['created_at' => $now, 'updated_at' => $now];

        $admin = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'admin@example.com')->firstOrFail();
        $operator = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'weighbridge@example.com')->first() ?? $admin;
        $analyst = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'qc.analyst@example.com')->first() ?? $admin;
        $qcHead = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'qc.head@example.com')->first() ?? $admin;
        $clerk = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'receipt.clerk@example.com')->first() ?? $admin;
        $buyer = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'purchase.head@example.com')->first() ?? $admin;

        Auth::setUser($admin);

        $lightOil = DB::table('products')->where('tenant_id', $tenant->id)->where('sku', 'FG-LO')->first();
        $crudeTar = DB::table('products')->where('tenant_id', $tenant->id)->where('sku', 'RM-001')->first();
        $tankFarmId = (int) DB::table('warehouses')->where('tenant_id', $tenant->id)->where('code', 'TF-1')->value('id');
        $tank101Id = (int) DB::table('tanks')->where('tenant_id', $tenant->id)->where('code', 'T-101')->value('id');
        $vendor1 = DB::table('vendors')->where('tenant_id', $tenant->id)->where('code', 'V-01')->first();
        if (! $lightOil || ! $crudeTar || ! $tankFarmId || ! $tank101Id || ! $vendor1) {
            throw new \RuntimeException('Missing VCI master data (FG-LO, RM-001, TF-1, T-101, or V-01). Run VciDemoSeeder first.');
        }

        // 1-4. Lead -> Customer & Account -> Deal -> Quotation -> Sales Order (1 MT FG-LO) + Material Requirement
        $address = 'Bhubaneswar, Odisha 751001';
        $customerId = DB::table('customers')->where('tenant_id', $tenant->id)->where('email', 'purchase@utkalsolvents.example')->value('id')
            ?: DB::table('customers')->insertGetId($scope + $stamp + [
                'name' => 'Utkal Solvents Pvt Ltd',
                'company_name' => 'Utkal Solvents Pvt Ltd',
                'email' => 'purchase@utkalsolvents.example',
                'phone' => '9876500011',
                'billing_address' => $address,
                'shipping_address' => $address,
                'status' => 'active',
                'opening_balance' => 0,
                'opening_balance_type' => 'debit',
            ]);

        $accountId = DB::table('crm_accounts')->where('tenant_id', $tenant->id)->where('account_number', 'C-06')->value('id')
            ?: DB::table('crm_accounts')->insertGetId($scope + $stamp + [
                'customer_id' => $customerId,
                'account_number' => 'C-06',
                'name' => 'Utkal Solvents Pvt Ltd',
                'email' => 'purchase@utkalsolvents.example',
                'phone' => '9876500011',
                'industry_type' => 'Chemicals',
                'credit_limit' => 500000,
                'city' => 'Bhubaneswar',
                'state' => 'Odisha',
                'country' => 'India',
                'zip_code' => '751001',
                'status' => 'active',
            ]);

        $leadId = DB::table('leads')->insertGetId($scope + $stamp + [
            'lead_number' => 'LD-009',
            'lead_type' => 'b2b',
            'company_name' => 'Utkal Solvents Pvt Ltd',
            'company_email' => 'purchase@utkalsolvents.example',
            'contact_person' => 'Ravi Das',
            'phone' => '9876500011',
            'source' => 'Referral',
            'requirement' => 'Light oil 1 MT',
            'status' => 'Converted',
            'call_date' => $now,
            'crm_account_id' => $accountId,
            'is_customer' => 1,
            'converted_at' => $now,
            'product_ids' => json_encode([$lightOil->id]),
            'product_items' => json_encode([['product_id' => $lightOil->id, 'quantity' => 1]]),
        ]);

        $dealId = DB::table('crm_deals')->insertGetId($scope + $stamp + [
            'crm_account_id' => $accountId,
            'deal_number' => 'DL-2026-00009',
            'title' => 'Light oil 1 MT',
            'estimated_value' => 68440,
            'stage' => 'Won',
            'probability' => 100,
            'closing_date' => $today,
            'lead_source' => 'Referral',
            'product_ids' => json_encode([$lightOil->id]),
            'product_items' => json_encode([['product_id' => $lightOil->id, 'quantity' => 1]]),
        ]);

        DB::table('leads')->where('id', $leadId)->update(['crm_deal_id' => $dealId]);

        $soSubtotal = 58000.00;
        $soTax = 10440.00;
        $soTotal = 68440.00;

        $quotationId = DB::table('quotations')->insertGetId($scope + $stamp + [
            'lead_id' => $leadId,
            'crm_account_id' => $accountId,
            'crm_deal_id' => $dealId,
            'revision_number' => 0,
            'is_current' => true,
            'quotation_number' => '106',
            'quotation_date' => $today,
            'expiry_date' => $now->copy()->addDays(7)->toDateString(),
            'status' => 'Converted',
            'tax_mode' => 'exclusive',
            'tax_type' => 'intra_state',
            'discount_type' => 'order_wise',
            'subtotal' => $soSubtotal,
            'tax' => $soTax,
            'cgst' => $soTax / 2,
            'sgst' => $soTax / 2,
            'igst' => 0,
            'discount' => 0,
            'total_amount' => $soTotal,
            'terms_conditions' => 'Quotation valid for 7 days.',
        ]);

        DB::table('quotation_items')->insert($stamp + [
            'tenant_id' => $tenant->id,
            'quotation_id' => $quotationId,
            'product_id' => $lightOil->id,
            'item_name' => $lightOil->name,
            'quantity' => 1,
            'unit_price' => 58000,
            'tax_rate' => 18,
            'discount' => 0,
            'amount' => $soSubtotal,
        ]);

        $salesOrderId = DB::table('sales_orders')->insertGetId($scope + $stamp + [
            'customer_id' => $customerId,
            'quotation_id' => $quotationId,
            'crm_deal_id' => $dealId,
            'sales_order_number' => '106',
            'order_date' => $today,
            'status' => 'Confirmed',
            'billing_address' => $address,
            'shipping_address' => $address,
            'payment_terms' => 'Net 30 Days',
            'discount_type' => 'without_discount',
            'tax_mode' => 'exclusive',
            'tax_type' => 'item_wise_tax',
            'gst_type' => 'cgst_sgst',
            'subtotal' => $soSubtotal,
            'tax' => $soTax,
            'discount' => 0,
            'total_amount' => $soTotal,
            'notes' => 'Lifecycle test order: 1 MT Light Oil.',
        ]);

        $salesOrderItemId = DB::table('sales_order_items')->insertGetId($scope + $stamp + [
            'sales_order_id' => $salesOrderId,
            'product_id' => $lightOil->id,
            'warehouse_id' => $tankFarmId,
            'item_name' => $lightOil->name,
            'quantity' => 1,
            'unit_price' => 58000,
            'tax_rate' => 18,
            'discount' => 0,
            'amount' => $soSubtotal,
            'status' => 'Pending',
        ]);

        $mrCount = DB::table('material_requirements')->where('tenant_id', $tenant->id)->count();
        $mrId = DB::table('material_requirements')->insertGetId($scope + $stamp + [
            'sales_order_id' => $salesOrderId,
            'requirement_number' => sprintf('MR-%s-%04d', $now->format('Y'), $mrCount + 1),
            'requirement_date' => $today,
            'status' => 'Pending',
        ]);

        DB::table('material_requirement_items')->insert($scope + $stamp + [
            'material_requirement_id' => $mrId,
            'sales_order_item_id' => $salesOrderItemId,
            'product_id' => $lightOil->id,
            'warehouse_id' => $tankFarmId,
            'quantity' => 1,
            'quantity_ordered' => 1,
            'quantity_reserved' => 0,
            'status' => 'Pending',
        ]);

        foreach (["tenant_{$tenant->id}_dup_graph_v2", "lead_ordered_statuses_{$tenant->id}", 'lead_ordered_statuses_0'] as $cacheKey) {
            Cache::forget($cacheKey);
        }
        $this->command?->line('  CRM & Sales: LD-009 -> DL-2026-00009 -> QT-106 -> SO-106 (Confirmed, 1 MT FG-LO)');

        // 5-7. Purchase Requisition -> Approved -> Purchase Order (PO-C: 20 MT RM-001 @ 28,000)
        $pr = app(PurchaseRequisitionService::class)->storeRequisition([
            'requisition_date' => $today,
            'expected_date' => $today,
            'source_type' => 'material_requirement',
            'material_requirement_id' => $mrId,
            'notes' => 'Lifecycle test: 20 MT crude tar for 70 MT distillation run.',
            'items' => [[
                'product_id' => $crudeTar->id,
                'warehouse_id' => $tankFarmId,
                'quantity' => 20,
                'estimated_cost' => 28000,
            ]],
        ], (int) $tenant->id);

        PurchaseRequisition::withoutGlobalScopes()->where('id', $pr->id)->update([
            'status' => 'Approved',
        ]);

        $poSubtotal = 20 * 28000; // 560,000
        $poTax = round($poSubtotal * 0.18, 2); // 100,800
        $poId = DB::table('purchase_orders')->insertGetId($scope + $stamp + [
            'purchase_order_number' => 'PO-C',
            'purchase_requisition_id' => $pr->id,
            'vendor_id' => $vendor1->id,
            'location' => 'Tank Farm',
            'date' => $today,
            'source_type' => 'requisition',
            'discount_type' => 'without_discount',
            'tax_type' => 'item_wise_tax',
            'gst_type' => 'cgst_sgst',
            'freight_terms' => 'to_pay',
            'freight_amount' => 0,
            'subtotal' => $poSubtotal,
            'discount_amount' => 0,
            'cgst_amount' => $poTax / 2,
            'sgst_amount' => $poTax / 2,
            'igst_amount' => 0,
            'tax_amount' => $poTax,
            'grand_total' => $poSubtotal + $poTax,
            'status' => 'Approved',
            'created_by' => $buyer->id,
            'approval_role' => 'vci_purchase_head',
            'approval_amount' => $poSubtotal,
            'approved_by' => $buyer->id,
            'approved_at' => $now,
            'notes' => 'Lifecycle test PO for 20 MT Crude Coal Tar into T-101.',
        ]);

        $poItemId = DB::table('purchase_order_items')->insertGetId($scope + $stamp + [
            'purchase_order_id' => $poId,
            'product_id' => $crudeTar->id,
            'line_type' => 'stock',
            'quantity' => 20,
            'received_qty' => 0,
            'rate' => 28000,
            'amount' => $poSubtotal,
            'discount_percent' => 0,
            'discount_amount' => 0,
            'tax_percent' => 18,
            'cgst_percent' => 9,
            'sgst_percent' => 9,
            'igst_percent' => 0,
            'cgst_amount' => $poTax / 2,
            'sgst_amount' => $poTax / 2,
            'igst_amount' => 0,
            'tax_amount' => $poTax,
            'total_amount' => $poSubtotal + $poTax,
        ]);

        $this->command?->line("  Purchase: {$pr->requisition_number} -> PO-C (Approved, 20 MT RM-001 @ 28,000)");

        // 8-10. Weighbridge Ticket (WB-0029) -> QC Inspection (Accepted) -> GRN into T-101 (LOT-C) + Vendor Bill (TEST-001)
        $weighbridge = app(WeighbridgeService::class);
        $inspections = app(QualityInspectionService::class);

        $ticket = $weighbridge->createTicket((int) $tenant->id, [
            'ticket_date' => $today,
            'vehicle_number' => 'OD02-TS-0101',
            'purchase_order_id' => $poId,
            'product_id' => (int) $crudeTar->id,
            'gross_kg' => 33600,
            'tare_kg' => 13600,
            'in_time' => $now->copy()->subMinutes(45)->toDateTimeString(),
            'out_time' => $now->toDateTimeString(),
            'mode' => 'auto',
            'documents_received' => array_fill_keys(array_keys(WeighbridgeTicket::DOCUMENTS), true),
        ], (int) $operator->id);

        $inspection = $weighbridge->openInspection($ticket, (int) $analyst->id);
        $inspection->load('results.parameter');
        $values = ['Water %' => 3.2, 'Density @ 20°C' => 1.186, 'Toluene insolubles %' => 5.0, 'Ash %' => 0.2];
        $rows = [];
        foreach ($inspection->results as $result) {
            $rows[] = ['parameter_id' => $result->parameter->id, 'value_numeric' => $values[$result->parameter->name]];
        }
        $inspections->recordResults($inspection->id, $rows, (int) $tenant->id);
        $inspections->approveInspection($inspection->id, (int) $qcHead->id, 'Lifecycle prep inspection accepted.', (int) $tenant->id);
        $ticket = $weighbridge->refreshDecision($ticket->fresh());

        $grn = $weighbridge->receiveIntoGrn(
            (int) $tenant->id,
            $poId,
            [$ticket->id],
            $tankFarmId,
            (int) $clerk->id,
            $tank101Id,
            'LOT-C'
        );

        $bill = app(VendorBillService::class)->createBillFromGrn($grn, (int) $tenant->id, 'TEST-001', $today);
        $this->command?->line("  Weighbridge & GRN: {$ticket->ticket_number} ({$ticket->disposition}) -> {$grn->grn_number} into T-101 (LOT-C) -> Bill {$bill->bill_number}");
    }

    private function cleanupPartialPrep(int $tenantId): void
    {
        $soIds = DB::table('sales_orders')->where('tenant_id', $tenantId)->where('sales_order_number', '106')->pluck('id');
        if ($soIds->isNotEmpty()) {
            $mrIds = DB::table('material_requirements')->where('tenant_id', $tenantId)->whereIn('sales_order_id', $soIds)->pluck('id');
            if ($mrIds->isNotEmpty()) {
                $prIds = DB::table('purchase_requisitions')->where('tenant_id', $tenantId)->where('source_type', 'material_requirement')->whereIn('source_id', $mrIds)->pluck('id');
                if ($prIds->isNotEmpty()) {
                    DB::table('purchase_requisition_items')->whereIn('purchase_requisition_id', $prIds)->delete();
                    DB::table('purchase_requisitions')->whereIn('id', $prIds)->delete();
                }
                DB::table('material_requirement_items')->whereIn('material_requirement_id', $mrIds)->delete();
                DB::table('material_requirements')->whereIn('id', $mrIds)->delete();
            }
            DB::table('sales_order_items')->whereIn('sales_order_id', $soIds)->delete();
            DB::table('sales_orders')->whereIn('id', $soIds)->delete();
        }
        $qIds = DB::table('quotations')->where('tenant_id', $tenantId)->where('quotation_number', '106')->pluck('id');
        if ($qIds->isNotEmpty()) {
            DB::table('quotation_items')->whereIn('quotation_id', $qIds)->delete();
            DB::table('quotations')->whereIn('id', $qIds)->delete();
        }
        DB::table('leads')->where('tenant_id', $tenantId)->where('lead_number', 'LD-009')->delete();
        DB::table('crm_deals')->where('tenant_id', $tenantId)->where('deal_number', 'DL-2026-00009')->delete();
    }
}

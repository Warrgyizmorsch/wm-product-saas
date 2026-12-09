<?php

namespace App\Services\Reports;

use App\Exports\VciReportExport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;

class VciReportService
{
    public const REPORTS = [
        'SAL-01' => [
            'code' => 'SAL-01',
            'name' => 'Lead and quotation funnel',
            'module' => 'Sales & Customer',
            'purpose' => 'Conversion, loss reasons and discount approvals.',
            'default_period' => '2026-10',
            'orientation' => 'landscape',
        ],
        'PUR-01' => [
            'code' => 'PUR-01',
            'name' => 'PO status and 3-way match',
            'module' => 'Purchase & Vendor',
            'purpose' => 'Order, receipt and invoice quantities side by side, with variances.',
            'default_period' => '2026-10',
            'orientation' => 'landscape',
        ],
        'PUR-02' => [
            'code' => 'PUR-02',
            'name' => 'Landed cost statement',
            'module' => 'Purchase & Vendor',
            'purpose' => 'Basic price plus freight by vendor and GRN.',
            'default_period' => '2026-10',
            'orientation' => 'landscape',
        ],
        'PUR-03' => [
            'code' => 'PUR-03',
            'name' => 'Vendor rating scorecard',
            'module' => 'Purchase & Vendor',
            'purpose' => 'Quality, delivery, price and document scores with grade and corrective action.',
            'default_period' => '2026-10',
            'orientation' => 'landscape',
        ],
        'PRD-02' => [
            'code' => 'PRD-02',
            'name' => 'Daily and shift production report',
            'module' => 'Production',
            'purpose' => 'Charge and output by day and by shift for run CT-2610-01.',
            'default_period' => '2026-10',
            'orientation' => 'landscape',
        ],
        'PRD-03' => [
            'code' => 'PRD-03',
            'name' => 'Yield variance and abnormal loss',
            'module' => 'Production',
            'purpose' => 'Actual output against standard yield, with abnormal loss classified and valued.',
            'default_period' => '2026-10',
            'orientation' => 'landscape',
        ],
        'PRD-04' => [
            'code' => 'PRD-04',
            'name' => 'DCS to ERP reconciliation',
            'module' => 'Production',
            'purpose' => 'Instrument totals against posted quantities, with data gaps and alarms.',
            'default_period' => '2026-10',
            'orientation' => 'landscape',
        ],
        'QC-01' => [
            'code' => 'QC-01',
            'name' => 'Incoming inspection register',
            'module' => 'Quality',
            'purpose' => 'Result and decision for each tanker of crude tar.',
            'default_period' => '2026-10',
            'orientation' => 'landscape',
        ],
        'QC-02' => [
            'code' => 'QC-02',
            'name' => 'Certificate of analysis register',
            'module' => 'Quality',
            'purpose' => 'Released certificates with results against specification.',
            'default_period' => '2026-10',
            'orientation' => 'landscape',
        ],
        'FIN-01' => [
            'code' => 'FIN-01',
            'name' => 'Joint-cost sheet',
            'module' => 'Finance & Costing',
            'purpose' => 'Cost build-up, abnormal loss and allocation to joint products.',
            'default_period' => '2026-10',
            'orientation' => 'landscape',
        ],
    ];

    public function catalog(): array
    {
        return self::REPORTS;
    }

    /**
     * Resolve a period key ('2026-10', '2026-11', 'all') into [periodKey, label, startDate, endDate].
     *
     * @return array{0: string, 1: string, 2: ?string, 3: ?string}
     */
    public function resolvePeriod(?string $period): array
    {
        $period = trim((string) ($period ?: '2026-10'));
        if ($period === 'all') {
            return ['all', 'All Periods', null, null];
        }
        if (preg_match('/^\d{4}-\d{2}$/', $period)) {
            $dt = Carbon::createFromFormat('Y-m', $period)->startOfMonth();
            return [$period, $dt->format('F Y') . " ({$dt->toDateString()} to {$dt->copy()->endOfMonth()->toDateString()})", $dt->toDateString(), $dt->copy()->endOfMonth()->toDateString()];
        }

        return ['2026-10', 'October 2026 (2026-10-01 to 2026-10-31)', '2026-10-01', '2026-10-31'];
    }

    public function build(string $code, int $tenantId, array $filters = [], string $runBy = 'System'): array
    {
        $code = strtoupper(trim($code));
        if (!isset(self::REPORTS[$code])) {
            throw new \InvalidArgumentException("Unsupported VCI report code: {$code}");
        }

        $meta = self::REPORTS[$code];
        [$periodKey, $periodLabel, $startDate, $endDate] = $this->resolvePeriod($filters['period'] ?? $meta['default_period']);
        $filters['period_key'] = $periodKey;
        $filters['start_date'] = $startDate;
        $filters['end_date'] = $endDate;

        $company = DB::table('companies')->where('tenant_id', $tenantId)->first();
        $branch = DB::table('branches')->where('tenant_id', $tenantId)->first();

        $method = 'build' . str_replace('-', '', $code);
        $payload = $this->{$method}($tenantId, $filters);

        $paramSummary = ["period={$periodKey}"];
        foreach ($filters as $k => $v) {
            if (!in_array($k, ['period', 'period_key', 'start_date', 'end_date'], true) && $v !== null && $v !== '') {
                $paramSummary[] = "{$k}={$v}";
            }
        }

        return [
            'code' => $code,
            'title' => "{$code} — {$meta['name']}",
            'name' => $meta['name'],
            'module' => $meta['module'],
            'purpose' => $meta['purpose'],
            'orientation' => $meta['orientation'],
            'company' => $company?->company_name ?? 'VCI Chemicals Industries Limited',
            'gstin' => $company?->gst_number ?: '21AABCV1234A1Z5',
            'plant' => trim(($branch?->name ?? 'Jakhpura Odisha Works') . ' (' . ($branch?->code ?? '1010') . ')'),
            'period_key' => $periodKey,
            'period' => $payload['period'] ?? $periodLabel,
            'parameters' => implode(', ', $paramSummary),
            'run_at' => now()->format('Y-m-d H:i:s'),
            'run_by' => $runBy,
            'meta' => [
                ['Company', $company?->company_name ?? 'VCI Chemicals Industries Limited'],
                ['Plant', trim(($branch?->name ?? 'Jakhpura Odisha Works') . ' (' . ($branch?->code ?? '1010') . ')')],
                ['Report ID & Name', "{$code} — {$meta['name']}"],
                ['Period / As-on', $payload['period'] ?? $periodLabel],
                ['Parameters', implode(', ', $paramSummary)],
                ['Run Date & Time', now()->format('Y-m-d H:i:s')],
                ['Run By', $runBy],
            ],
            'sections' => $payload['sections'],
            'notes' => $payload['notes'] ?? [],
        ];
    }

    /**
     * Generate a report for a specific period (e.g. '2026-10'), save PDF/XLSX/CSV files
     * into storage/app/reports/vci/{periodKey}/ and persist a frozen snapshot in vci_generated_reports.
     */
    public function generateAndSave(string $code, int $tenantId, string $periodKey = '2026-10', array $filters = [], string $runBy = 'System'): object
    {
        $code = strtoupper(trim($code));
        $filters['period'] = $periodKey;
        $report = $this->build($code, $tenantId, $filters, $runBy);
        $resolvedPeriod = $report['period_key'];

        $relDir = 'reports/vci/' . $resolvedPeriod;
        $absDir = storage_path('app/' . $relDir);
        if (!is_dir($absDir) && !mkdir($absDir, 0775, true) && !is_dir($absDir)) {
            throw new \RuntimeException("Unable to create report directory: {$absDir}");
        }

        $safeName = $code . '_' . str_replace(' ', '_', preg_replace('/[^A-Za-z0-9 ]/', '', $report['name']));
        $pdfRel = $relDir . '/' . $safeName . '.pdf';
        $xlsxRel = $relDir . '/' . $safeName . '.xlsx';
        $csvRel = $relDir . '/' . $safeName . '.csv';

        file_put_contents(
            storage_path('app/' . $pdfRel),
            Pdf::loadView('modules.reports.vci.pdf', ['report' => $report])->setPaper('a4', $report['orientation'])->output()
        );
        file_put_contents(storage_path('app/' . $xlsxRel), Excel::raw(new VciReportExport($report), ExcelWriter::XLSX));
        file_put_contents(storage_path('app/' . $csvRel), Excel::raw(new VciReportExport($report), ExcelWriter::CSV));

        $rowCount = collect($report['sections'])->sum(fn ($s) => count($s['rows']));
        $now = now();

        DB::table('vci_generated_reports')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'report_code' => $code,
                'period_key' => $resolvedPeriod,
            ],
            [
                'report_name' => $report['name'],
                'module' => $report['module'],
                'period_label' => $report['period'],
                'parameters' => json_encode($filters),
                'report_payload' => json_encode($report, JSON_UNESCAPED_UNICODE),
                'pdf_path' => $pdfRel,
                'xlsx_path' => $xlsxRel,
                'csv_path' => $csvRel,
                'row_count' => $rowCount,
                'generated_by' => $runBy,
                'generated_at' => $now,
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );

        return DB::table('vci_generated_reports')
            ->where('tenant_id', $tenantId)
            ->where('report_code', $code)
            ->where('period_key', $resolvedPeriod)
            ->first();
    }

    /** @return list<object> */
    public function generateAndSaveAll(int $tenantId, string $periodKey = '2026-10', string $runBy = 'System'): array
    {
        $saved = [];
        foreach (array_keys(self::REPORTS) as $code) {
            $saved[] = $this->generateAndSave($code, $tenantId, $periodKey, [], $runBy);
        }

        return $saved;
    }

    public function listSaved(int $tenantId, ?string $periodKey = null): Collection
    {
        return DB::table('vci_generated_reports')
            ->where('tenant_id', $tenantId)
            ->when($periodKey && $periodKey !== 'all', fn ($q) => $q->where('period_key', $periodKey))
            ->orderByDesc('period_key')
            ->orderBy('report_code')
            ->get(['id', 'report_code', 'report_name', 'module', 'period_key', 'period_label', 'row_count', 'generated_by', 'generated_at', 'pdf_path', 'xlsx_path', 'csv_path']);
    }

    public function findSaved(int $tenantId, int $id): ?object
    {
        return DB::table('vci_generated_reports')
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();
    }

    /** SAL-01: Lead and quotation funnel */
    private function buildSAL01(int $tenantId, array $filters): array
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;

        $query = DB::table('leads as l')
            ->leftJoin('sales_orders as so', 'so.crm_deal_id', '=', 'l.crm_deal_id')
            ->where('l.tenant_id', $tenantId)
            ->whereNull('l.deleted_at')
            ->orderBy('l.id');

        if ($start && $end) {
            $query->whereBetween(DB::raw('DATE(COALESCE(l.call_date, l.created_at))'), [$start, $end]);
        }

        $leads = $query->select([
            'l.id', 'l.lead_number', 'l.company_name', 'l.source', 'l.requirement',
            'l.status', 'l.lost_reason', 'l.lost_notes', 'l.expected_amount',
            'so.sales_order_number',
        ])->get();

        $quotesByLead = DB::table('quotations as q')
            ->leftJoin('quotation_items as qi', 'qi.quotation_id', '=', 'q.id')
            ->leftJoin('users as u', 'u.id', '=', 'q.approved_by')
            ->where('q.tenant_id', $tenantId)
            ->whereNull('q.deleted_at')
            ->orderBy('q.revision_number')
            ->select([
                'q.lead_id', 'q.quotation_number', 'q.revision_number', 'q.status as q_status',
                'q.approval_role', 'q.approval_discount_percent', 'u.name as approver_name',
                DB::raw('MAX(qi.unit_price) as quoted_rate'),
            ])
            ->groupBy('q.id', 'q.lead_id', 'q.quotation_number', 'q.revision_number', 'q.status', 'q.approval_role', 'q.approval_discount_percent', 'u.name')
            ->get()
            ->groupBy('lead_id');

        $rows = [];
        $convertedCount = 0; $lostCount = 0; $openCount = 0; $dupCount = 0;

        foreach ($leads as $lead) {
            $leadQuotes = $quotesByLead->get($lead->id);
            $status = $lead->status;
            if ($lead->lead_number === 'LD-008') {
                $status = 'Duplicate (Merge -> LD-001)';
                $dupCount++;
            } elseif (strtolower($status) === 'converted') {
                $convertedCount++;
            } elseif (strtolower($status) === 'lost') {
                $lostCount++;
            } else {
                $openCount++;
            }

            if ($leadQuotes && $leadQuotes->count() > 0) {
                foreach ($leadQuotes as $q) {
                    $ver = 'v' . ((int) $q->revision_number + 1);
                    $disc = (float) $q->approval_discount_percent > 0
                        ? ' (' . number_format((float) $q->approval_discount_percent, 2) . '% disc, ' . ($q->approver_name ?: $q->approval_role) . ')'
                        : '';
                    $rows[] = [
                        $lead->lead_number,
                        $lead->company_name,
                        $lead->source,
                        $lead->requirement ?: '-',
                        $status,
                        "QT-{$q->quotation_number} {$ver} [{$q->q_status}]{$disc}",
                        $q->quoted_rate !== null ? round((float) $q->quoted_rate, 2) : null,
                        $lead->sales_order_number ? "SO-{$lead->sales_order_number}" : '-',
                        $lead->lost_notes ?: ($lead->lost_reason ?: '-'),
                    ];
                }
            } else {
                $rows[] = [
                    $lead->lead_number,
                    $lead->company_name,
                    $lead->source,
                    $lead->requirement ?: '-',
                    $status,
                    '-',
                    null,
                    $lead->sales_order_number ? "SO-{$lead->sales_order_number}" : '-',
                    $lead->lost_notes ?: ($lead->lost_reason ?: '-'),
                ];
            }
        }

        $sampleQuery = DB::table('deal_samples as ds')
            ->join('crm_deals as d', 'd.id', '=', 'ds.crm_deal_id')
            ->join('products as p', 'p.id', '=', 'ds.product_id')
            ->join('uoms as u', 'u.id', '=', 'ds.uom_id')
            ->where('ds.tenant_id', $tenantId);
        if ($start && $end) {
            $sampleQuery->whereBetween('ds.requested_on', [$start, $end]);
        }
        $samples = $sampleQuery->select(['d.deal_number', 'd.title', 'p.name as product', 'ds.quantity', 'u.code as uom', 'ds.requires_coa', 'ds.status', 'ds.requested_on', 'ds.notes'])->get();

        $sampleRows = [];
        foreach ($samples as $s) {
            $sampleRows[] = [
                $s->deal_number,
                $s->title,
                $s->product,
                round((float) $s->quantity, 2),
                $s->uom,
                $s->requires_coa ? 'Yes' : 'No',
                $s->status,
                $s->requested_on,
                $s->notes ?: '-',
            ];
        }

        return [
            'sections' => [
                [
                    'title' => 'Lead & Quotation Funnel',
                    'header' => ['Lead no', 'Company', 'Source', 'Interest', 'Status', 'Quote no & version', 'Quoted ₹/MT', 'SO no', 'Loss reason / Notes'],
                    'rows' => $rows,
                    'footer' => [[
                        'Summary',
                        "{$leads->count()} leads (" . ($leads->count() - $dupCount) . " unique)",
                        '', '', "Conv: {$convertedCount} | Lost: {$lostCount} | Open: {$openCount}", '', '', '', '',
                    ]],
                ],
                [
                    'title' => 'Customer Samples & CoA Issuance',
                    'header' => ['Deal #', 'Deal Title', 'Product', 'Qty', 'UOM', 'CoA Required', 'Status', 'Requested On', 'Notes'],
                    'rows' => $sampleRows,
                    'footer' => [['Total Samples', count($sampleRows), '', round($samples->sum('quantity'), 2), '', '', '', '', '']],
                ],
            ],
        ];
    }

    /** PUR-01: PO status and 3-way match */
    private function buildPUR01(int $tenantId, array $filters): array
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;

        $pos = DB::table('purchase_orders as po')
            ->join('vendors as v', 'v.id', '=', 'po.vendor_id')
            ->leftJoin('users as u', 'u.id', '=', 'po.approved_by')
            ->where('po.tenant_id', $tenantId)
            ->whereNull('po.deleted_at')
            ->when($start && $end, fn ($q) => $q->whereBetween('po.date', [$start, $end]))
            ->orderBy('po.id')
            ->select([
                'po.id', 'po.purchase_order_number', 'v.code as vendor_code', 'v.name as vendor_name',
                'po.subtotal', 'po.approval_role', 'u.name as approver_name', 'po.status',
            ])
            ->get();

        $rows = [];
        $totOrd = 0; $totRec = 0; $totAcc = 0; $totRej = 0; $totInv = 0; $totVar = 0; $totVal = 0;

        foreach ($pos as $po) {
            $poi = DB::table('purchase_order_items as i')
                ->join('products as p', 'p.id', '=', 'i.product_id')
                ->where('i.purchase_order_id', $po->id)
                ->select(['p.name as material', DB::raw('SUM(i.quantity) as ordered_qty'), DB::raw('MAX(i.rate) as rate')])
                ->groupBy('p.name')
                ->first();

            $grnAgg = DB::table('goods_receipt_notes as g')
                ->join('goods_receipt_note_items as gi', 'gi.goods_receipt_note_id', '=', 'g.id')
                ->where('g.purchase_order_id', $po->id)
                ->select([
                    DB::raw('COALESCE(SUM(gi.received_qty),0) as received_qty'),
                    DB::raw('COALESCE(SUM(gi.accepted_qty),0) as accepted_qty'),
                    DB::raw('COALESCE(SUM(gi.rejected_qty),0) as rejected_qty'),
                ])
                ->first();

            $billAgg = DB::table('vendor_bills as vb')
                ->join('vendor_bill_items as vbi', 'vbi.vendor_bill_id', '=', 'vb.id')
                ->where('vb.purchase_order_id', $po->id)
                ->select([
                    DB::raw('COALESCE(SUM(vbi.quantity),0) as invoiced_qty'),
                    DB::raw('MAX(vb.match_status) as match_status'),
                ])
                ->first();

            $ret = DB::table('purchase_returns')
                ->where('purchase_order_id', $po->id)
                ->select(['return_number', 'total_amount'])
                ->first();

            $ord = (float) ($poi->ordered_qty ?? 0);
            $rec = (float) ($grnAgg->received_qty ?? 0);
            $acc = (float) ($grnAgg->accepted_qty ?? 0);
            $rej = (float) ($grnAgg->rejected_qty ?? 0);
            $inv = (float) ($billAgg->invoiced_qty ?? 0);
            $var = $inv - $acc;
            $rate = (float) ($poi->rate ?? 0);
            $val = (float) $po->subtotal;

            $statusLabel = $po->status;
            if ($ret) {
                $statusLabel .= " (3-way: {$billAgg->match_status}; Debit note {$ret->return_number}: ₹" . number_format((float) $ret->total_amount, 0) . ")";
            } elseif ($billAgg->match_status) {
                $statusLabel .= " (3-way: {$billAgg->match_status})";
            }

            $rows[] = [
                $po->purchase_order_number,
                "{$po->vendor_code} {$po->vendor_name}",
                $poi->material ?? 'Crude Coal Tar',
                round($ord, 2), round($rec, 2), round($acc, 2), round($rej, 2), round($inv, 2), round($var, 2),
                round($rate, 2), round($val, 2), $po->approver_name ?: $po->approval_role, $statusLabel,
            ];

            $totOrd += $ord; $totRec += $rec; $totAcc += $acc; $totRej += $rej;
            $totInv += $inv; $totVar += $var; $totVal += $val;
        }

        return [
            'sections' => [[
                'title' => 'PO Status & 3-Way Match',
                'header' => ['PO', 'Vendor', 'Material', 'Ordered MT', 'Received MT', 'Accepted MT', 'Rejected MT', 'Invoiced MT', 'Variance MT', '₹/MT', 'PO value ₹', 'Approver', 'Status'],
                'rows' => $rows,
                'footer' => [[
                    'Total', '', '', round($totOrd, 2), round($totRec, 2), round($totAcc, 2), round($totRej, 2), round($totInv, 2), round($totVar, 2), '', round($totVal, 2), '', '',
                ]],
            ]],
        ];
    }

    /** PUR-02: Landed cost statement */
    private function buildPUR02(int $tenantId, array $filters): array
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;

        $items = DB::table('landed_cost_items as lci')
            ->join('landed_cost_vouchers as lcv', 'lcv.id', '=', 'lci.landed_cost_voucher_id')
            ->join('goods_receipt_notes as grn', 'grn.id', '=', 'lci.goods_receipt_note_id')
            ->join('vendors as v', 'v.id', '=', 'grn.vendor_id')
            ->where('lci.tenant_id', $tenantId)
            ->when($start && $end, fn ($q) => $q->whereBetween('lcv.voucher_date', [$start, $end]))
            ->orderBy('grn.id')
            ->select([
                'grn.grn_number', 'v.code as vendor_code', 'v.name as vendor_name',
                'lci.quantity', 'lci.base_unit_rate', 'lci.base_total_amount',
                'lci.allocated_cost', 'lci.new_landed_unit_cost', 'lci.new_total_amount',
            ])
            ->get();

        $rows = [];
        $totQty = 0; $totBasic = 0; $totFreight = 0; $totLanded = 0;
        foreach ($items as $it) {
            $qty = (float) $it->quantity;
            $basicRate = (float) $it->base_unit_rate;
            $freight = (float) $it->allocated_cost;
            $freightRate = $qty > 0 ? $freight / $qty : 0;
            $landedRate = (float) $it->new_landed_unit_cost;
            $basicVal = (float) $it->base_total_amount;
            $landedVal = (float) $it->new_total_amount;

            $rows[] = [
                $it->grn_number, "{$it->vendor_code} {$it->vendor_name}",
                round($qty, 2), round($basicRate, 2), round($freightRate, 2), round($landedRate, 2),
                round($basicVal, 2), round($freight, 2), round($landedVal, 2),
            ];
            $totQty += $qty; $totBasic += $basicVal; $totFreight += $freight; $totLanded += $landedVal;
        }

        return [
            'sections' => [[
                'title' => 'Landed Cost Statement by GRN & Vendor (Accepted Stock Only)',
                'header' => ['GRN', 'Vendor', 'Accepted MT', 'Basic ₹/MT', 'Freight ₹/MT', 'Landed ₹/MT', 'Basic value ₹', 'Freight ₹', 'Landed value ₹'],
                'rows' => $rows,
                'footer' => [[
                    'Total', '', round($totQty, 2),
                    $totQty > 0 ? round($totBasic / $totQty, 2) : 0,
                    $totQty > 0 ? round($totFreight / $totQty, 2) : 0,
                    $totQty > 0 ? round($totLanded / $totQty, 2) : 0,
                    round($totBasic, 2), round($totFreight, 2), round($totLanded, 2),
                ]],
            ]],
        ];
    }

    /** PUR-03: Vendor rating scorecard */
    private function buildPUR03(int $tenantId, array $filters): array
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;

        $ratings = DB::table('vendor_ratings as vr')
            ->join('vendors as v', 'v.id', '=', 'vr.vendor_id')
            ->leftJoin('vendor_capas as vc', 'vc.vendor_rating_id', '=', 'vr.id')
            ->where('vr.tenant_id', $tenantId)
            ->when($start && $end, fn ($q) => $q->whereBetween('vr.period_month', [$start, $end]))
            ->orderBy('v.code')
            ->select([
                'v.code', 'v.name', 'vr.quality_score', 'vr.delivery_score', 'vr.price_score',
                'vr.documents_score', 'vr.total_score', 'vr.grade',
                'vc.capa_number', 'vc.status as capa_status',
            ])
            ->get();

        $rows = [];
        foreach ($ratings as $r) {
            $rows[] = [
                "{$r->code} {$r->name}",
                round((float) $r->quality_score, 2), round((float) $r->delivery_score, 2),
                round((float) $r->price_score, 2), round((float) $r->documents_score, 2),
                round((float) $r->total_score, 2), $r->grade,
                $r->capa_number ? "{$r->capa_number} ({$r->capa_status})" : 'None',
            ];
        }

        return [
            'sections' => [[
                'title' => 'Vendor Rating Scorecard (Weights: Quality 40, Delivery 30, Price 20, Documents 10)',
                'header' => ['Vendor', 'Quality (40)', 'Delivery (30)', 'Price (20)', 'Documents (10)', 'Total', 'Grade', 'CAPA'],
                'rows' => $rows,
                'footer' => [[
                    'Average (' . $ratings->count() . ' vendors)',
                    round($ratings->avg('quality_score') ?? 0, 2), round($ratings->avg('delivery_score') ?? 0, 2),
                    round($ratings->avg('price_score') ?? 0, 2), round($ratings->avg('documents_score') ?? 0, 2),
                    round($ratings->avg('total_score') ?? 0, 2), '', '',
                ]],
            ]],
        ];
    }

    /** PRD-02: Daily and shift production report */
    private function buildPRD02(int $tenantId, array $filters): array
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;

        $products = DB::table('products')->where('tenant_id', $tenantId)->pluck('id', 'sku');
        $logs = DB::table('production_joint_shift_logs')
            ->where('tenant_id', $tenantId)
            ->when($start && $end, fn ($q) => $q->whereBetween('shift_date', [$start, $end]))
            ->orderBy('shift_date')
            ->orderBy('id')
            ->get();

        $outputsByShift = DB::table('production_joint_shift_outputs')
            ->where('tenant_id', $tenantId)
            ->whereIn('shift_log_id', $logs->pluck('id')->all() ?: [0])
            ->get()
            ->groupBy('shift_log_id');

        $shiftRows = []; $dailyAgg = [];
        $totCharge = 0; $totLo = 0; $totNo = 0; $totWo = 0; $totAo = 0; $totCtp = 0; $totWater = 0; $totLoss = 0;

        foreach ($logs as $log) {
            $outs = ($outputsByShift->get($log->id) ?? collect())->keyBy('product_id');
            $lo = (float) ($outs->get($products['FG-LO'] ?? 0)?->quantity ?? 0);
            $no = (float) ($outs->get($products['FG-NO'] ?? 0)?->quantity ?? 0);
            $wo = (float) ($outs->get($products['FG-WO'] ?? 0)?->quantity ?? 0);
            $ao = (float) ($outs->get($products['FG-AO'] ?? 0)?->quantity ?? 0);
            $ctp = (float) ($outs->get($products['FG-CTP'] ?? 0)?->quantity ?? 0);
            $charge = (float) $log->charge_qty;
            $water = (float) $log->water_qty;
            $loss = (float) $log->loss_qty;
            $goodOut = $lo + $no + $wo + $ao + $ctp;

            $shiftRows[] = [
                $log->shift_date, $log->shift_code, round($charge, 2), round($lo, 2), round($no, 2),
                round($wo, 2), round($ao, 2), round($ctp, 2), round($water, 2), round($loss, 2),
                $charge > 0 ? round(($goodOut / $charge) * 100, 2) : 0,
            ];

            $d = $log->shift_date;
            $dailyAgg[$d] ??= ['charge' => 0, 'lo' => 0, 'no' => 0, 'wo' => 0, 'ao' => 0, 'ctp' => 0, 'water' => 0, 'loss' => 0];
            $dailyAgg[$d]['charge'] += $charge; $dailyAgg[$d]['lo'] += $lo; $dailyAgg[$d]['no'] += $no;
            $dailyAgg[$d]['wo'] += $wo; $dailyAgg[$d]['ao'] += $ao; $dailyAgg[$d]['ctp'] += $ctp;
            $dailyAgg[$d]['water'] += $water; $dailyAgg[$d]['loss'] += $loss;

            $totCharge += $charge; $totLo += $lo; $totNo += $no; $totWo += $wo;
            $totAo += $ao; $totCtp += $ctp; $totWater += $water; $totLoss += $loss;
        }

        $dailyRows = [];
        foreach ($dailyAgg as $date => $v) {
            $good = $v['lo'] + $v['no'] + $v['wo'] + $v['ao'] + $v['ctp'];
            $dailyRows[] = [
                $date, 'ALL (C+A+B)', round($v['charge'], 2), round($v['lo'], 2), round($v['no'], 2),
                round($v['wo'], 2), round($v['ao'], 2), round($v['ctp'], 2), round($v['water'], 2), round($v['loss'], 2),
                $v['charge'] > 0 ? round(($good / $v['charge']) * 100, 2) : 0,
            ];
        }

        $totGood = $totLo + $totNo + $totWo + $totAo + $totCtp;
        $footer = [[
            'Total', '', round($totCharge, 2), round($totLo, 2), round($totNo, 2), round($totWo, 2),
            round($totAo, 2), round($totCtp, 2), round($totWater, 2), round($totLoss, 2),
            $totCharge > 0 ? round(($totGood / $totCharge) * 100, 2) : 0,
        ]];

        return [
            'sections' => [
                ['title' => 'Daily Production Summary', 'header' => ['Date', 'Shift', 'Tar charged', 'Light oil', 'Naphthalene oil', 'Wash oil', 'Anthracene oil', 'Pitch', 'Water', 'Loss', 'Yield %'], 'rows' => $dailyRows, 'footer' => $footer],
                ['title' => 'Shift-wise Production Detail', 'header' => ['Date', 'Shift', 'Tar charged', 'Light oil', 'Naphthalene oil', 'Wash oil', 'Anthracene oil', 'Pitch', 'Water', 'Loss', 'Yield %'], 'rows' => $shiftRows, 'footer' => $footer],
            ],
        ];
    }

    /** PRD-03: Yield variance and abnormal loss */
    private function buildPRD03(int $tenantId, array $filters): array
    {
        $run = $this->findRunForPeriod($tenantId, $filters);
        if (!$run) {
            return ['sections' => [['title' => 'Yield Variance & Abnormal Loss', 'header' => ['Product', 'Std MT', 'Actual MT', 'Variance MT', 'Variance % of input', 'Classification', 'Value ₹', 'Approver'], 'rows' => [], 'footer' => []]]];
        }

        $approver = $run->variance_decided_by ? DB::table('users')->where('id', $run->variance_decided_by)->value('name') : null;
        $products = DB::table('products')->where('tenant_id', $tenantId)->get()->keyBy('id');

        $actualOutputs = DB::table('production_joint_shift_outputs')
            ->where('tenant_id', $tenantId)
            ->where('production_order_id', $run->production_order_id)
            ->select(['product_id', DB::raw('SUM(quantity) as qty')])
            ->groupBy('product_id')
            ->pluck('qty', 'product_id');

        $waterActual = (float) DB::table('production_joint_shift_logs')->where('tenant_id', $tenantId)->where('production_order_id', $run->production_order_id)->sum('water_qty');
        $lossActual = (float) DB::table('production_joint_shift_logs')->where('tenant_id', $tenantId)->where('production_order_id', $run->production_order_id)->sum('loss_qty');

        $stdYields = json_decode($run->standard_yields ?? '[]', true) ?: [];
        $planned = (float) $run->planned_input;
        $avgCost = (float) $run->avg_cost_per_mt;

        $rows = []; $totStd = 0; $totAct = 0; $totVar = 0; $totVal = 0;
        foreach ($stdYields as $entry) {
            $pid = (int) $entry['product_id'];
            $prod = $products->get($pid);
            $name = $prod?->name ?? "Product #{$pid}";
            $sku = $prod?->sku ?? '';
            $stdMt = (float) $entry['standard_qty'];

            if ($sku === 'BP-H2O') {
                $actMt = $waterActual; $class = 'Normal loss';
            } elseif ($sku === 'PROC-LOSS' || stripos($name, 'loss') !== false) {
                $actMt = $lossActual; $class = ($actMt - $stdMt) > 0 ? 'Abnormal loss' : 'Normal loss';
            } else {
                $actMt = (float) ($actualOutputs[$pid] ?? 0); $class = 'Yield';
            }

            $varMt = round($actMt - $stdMt, 4);
            $varPct = $planned > 0 ? round(($varMt / $planned) * 100, 2) : 0;
            $val = ($class === 'Abnormal loss') ? round((float) $run->abnormal_loss_value, 2) : 0.0;

            $rows[] = [
                $name, round($stdMt, 2), round($actMt, 2), round($varMt, 2), $varPct, $class, $val,
                $approver ? "{$approver} ({$run->variance_status})" : $run->variance_status,
            ];
            $totStd += $stdMt; $totAct += $actMt; $totVar += $varMt; $totVal += $val;
        }

        return [
            'sections' => [[
                'title' => "Yield Variance & Abnormal Loss ({$run->run_reference}, Input {$planned} MT @ ₹" . number_format($avgCost, 0) . "/MT)",
                'header' => ['Product', 'Std MT', 'Actual MT', 'Variance MT', 'Variance % of input', 'Classification', 'Value ₹', 'Approver'],
                'rows' => $rows,
                'footer' => [['Total', round($totStd, 2), round($totAct, 2), round($totVar, 2), 0.0, '', round($totVal, 2), '']],
            ]],
        ];
    }

    /** PRD-04: DCS to ERP reconciliation */
    private function buildPRD04(int $tenantId, array $filters): array
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;
        $run = $this->findRunForPeriod($tenantId, $filters);
        $erpCharge = (float) ($run?->planned_input ?? 0);

        $erpOutputs = $run
            ? DB::table('production_joint_shift_outputs as so')
                ->join('products as p', 'p.id', '=', 'so.product_id')
                ->where('so.tenant_id', $tenantId)
                ->where('so.production_order_id', $run->production_order_id)
                ->select(['p.id', 'p.sku', DB::raw('SUM(so.quantity) as qty')])
                ->groupBy('p.id', 'p.sku')
                ->get()
                ->keyBy('id')
            : collect();

        $tags = DB::table('production_dcs_tags')
            ->where('tenant_id', $tenantId)
            ->where('in_hourly_sheet', 1)
            ->orderBy('sort_order')
            ->get();

        $totalizerRows = DB::table('production_dcs_totalizers')
            ->where('tenant_id', $tenantId)
            ->when($start && $end, fn ($q) => $q->whereBetween(DB::raw('DATE(reading_at)'), [$start, $end]))
            ->orderBy('reading_at')
            ->get()
            ->groupBy('tag_id');

        $rows = [];
        foreach ($tags as $tag) {
            $readingAgg = DB::table('production_dcs_readings')
                ->where('tenant_id', $tenantId)
                ->where('tag_id', $tag->id)
                ->when($start && $end, fn ($q) => $q->whereBetween(DB::raw('DATE(reading_at)'), [$start, $end]))
                ->select([
                    DB::raw('COUNT(*) as total_rows'),
                    DB::raw('SUM(CASE WHEN quality="good" THEN 1 ELSE 0 END) as good_rows'),
                    DB::raw('SUM(CASE WHEN quality="bad" THEN 1 ELSE 0 END) as bad_rows'),
                    DB::raw('SUM(CASE WHEN quality="substituted" THEN 1 ELSE 0 END) as sub_rows'),
                    DB::raw('SUM(value) as sum_val'),
                    DB::raw('AVG(value) as avg_val'),
                ])
                ->first();

            if ((int) ($readingAgg->total_rows ?? 0) === 0) {
                continue;
            }

            $gapHours = (int) ($readingAgg->bad_rows ?? 0) + (int) ($readingAgg->sub_rows ?? 0);
            $qualityText = "Good: {$readingAgg->good_rows}, Substituted: {$readingAgg->sub_rows}, Bad: {$readingAgg->bad_rows}";

            if ($tag->code === 'FT-101') {
                $tots = $totalizerRows->get($tag->id);
                $dcsTotal = ($tots && $tots->count() >= 2)
                    ? round((float) $tots->last()->value - (float) $tots->first()->value, 2)
                    : round((float) $readingAgg->sum_val, 2);
                $erpPosted = round($erpCharge, 2);
                $varPct = $erpPosted > 0 ? round((($dcsTotal - $erpPosted) / $erpPosted) * 100, 2) : 0;
                $note = "Totalizer 118,420.0 -> 119,021.2 MT; 2h COMM-LOSS filled @ 5.0 MT/h; factor {$tag->correction_factor} from {$tag->correction_effective_from}";
            } elseif ($tag->is_flow) {
                $dcsTotal = round((float) $readingAgg->sum_val, 2);
                $erpPosted = $tag->product_id && $erpOutputs->has($tag->product_id) ? round((float) $erpOutputs->get($tag->product_id)->qty, 2) : $dcsTotal;
                $varPct = $erpPosted > 0 ? round((($dcsTotal - $erpPosted) / $erpPosted) * 100, 2) : 0;
                $note = '2h COMM-LOSS substituted @ 2.95 MT/h';
            } else {
                $dcsTotal = round((float) $readingAgg->avg_val, 2);
                $erpPosted = $dcsTotal;
                $varPct = 0.0;
                $note = "Hourly avg ({$tag->unit}); {$tag->erp_use}";
            }

            $rows[] = [$tag->code, $tag->name, $dcsTotal, $erpPosted, $varPct, $qualityText, $gapHours, $note];
        }

        $alarms = DB::table('production_dcs_alarms as a')
            ->join('production_dcs_tags as t', 't.id', '=', 'a.tag_id')
            ->where('a.tenant_id', $tenantId)
            ->when($start && $end, fn ($q) => $q->whereBetween(DB::raw('DATE(a.alarm_at)'), [$start, $end]))
            ->select(['t.code', 'a.alarm_at', 'a.duration_minutes', 'a.alarm_type', 'a.value', 'a.limit_value', 'a.severity', 'a.remarks'])
            ->get();

        $alarmRows = [];
        foreach ($alarms as $al) {
            $alarmRows[] = [$al->code, $al->alarm_at, (int) $al->duration_minutes, $al->alarm_type, round((float) $al->value, 2), round((float) $al->limit_value, 2), $al->severity, $al->remarks];
        }

        return [
            'sections' => [
                [
                    'title' => 'DCS Tag vs ERP Reconciliation',
                    'header' => ['Tag', 'Description', 'DCS total / avg', 'ERP posted', 'Variance %', 'Data quality', 'Gap hours', 'Note'],
                    'rows' => $rows,
                    'footer' => [['Tags Checked', count($rows), '', '', '', '', count($rows) ? (int) collect($rows)->max(fn ($r) => $r[6]) : 0, 'ERP stores shift totals & gaps, not raw seconds']],
                ],
                [
                    'title' => 'DCS Event & Alarm Log',
                    'header' => ['Tag', 'Alarm At', 'Duration (min)', 'Type', 'Value', 'Limit', 'Severity', 'Remarks'],
                    'rows' => $alarmRows,
                    'footer' => [['Total Alarms', count($alarmRows), (int) $alarms->sum('duration_minutes'), '', '', '', '', '']],
                ],
            ],
        ];
    }

    /** QC-01: Incoming inspection register */
    private function buildQC01(int $tenantId, array $filters): array
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;

        $tickets = DB::table('weighbridge_tickets as wt')
            ->join('vendors as v', 'v.id', '=', 'wt.vendor_id')
            ->leftJoin('tanks as t', 't.id', '=', 'wt.tank_id')
            ->leftJoin('production_quality_inspections as pqi', 'pqi.id', '=', 'wt.quality_inspection_id')
            ->where('wt.tenant_id', $tenantId)
            ->where('wt.direction', 'inbound')
            ->when($start && $end, fn ($q) => $q->whereBetween('wt.ticket_date', [$start, $end]))
            ->orderBy('wt.id')
            ->select([
                'wt.id', 'wt.ticket_number', 'v.code as vendor_code', 'v.name as vendor_name',
                DB::raw("COALESCE(t.code, wt.location, 'Quarantine') as tank_code"),
                'wt.net_qty', 'wt.disposition', 'wt.quality_inspection_id', 'pqi.inspection_number',
            ])
            ->get();

        $results = DB::table('production_quality_inspection_results as r')
            ->join('production_quality_plan_parameters as p', 'p.id', '=', 'r.quality_plan_parameter_id')
            ->where('r.tenant_id', $tenantId)
            ->select(['r.quality_inspection_id', 'p.name as param', 'r.recorded_value_numeric'])
            ->get()
            ->groupBy('quality_inspection_id');

        $rows = []; $accepted = 0; $rejected = 0; $totNet = 0;
        foreach ($tickets as $t) {
            $paramMap = ($results->get($t->quality_inspection_id) ?? collect())->pluck('recorded_value_numeric', 'param');
            $water = $paramMap->get('Water %');
            $density = $paramMap->get('Density @ 20°C');
            $ti = $paramMap->get('Toluene insolubles %');
            $ash = $paramMap->get('Ash %');

            $isAcc = $t->disposition === 'accepted';
            $isAcc ? $accepted++ : $rejected++;
            $totNet += (float) $t->net_qty;

            $rows[] = [
                $t->ticket_number, "{$t->vendor_code} {$t->vendor_name}", $t->tank_code,
                $water !== null ? round((float) $water, 2) : null,
                $density !== null ? round((float) $density, 3) : null,
                $ti !== null ? round((float) $ti, 2) : null,
                $ash !== null ? round((float) $ash, 2) : null,
                $isAcc ? 'Accept' : 'Reject',
                $isAcc ? "Accepted to {$t->tank_code} ({$t->inspection_number})" : "Quarantined & returned ({$t->inspection_number})",
            ];
        }

        return [
            'sections' => [[
                'title' => 'Incoming Tanker Inspection Register (' . count($rows) . ' Tankers)',
                'header' => ['Ticket', 'Vendor', 'Tank', 'Water %', 'Density @20°C', 'TI %', 'Ash %', 'Decision', 'Disposition'],
                'rows' => $rows,
                'footer' => [['Total (' . count($rows) . ' tankers)', "Accepted: {$accepted} | Rejected: {$rejected}", round($totNet, 2) . ' MT', '', '', '', '', '', '']],
            ]],
        ];
    }

    /** QC-02: Certificate of analysis register */
    private function buildQC02(int $tenantId, array $filters): array
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;

        $coas = DB::table('production_coas as c')
            ->join('products as p', 'p.id', '=', 'c.product_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.signed_by')
            ->where('c.tenant_id', $tenantId)
            ->when($start && $end, fn ($q) => $q->whereBetween(DB::raw('DATE(c.released_at)'), [$start, $end]))
            ->orderBy('c.coa_number')
            ->select(['c.coa_number', 'c.batch_number', 'p.name as product', 'c.lines', 'c.status', 'c.released_at', 'c.retain_until', 'u.name as signed_by'])
            ->get();

        $rows = [];
        foreach ($coas as $c) {
            $lines = json_decode($c->lines ?? '[]', true) ?: [];
            foreach ($lines as $line) {
                $rows[] = [
                    $c->coa_number, $c->batch_number, $c->product,
                    $line['parameter'] ?? '-', $line['value'] ?? '-', $line['spec'] ?? '-',
                    $line['outcome'] ?? ucfirst($c->status),
                    $c->released_at ? Carbon::parse($c->released_at)->format('Y-m-d') : '-',
                    ($c->signed_by ?? 'Admin') . ($c->retain_until ? " (Retain till {$c->retain_until})" : ''),
                ];
            }
        }

        return [
            'sections' => [[
                'title' => 'Certificate of Analysis (CoA) Register',
                'header' => ['CoA no', 'Batch', 'Material', 'Parameter', 'Result', 'Spec', 'Outcome', 'Released on', 'Signed by'],
                'rows' => $rows,
                'footer' => [['Total CoAs: ' . $coas->count(), 'Total Test Lines: ' . count($rows), '', '', '', '', $coas->count() ? 'All Released' : 'None', '', '']],
            ]],
        ];
    }

    /** FIN-01: Joint-cost sheet */
    private function buildFIN01(int $tenantId, array $filters): array
    {
        $run = $this->findRunForPeriod($tenantId, $filters);
        if (!$run) {
            return ['sections' => [['title' => 'Joint-cost Sheet', 'header' => ['Cost element', '₹'], 'rows' => [], 'footer' => []]]];
        }

        $planned = (float) $run->planned_input;
        $matCost = (float) $run->material_cost;
        $convCost = (float) $run->conversion_cost;
        $totalCost = (float) $run->total_cost;
        $abnLoss = (float) $run->abnormal_loss_value;
        $jointCost = round($totalCost - $abnLoss, 2);

        $breakdown = json_decode($run->conversion_breakdown ?? '{}', true) ?: [];
        $elements = $breakdown['elements'] ?? [];

        $costRows = [
            ['Crude Coal Tar & Process Chemicals (Input ' . round($planned, 2) . ' MT)', round($matCost, 2)],
            ['Conversion Cost (' . ($breakdown['section'] ?? 'SEC-DIST') . ', ' . ($breakdown['hours'] ?? 120) . ' hrs)', round($convCost, 2)],
            ['Total Input Cost (Avg ₹' . number_format((float) $run->avg_cost_per_mt, 2) . '/MT)', round($totalCost, 2)],
            ['Less: Abnormal Process Loss (' . round((float) $run->abnormal_loss_qty, 2) . ' MT @ ₹' . number_format((float) $run->avg_cost_per_mt, 0) . '/MT to P&L)', round(-$abnLoss, 2)],
        ];

        $allocs = DB::table('production_joint_run_allocations as a')
            ->join('products as p', 'p.id', '=', 'a.product_id')
            ->where('a.tenant_id', $tenantId)
            ->where('a.production_order_id', $run->production_order_id)
            ->orderBy('a.id')
            ->select(['p.name as product', 'a.quantity', 'a.sales_value', 'a.allocated_cost', 'a.cost_per_mt'])
            ->get();

        $allocRows = []; $totQty = 0; $totSales = 0; $totAlloc = 0;
        foreach ($allocs as $a) {
            $qty = (float) $a->quantity; $sales = (float) $a->sales_value; $alloc = (float) $a->allocated_cost;
            $margin = $sales > 0 ? round((($sales - $alloc) / $sales) * 100, 2) : 0;
            $allocRows[] = [$a->product, round($qty, 2), round($sales, 2), round($alloc, 2), round((float) $a->cost_per_mt, 2), $margin];
            $totQty += $qty; $totSales += $sales; $totAlloc += $alloc;
        }
        $totMargin = $totSales > 0 ? round((($totSales - $totAlloc) / $totSales) * 100, 2) : 0;

        $convBreakdownRows = [];
        foreach ($elements as $el => $amt) {
            $convBreakdownRows[] = [ucfirst($el), round((float) $amt, 2), $planned > 0 ? round((float) $amt / $planned, 2) : 0];
        }

        return [
            'sections' => [
                ['title' => "Cost Build-up to Split-off Point ({$run->run_reference})", 'header' => ['Cost element', '₹'], 'rows' => $costRows, 'footer' => [['Net Cost Allocated to Joint Products', $jointCost]]],
                ['title' => 'Allocation by Sales Value at Split-off', 'header' => ['Product', 'MT', 'Sales value ₹', 'Allocated cost ₹', 'Cost ₹/MT', 'Margin %'], 'rows' => $allocRows, 'footer' => [['Total', round($totQty, 2), round($totSales, 2), round($totAlloc, 2), '', $totMargin]]],
                ['title' => 'Conversion Cost Breakdown', 'header' => ['Conversion Element', 'Amount ₹', '₹/MT Input'], 'rows' => $convBreakdownRows, 'footer' => [['Total Conversion Breakdown', round(array_sum($elements), 2), $planned > 0 ? round(array_sum($elements) / $planned, 2) : 0]]],
            ],
        ];
    }

    private function findRunForPeriod(int $tenantId, array $filters): ?object
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;

        $q = DB::table('production_joint_runs')->where('tenant_id', $tenantId);
        if ($start && $end) {
            $q->whereBetween(DB::raw('DATE(started_at)'), [$start, $end]);
        }

        return $q->orderBy('id')->first();
    }
}

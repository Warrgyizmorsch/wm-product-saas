<?php

namespace App\Http\Controllers;

use App\Exports\VciReportExport;
use App\Services\Reports\VciReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

class VciReportController extends Controller
{
    public function __construct(
        private readonly VciReportService $reports,
    ) {
    }

    public function index(Request $request): View
    {
        $tenantId = require_tenant_id();
        $selectedPeriod = (string) $request->query('period', '2026-10');
        $savedReports = $this->reports->listSaved($tenantId);

        return view('modules.reports.vci.index', [
            'reports' => $this->reports->catalog(),
            'selectedPeriod' => $selectedPeriod,
            'savedReports' => $savedReports,
        ]);
    }

    public function generateAll(Request $request): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $period = (string) $request->input('period', '2026-10');
        $runBy = auth()->user()?->name ?? 'System';

        $this->reports->generateAndSaveAll($tenantId, $period, $runBy);

        return redirect()
            ->route('reports.vci.index', ['period' => $period])
            ->with('success', "Generated and saved all 10 VCI reports for period {$period}.");
    }

    public function generateOne(Request $request, string $code): RedirectResponse
    {
        $code = strtoupper($code);
        abort_unless(isset(VciReportService::REPORTS[$code]), 404);

        $tenantId = require_tenant_id();
        $period = (string) $request->input('period', '2026-10');
        $runBy = auth()->user()?->name ?? 'System';

        $saved = $this->reports->generateAndSave($code, $tenantId, $period, [], $runBy);

        return redirect()
            ->route('reports.vci.saved.show', $saved->id)
            ->with('success', "Saved snapshot for {$code} ({$saved->period_key}).");
    }

    public function show(Request $request, string $code): View
    {
        $code = strtoupper($code);
        abort_unless(isset(VciReportService::REPORTS[$code]), 404);

        $tenantId = require_tenant_id();
        $runBy = auth()->user()?->name ?? 'System';
        $period = (string) $request->query('period', '2026-10');
        $report = $this->reports->build($code, $tenantId, array_merge($request->query(), ['period' => $period]), $runBy);

        return view('modules.reports.vci.show', [
            'report' => $report,
            'selectedPeriod' => $period,
            'isSnapshot' => false,
            'snapshotId' => null,
        ]);
    }

    public function export(Request $request, string $code, string $format): Response
    {
        $code = strtoupper($code);
        abort_unless(isset(VciReportService::REPORTS[$code]), 404);
        abort_unless(in_array($format, ['pdf', 'xlsx', 'csv'], true), 404);

        $tenantId = require_tenant_id();
        $runBy = auth()->user()?->name ?? 'System';
        $period = (string) $request->query('period', '2026-10');
        $report = $this->reports->build($code, $tenantId, array_merge($request->query(), ['period' => $period]), $runBy);
        $filename = $code . '_' . $report['period_key'] . '_' . now()->format('Ymd');

        if ($format === 'pdf') {
            return Pdf::loadView('modules.reports.vci.pdf', ['report' => $report])
                ->setPaper('a4', $report['orientation'])
                ->download($filename . '.pdf');
        }

        $writerType = $format === 'csv' ? ExcelWriter::CSV : ExcelWriter::XLSX;

        return Excel::download(new VciReportExport($report), $filename . '.' . $format, $writerType);
    }

    public function showSaved(int $id): View
    {
        $tenantId = require_tenant_id();
        $saved = $this->reports->findSaved($tenantId, $id);
        abort_unless($saved !== null, 404);

        $report = json_decode($saved->report_payload, true);

        return view('modules.reports.vci.show', [
            'report' => $report,
            'selectedPeriod' => $saved->period_key,
            'isSnapshot' => true,
            'snapshotId' => $saved->id,
        ]);
    }

    public function exportSaved(int $id, string $format): Response
    {
        abort_unless(in_array($format, ['pdf', 'xlsx', 'csv'], true), 404);

        $tenantId = require_tenant_id();
        $saved = $this->reports->findSaved($tenantId, $id);
        abort_unless($saved !== null, 404);

        $pathCol = $format . '_path';
        $relPath = $saved->{$pathCol} ?? null;
        if ($relPath && is_file(storage_path('app/' . $relPath))) {
            return response()->download(storage_path('app/' . $relPath));
        }

        $report = json_decode($saved->report_payload, true);
        $filename = $saved->report_code . '_' . $saved->period_key;

        if ($format === 'pdf') {
            return Pdf::loadView('modules.reports.vci.pdf', ['report' => $report])
                ->setPaper('a4', $report['orientation'] ?? 'landscape')
                ->download($filename . '.pdf');
        }

        $writerType = $format === 'csv' ? ExcelWriter::CSV : ExcelWriter::XLSX;

        return Excel::download(new VciReportExport($report), $filename . '.' . $format, $writerType);
    }
}

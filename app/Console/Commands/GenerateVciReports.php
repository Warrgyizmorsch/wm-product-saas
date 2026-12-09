<?php

namespace App\Console\Commands;

use App\Services\Reports\VciReportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateVciReports extends Command
{
    protected $signature = 'vci:generate-reports {--tenant=1 : Tenant ID} {--period=2026-10 : Period (YYYY-MM or all)}';

    protected $description = 'Generate and persist all 10 VCI ERP reports for a period in DB and PDF/XLSX/CSV files';

    public function handle(VciReportService $service): int
    {
        $tenantId = (int) $this->option('tenant');
        $period = (string) $this->option('period');
        $runBy = DB::table('users')->where('tenant_id', $tenantId)->where('email', 'admin@example.com')->value('name') ?? 'Admin';

        $saved = $service->generateAndSaveAll($tenantId, $period, $runBy);
        foreach ($saved as $row) {
            $this->info(sprintf('Saved %-6s [%s] (%2d rows) -> PDF, XLSX, CSV', $row->report_code, $row->period_key, $row->row_count));
        }

        $this->info('All 10 reports generated and saved for period: ' . $period);
        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Domains\Production\Services\OperationTimeLogService;
use Illuminate\Console\Command;

class ProcessOperationAutoPauses extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'production:process-auto-pauses {--tenant= : Only process auto-pauses for this tenant ID}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Auto-pause running MES operations whose scheduled auto_pause_at timer has expired';

    /**
     * Execute the console command.
     */
    public function handle(OperationTimeLogService $timeLogService): int
    {
        $tenantId = $this->option('tenant') ? (int) $this->option('tenant') : null;
        $processed = $timeLogService->processExpiredAutoPauses($tenantId);

        $this->info("Successfully processed {$processed} expired operation auto-pause(s).");

        return self::SUCCESS;
    }
}

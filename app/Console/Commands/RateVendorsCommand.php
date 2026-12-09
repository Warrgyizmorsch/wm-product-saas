<?php

namespace App\Console\Commands;

use App\Domains\Purchase\Services\VendorRatingService;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** Month-end vendor rating (VCI PDF 5.1, tracker item 32): rates the month that just ended for every tenant. */
class RateVendorsCommand extends Command
{
    protected $signature = 'purchase:rate-vendors {--month= : Month to rate as YYYY-MM (default: last month)} {--tenant= : Only this tenant id}';

    protected $description = 'Calculate the monthly vendor rating scorecard (quality, delivery, price, documents) and raise CAPA records below grade A';

    public function handle(VendorRatingService $service): int
    {
        $month = $this->option('month')
            ? Carbon::createFromFormat('Y-m', (string) $this->option('month'))?->startOfMonth()
            : now()->subMonthNoOverflow()->startOfMonth();
        if (!$month) {
            $this->error('Give the month as YYYY-MM.');

            return self::FAILURE;
        }

        $tenantIds = $this->option('tenant') ? [(int) $this->option('tenant')] : Tenant::query()->pluck('id')->all();
        $rated = 0;
        foreach ($tenantIds as $tenantId) {
            // Automatic run: a vendor that already has its month-end card keeps it (snapshots are not replaced)
            $rated += $service->rateMonth((int) $tenantId, $month, null, null, true)->count();
        }

        $this->info("Vendor rating for {$month->format('F Y')}: {$rated} vendor(s) rated.");

        return self::SUCCESS;
    }
}

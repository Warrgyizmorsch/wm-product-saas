<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionAlertConfiguration;
use App\Domains\Production\Models\ProductionEventTimeline;
use App\Domains\Production\Models\ProductionMachineDowntime;
use Carbon\Carbon;

class AlertService
{
    public const DEDUP_WINDOW_MINUTES = 60;

    public function __construct(
        private readonly OeeCalculationService $oeeService,
        private readonly ProductionEventService $eventService
    ) {}

    /**
     * Audit machine metrics against alert thresholds and publish deduplicated events.
     */
    public function checkAlerts(int $tenantId): void
    {
        $start = Carbon::today()->startOfDay();
        $end   = Carbon::today()->endOfDay();

        // Load ALL configured rules for the tenant so explicitly disabled rules stay disabled
        $configs = ProductionAlertConfiguration::where('tenant_id', $tenantId)
            ->get()
            ->keyBy('alert_type');

        $oeeConfig   = $configs->get('oee_below_threshold');
        $scrapConfig = $configs->get('scrap_rate_high');
        $idleConfig  = $configs->get('machine_idle_limit');

        $oeeActive   = $oeeConfig ? (bool) $oeeConfig->active : true;
        $scrapActive = $scrapConfig ? (bool) $scrapConfig->active : true;
        $idleActive  = $idleConfig ? (bool) $idleConfig->active : true;

        $oeeLimit   = $oeeConfig ? (float) $oeeConfig->threshold : 80.00;
        $scrapLimit = $scrapConfig ? (float) $scrapConfig->threshold : 5.00;
        $idleLimit  = $idleConfig ? (float) $idleConfig->threshold : 60.00;

        // Preload recent Alert Fired events within cooldown window to avoid alert flooding
        $recentCutoff = now()->subMinutes(self::DEDUP_WINDOW_MINUTES);
        $recentAlerts = ProductionEventTimeline::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('event_type', 'Alert Fired')
            ->where('created_at', '>=', $recentCutoff)
            ->get(['machine_id', 'title']);

        $firedSet = [];
        foreach ($recentAlerts as $ev) {
            $firedSet[(int) $ev->machine_id . '|' . $ev->title] = true;
        }

        $machines = Machine::where('tenant_id', $tenantId)->get();
        $machineIds = $machines->pluck('id')->all();

        $openBreakdownsByMachine = empty($machineIds)
            ? collect()
            : ProductionMachineDowntime::where('tenant_id', $tenantId)
                ->whereIn('machine_id', $machineIds)
                ->where('category', 'Breakdown')
                ->where('status', 'open')
                ->get()
                ->groupBy('machine_id');

        $openIdleDowntimesByMachine = empty($machineIds)
            ? collect()
            : ProductionMachineDowntime::where('tenant_id', $tenantId)
                ->whereIn('machine_id', $machineIds)
                ->whereIn('category', ['Idle', 'Minor Stop', 'Waiting', 'Material Shortage', 'Operator Wait'])
                ->where('status', 'open')
                ->get()
                ->groupBy('machine_id');

        foreach ($machines as $machine) {
            $metrics = $this->oeeService->calculateForMachine($tenantId, (int) $machine->id, $start, $end);

            // 1. OEE threshold check
            if ($oeeActive && $metrics['oee'] < $oeeLimit && ($metrics['total_produced'] > 0 || $metrics['planned_run_time_minutes'] > 0)) {
                $this->emitAlert($tenantId, (int) $machine->id, 'Low OEE Alert', [
                    'description' => "Machine {$machine->name} is running at an OEE of {$metrics['oee']}% (Threshold: {$oeeLimit}%).",
                    'severity'    => $oeeConfig?->severity ?? 'warning',
                    'metadata'    => [
                        'alert_type' => 'oee_below_threshold',
                        'oee'        => $metrics['oee'],
                        'threshold'  => $oeeLimit,
                    ],
                ], $firedSet);
            }

            // 2. Scrap & Reject rate check (PX-14: good_quantity + scrapped + rejected = attempted)
            if ($scrapActive) {
                $goodQty   = (float) $metrics['good_quantity'];
                $scrapped  = (float) $metrics['scrapped_quantity'] + (float) $metrics['rejected_quantity'];
                $attempted = $goodQty + $scrapped;
                $scrapRate = $attempted > 0 ? round(($scrapped / $attempted) * 100.0, 2) : 0.00;

                if ($scrapRate > $scrapLimit) {
                    $this->emitAlert($tenantId, (int) $machine->id, 'High Scrap Rate Alert', [
                        'description' => "Machine {$machine->name} has a scrap/reject rate of {$scrapRate}% (Threshold: {$scrapLimit}%).",
                        'severity'    => $scrapConfig?->severity ?? 'critical',
                        'metadata'    => [
                            'alert_type' => 'scrap_rate_high',
                            'scrap_rate' => $scrapRate,
                            'threshold'  => $scrapLimit,
                        ],
                    ], $firedSet);
                }
            }

            // 3. Machine Idle Limit check
            if ($idleActive && $idleLimit > 0) {
                $idleMinutes = 0.0;
                $rawState = strtolower((string) ($machine->current_state ?? ''));
                if (in_array($rawState, ['idle', 'waiting', 'waiting material', 'waiting operator'], true) && $machine->updated_at) {
                    $idleMinutes = max(0.0, (float) $machine->updated_at->diffInMinutes(now(), false));
                }
                foreach ($openIdleDowntimesByMachine->get($machine->id, collect()) as $idleDt) {
                    if ($idleDt->start_time) {
                        $dtMins = max(0.0, (float) $idleDt->start_time->diffInMinutes(now(), false));
                        $idleMinutes = max($idleMinutes, $dtMins);
                    }
                }

                if ($idleMinutes > $idleLimit) {
                    $idleRounded = (int) round($idleMinutes);
                    $this->emitAlert($tenantId, (int) $machine->id, 'Machine Idle Limit Exceeded', [
                        'description' => "Machine {$machine->name} has remained idle for {$idleRounded} minutes (Limit: {$idleLimit} mins).",
                        'severity'    => $idleConfig?->severity ?? 'info',
                        'metadata'    => [
                            'alert_type'   => 'machine_idle_limit',
                            'idle_minutes' => $idleRounded,
                            'threshold'    => $idleLimit,
                        ],
                    ], $firedSet);
                }
            }

            // 4. Open Breakdown downtime exceeding 30 mins (Carbon 3 directional diff)
            foreach ($openBreakdownsByMachine->get($machine->id, collect()) as $ab) {
                if (!$ab->start_time) {
                    continue;
                }
                $dur = (int) floor(max(0.0, (float) $ab->start_time->diffInMinutes(now(), false)));
                if ($dur > 30) {
                    $this->emitAlert($tenantId, (int) $machine->id, 'Critical Breakdown Alert', [
                        'description' => "Machine {$machine->name} has been down due to breakdown for {$dur} minutes.",
                        'severity'    => 'critical',
                        'metadata'    => [
                            'alert_type'  => 'breakdown_critical',
                            'downtime_id' => $ab->id,
                            'duration'    => $dur,
                        ],
                    ], $firedSet);
                }
            }
        }
    }

    private function emitAlert(int $tenantId, int $machineId, string $title, array $payload, array &$firedSet): void
    {
        $dedupKey = $machineId . '|' . $title;
        if (isset($firedSet[$dedupKey])) {
            return;
        }

        $this->eventService->writeEvent($tenantId, [
            'machine_id'   => $machineId,
            'event_type'   => 'Alert Fired',
            'title'        => $title,
            'description'  => $payload['description'],
            'severity'     => $payload['severity'],
            'event_source' => 'AlertService',
            'metadata'     => $payload['metadata'] ?? [],
        ]);

        $firedSet[$dedupKey] = true;
    }
}

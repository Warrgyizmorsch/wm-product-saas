<?php

namespace App\Domains\Production\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Production\Models\ProductionAlertConfiguration;
use App\Domains\Production\Models\ProductionEventTimeline;
use App\Domains\Production\Services\AlertService;
use App\Domains\Production\Requests\UpdateAlertConfigurationRequest;
use Illuminate\Support\Facades\Gate;

class AlertController extends Controller
{
    private const DEFAULT_ALERT_RULES = [
        ['alert_type' => 'oee_below_threshold', 'threshold' => 80.00, 'severity' => 'warning'],
        ['alert_type' => 'scrap_rate_high', 'threshold' => 5.00, 'severity' => 'critical'],
        ['alert_type' => 'machine_idle_limit', 'threshold' => 60.00, 'severity' => 'info'],
    ];

    public function __construct(
        private readonly AlertService $alertService
    ) {}

    public function index()
    {
        Gate::authorize('view', ProductionAlertConfiguration::class);
        $tenantId = require_tenant_id();

        $existingByType = ProductionAlertConfiguration::where('tenant_id', $tenantId)
            ->get()
            ->keyBy('alert_type');

        // Read-only display of defaults when rows are not yet persisted (never mutate DB on GET)
        $alerts = collect(self::DEFAULT_ALERT_RULES)->map(function (array $rule) use ($existingByType, $tenantId) {
            if ($existingByType->has($rule['alert_type'])) {
                return $existingByType->get($rule['alert_type']);
            }
            $virtual = new ProductionAlertConfiguration([
                'tenant_id'  => $tenantId,
                'alert_type' => $rule['alert_type'],
                'threshold'  => $rule['threshold'],
                'severity'   => $rule['severity'],
                'active'     => true,
            ]);
            $virtual->id = 0;
            return $virtual;
        });

        // Include any additional persisted custom rules if present
        foreach ($existingByType as $type => $row) {
            if (!$alerts->contains('alert_type', $type)) {
                $alerts->push($row);
            }
        }

        // Fetch recent alert events for real-time log from production_event_timelines
        $recentEvents = ProductionEventTimeline::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('event_type', 'Alert Fired')
            ->orderBy('created_at', 'desc')
            ->paginate(10)
            ->withQueryString();

        return view('modules.production.intelligence.alerts', compact('alerts', 'recentEvents'));
    }

    public function evaluate()
    {
        Gate::authorize('manage', ProductionAlertConfiguration::class);
        $tenantId = require_tenant_id();

        $this->alertService->checkAlerts($tenantId);

        return redirect()
            ->route('production.intelligence.alerts.index')
            ->with('success', __('production.alert_check_executed'));
    }

    public function update(UpdateAlertConfigurationRequest $request, int $id)
    {
        Gate::authorize('manage', ProductionAlertConfiguration::class);
        $tenantId = require_tenant_id();

        $threshold = (float) $request->input('threshold');
        $alertType = $request->input('alert_type');

        if ($id > 0) {
            $alert = ProductionAlertConfiguration::where('tenant_id', $tenantId)->findOrFail($id);
            $alertType = $alert->alert_type;
        } else {
            abort_unless(is_string($alertType) && $alertType !== '', 422, 'Alert type is required.');
            $alert = ProductionAlertConfiguration::firstOrNew([
                'tenant_id'  => $tenantId,
                'alert_type' => $alertType,
            ]);
        }

        if (in_array($alertType, ['oee_below_threshold', 'scrap_rate_high'], true) && $threshold > 100.0) {
            return redirect()->back()->withErrors(['threshold' => 'Percentage alert threshold cannot exceed 100%.'])->withInput();
        }

        $alert->fill([
            'threshold' => $threshold,
            'severity'  => $request->input('severity'),
            'active'    => $request->has('active') ? (bool) $request->input('active') : false,
        ])->save();

        return redirect()->back()->with('success', __('production.alert_rule_updated'));
    }
}

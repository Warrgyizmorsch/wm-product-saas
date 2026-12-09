<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\ProductionDcsAlarm;
use App\Domains\Production\Models\ProductionDcsReading;
use App\Domains\Production\Models\ProductionDcsTag;
use App\Domains\Production\Models\ProductionDcsTotalizer;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Services\DcsDataService;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * DCS / SCADA data screens (VCI PDF 6.3): the hourly sheet and its entry form, data gaps and substitution, alarms, totalizer readings,
 * the DCS to ERP reconciliation (PRD-04) and the daily summary.
 */
class DcsController extends Controller
{
    public function __construct(private readonly DcsDataService $service)
    {
    }

    /** The hourly sheet of one day, as the table in PDF 6.3, plus the open gaps of the run. */
    public function index(Request $request): View
    {
        $tenantId = require_tenant_id();
        $run = $this->run($request);
        [$firstDay] = $this->service->runWindow($tenantId, $run);
        $date = $request->input('date') ?: ($firstDay ?? now()->toDateString());

        $grid = $this->service->hourlyGrid($tenantId, $run, $date);
        $open = $this->service->openItems($tenantId, $run);
        $alarms = ProductionDcsAlarm::with('tag')->where('tenant_id', $tenantId)
            ->when($run, fn ($q) => $q->where('run_reference', $run))
            ->whereBetween('alarm_at', [Carbon::parse($date)->startOfDay(), Carbon::parse($date)->endOfDay()])->orderBy('alarm_at')->get();

        return view('modules.production.dcs.index', [
            'run' => $run, 'date' => $date, 'runs' => $this->service->runReferences($tenantId), 'grid' => $grid,
            'bad' => $open['bad'], 'pending' => $open['pending'], 'alarms' => $alarms,
            'allTags' => ProductionDcsTag::where('tenant_id', $tenantId)->where('is_active', true)->where('in_hourly_sheet', true)->orderBy('sort_order')->get(),
            'reasonCodes' => ProductionDcsReading::REASON_CODES,
        ]);
    }

    public function create(Request $request): View
    {
        $tenantId = require_tenant_id();
        $tags = ProductionDcsTag::where('tenant_id', $tenantId)->where('is_active', true)->where('in_hourly_sheet', true)->orderBy('sort_order')->orderBy('code')->get();

        return view('modules.production.dcs.create', [
            'tags' => $tags,
            'runs' => $this->service->runReferences($tenantId),
            'orders' => ProductionOrder::where('tenant_id', $tenantId)->orderByDesc('id')->limit(50)->get(['id', 'order_number']),
            'date' => $request->input('date', now()->toDateString()),
            'hour' => (int) $request->input('hour', (int) now()->format('H')),
            'run' => $this->run($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'reading_date'        => ['required', 'date'],
            'reading_hour'        => ['required', 'integer', 'between:0,23'],
            'run_reference'       => ['nullable', 'string', 'max:40'],
            'production_order_id' => ['nullable', 'integer'],
            'quality'             => ['required', 'in:good,bad'],
            'values'              => ['nullable', 'array'],
            'values.*'            => ['nullable', 'numeric'],
            'remarks'             => ['nullable', 'string', 'max:500'],
        ]);

        $hour = Carbon::parse($data['reading_date'])->setTime((int) $data['reading_hour'], 0);
        $run = $this->clean($data['run_reference'] ?? null);

        try {
            $result = $this->service->saveHourly(
                require_tenant_id(), (int) auth()->id(), $hour, $run, $data['production_order_id'] ?? null,
                $data['quality'], $data['values'] ?? [], $data['remarks'] ?? null
            );
        } catch (\DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $next = $hour->copy()->addHour();
        $flash = redirect()
            ->route('production.dcs.readings.create', ['date' => $next->toDateString(), 'hour' => (int) $next->format('H'), 'run' => $run])
            ->with('success', "{$result['saved']} reading(s) saved for {$hour->format('d M Y H:i')}. The form is ready for the next hour.");
        if ($result['warnings']) {
            $flash->with('dcs_warnings', $result['warnings']);
        }

        return $flash;
    }

    public function substitute(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'tag_id'        => ['required', 'integer'],
            'from_date'     => ['required', 'date'],
            'from_hour'     => ['required', 'integer', 'between:0,23'],
            'to_date'       => ['required', 'date'],
            'to_hour'       => ['required', 'integer', 'between:0,23'],
            'value'         => ['required', 'numeric'],
            'reason_code'   => ['required', 'string', 'max:30'],
            'remarks'       => ['nullable', 'string', 'max:500'],
            'run_reference' => ['nullable', 'string', 'max:40'],
        ]);

        try {
            $n = $this->service->substitute(
                require_tenant_id(), (int) auth()->id(), (int) $data['tag_id'],
                Carbon::parse($data['from_date'])->setTime((int) $data['from_hour'], 0),
                Carbon::parse($data['to_date'])->setTime((int) $data['to_hour'], 0),
                (float) $data['value'], $data['reason_code'], $data['remarks'] ?? null, $this->clean($data['run_reference'] ?? null), null
            );
        } catch (\DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', "{$n} hour(s) substituted. They count in the DCS totals once a supervisor approves them.");
    }

    public function approve(Request $request): RedirectResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']]);
        $n = $this->service->approveSubstitutions(require_tenant_id(), (int) auth()->id(), $data['ids']);

        return back()->with('success', "{$n} substituted hour(s) approved.");
    }

    // ── Alarms ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function alarms(Request $request): View
    {
        $tenantId = require_tenant_id();
        $run = $this->run($request);
        $alarms = ProductionDcsAlarm::with(['tag', 'acknowledgedBy'])->where('tenant_id', $tenantId)
            ->when($run, fn ($q) => $q->where('run_reference', $run))
            ->when($request->filled('tag_id'), fn ($q) => $q->where('tag_id', (int) $request->input('tag_id')))
            ->orderByDesc('alarm_at')->paginate(15)->withQueryString();

        return view('modules.production.dcs.alarms', [
            'alarms' => $alarms, 'run' => $run, 'runs' => $this->service->runReferences($tenantId),
            'tags' => ProductionDcsTag::where('tenant_id', $tenantId)->where('is_active', true)->orderBy('sort_order')->orderBy('code')->get(),
            'orders' => ProductionOrder::where('tenant_id', $tenantId)->orderByDesc('id')->limit(50)->get(['id', 'order_number']),
        ]);
    }

    public function storeAlarm(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'tag_id'              => ['required', 'integer'],
            'alarm_date'          => ['required', 'date'],
            'alarm_time'          => ['required', 'date_format:H:i'],
            'duration_minutes'    => ['required', 'integer', 'min:0', 'max:1440'],
            'alarm_type'          => ['required', 'in:high,low'],
            'value'               => ['required', 'numeric'],
            'limit_value'         => ['nullable', 'numeric'],
            'severity'            => ['required', 'in:info,warning,critical'],
            'run_reference'       => ['nullable', 'string', 'max:40'],
            'production_order_id' => ['nullable', 'integer'],
            'remarks'             => ['nullable', 'string', 'max:500'],
        ]);

        $at = Carbon::parse($data['alarm_date'] . ' ' . $data['alarm_time']);
        try {
            $alarm = $this->service->logAlarm(
                require_tenant_id(), (int) auth()->id(), (int) $data['tag_id'], $at, (int) $data['duration_minutes'], $data['alarm_type'],
                (float) $data['value'], isset($data['limit_value']) ? (float) $data['limit_value'] : null, $data['severity'],
                $this->clean($data['run_reference'] ?? null), $data['production_order_id'] ?? null, $data['remarks'] ?? null
            );
        } catch (\Throwable $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('production.dcs.alarms.index', ['run' => $alarm->run_reference])
            ->with('success', 'Alarm logged and written to the production event log. It does not change any posted quantity.');
    }

    public function acknowledgeAlarm(int $id): RedirectResponse
    {
        $alarm = ProductionDcsAlarm::where('tenant_id', require_tenant_id())->findOrFail($id);
        $alarm->update(['acknowledged_by' => auth()->id(), 'acknowledged_at' => now()]);

        return back()->with('success', 'Alarm acknowledged.');
    }

    // ── Reconciliation, totalizers, summary ─────────────────────────────────────────────────────────────────────────────

    /** PRD-04 DCS to ERP reconciliation, with the totalizer entry and the S14 quick checks. */
    public function reconciliation(Request $request): View
    {
        $tenantId = require_tenant_id();
        $run = $this->run($request);
        [$first, $last] = $this->service->runWindow($tenantId, $run);
        $from = $request->input('from') ?: ($first ?? now()->toDateString());
        $to = $request->input('to') ?: ($last ?? now()->toDateString());
        $tagId = $request->filled('tag_id') ? (int) $request->input('tag_id') : null;

        $quick = null;
        if ($request->filled('qc_type') && is_numeric($request->input('qc_measured')) && is_numeric($request->input('qc_reference'))) {
            $quick = $this->service->quickCheck((string) $request->input('qc_type'), (float) $request->input('qc_measured'), (float) $request->input('qc_reference'));
        }

        return view('modules.production.dcs.reconciliation', [
            'run' => $run, 'runs' => $this->service->runReferences($tenantId), 'from' => $from, 'to' => $to, 'tagId' => $tagId,
            'rows' => $this->service->reconcile($tenantId, $run, $from, $to, $tagId),
            'tags' => ProductionDcsTag::where('tenant_id', $tenantId)->where('is_active', true)->orderBy('sort_order')->orderBy('code')->get(),
            'totalizers' => ProductionDcsTotalizer::with('tag')->where('tenant_id', $tenantId)
                ->when($run, fn ($q) => $q->where('run_reference', $run))->orderBy('reading_at')->get(),
            'quick' => $quick, 'limits' => ['totalizer' => DcsDataService::LIMIT_TOTALIZER_PERCENT, 'dip' => DcsDataService::LIMIT_DIP_PERCENT],
        ]);
    }

    public function storeTotalizer(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'tag_id'        => ['required', 'integer'],
            'read_date'     => ['required', 'date'],
            'read_time'     => ['required', 'date_format:H:i'],
            'value'         => ['required', 'numeric', 'min:0'],
            'run_reference' => ['nullable', 'string', 'max:40'],
            'remarks'       => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->service->saveTotalizer(
                require_tenant_id(), (int) auth()->id(), (int) $data['tag_id'], Carbon::parse($data['read_date'] . ' ' . $data['read_time']),
                (float) $data['value'], $this->clean($data['run_reference'] ?? null), $data['remarks'] ?? null
            );
        } catch (\DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Totalizer reading saved.');
    }

    public function destroyTotalizer(int $id): RedirectResponse
    {
        ProductionDcsTotalizer::where('tenant_id', require_tenant_id())->findOrFail($id)->delete();

        return back()->with('success', 'Totalizer reading removed.');
    }

    public function summary(Request $request): View
    {
        $tenantId = require_tenant_id();
        $run = $this->run($request);
        [$first, $last] = $this->service->runWindow($tenantId, $run);
        $from = $request->input('from') ?: ($first ?? now()->toDateString());
        $to = $request->input('to') ?: ($last ?? now()->toDateString());

        return view('modules.production.dcs.summary', [
            'run' => $run, 'runs' => $this->service->runReferences($tenantId), 'from' => $from, 'to' => $to,
            'data' => $this->service->dailySummary($tenantId, $run, $from, $to),
        ]);
    }

    private function run(Request $request): ?string
    {
        if ($request->has('run')) {
            return $this->clean($request->input('run'));
        }

        return $this->service->runReferences(require_tenant_id())->first();
    }

    private function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}

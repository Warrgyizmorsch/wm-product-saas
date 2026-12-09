<?php

namespace App\Domains\Purchase\Controllers;

use App\Domains\Inventory\Models\Vendor;
use App\Domains\Purchase\Models\VendorCapa;
use App\Domains\Purchase\Models\VendorRating;
use App\Domains\Purchase\Services\VendorRatingService;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Access\AccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Vendor rating scorecard (PUR-03) and the vendor CAPA records (VCI PDF 5.1, tracker item 32).
 * See = purchase.vendors.view; calculate and edit CAPA = purchase.vendors.edit.
 */
class VendorRatingController extends Controller
{
    public function __construct(private readonly VendorRatingService $service) {}

    private function allow(string $permission): void
    {
        $user = auth()->user();
        abort_unless($user, 401);
        abort_unless(
            ($user->is_super_admin ?? false) || app(AccessService::class)->allows($user, $permission, ['tenant_id' => $user->tenant_id]),
            403
        );
    }

    private function canEdit(): bool
    {
        $user = auth()->user();

        return $user && (($user->is_super_admin ?? false) || app(AccessService::class)->allows($user, 'purchase.vendors.edit', ['tenant_id' => $user->tenant_id]));
    }

    private function monthFrom(Request $request): Carbon
    {
        $value = (string) $request->input('month', '');
        if (preg_match('/^\d{4}-\d{2}$/', $value)) {
            return Carbon::createFromFormat('Y-m-d', $value . '-01')->startOfMonth();
        }

        return now()->subMonthNoOverflow()->startOfMonth();
    }

    // ───────────── Scorecard ─────────────

    public function index(Request $request): View
    {
        $this->allow('purchase.vendors.view');
        $tenantId = require_tenant_id();

        // With no month asked for, show the latest rated month (else last month)
        $month = $request->filled('month')
            ? $this->monthFrom($request)
            : (($latest = VendorRating::where('tenant_id', $tenantId)->max('period_month')) ? Carbon::parse($latest)->startOfMonth() : $this->monthFrom($request));

        // Every run of the month is kept as a snapshot. Shown: the run picked in the list, else the month-end card,
        // else (month still going on, or never closed) the latest run.
        $rows = VendorRating::where('tenant_id', $tenantId)->where('period_month', $month->toDateString())
            ->with(['vendor', 'capa'])->orderByDesc('id')->get();

        // Every snapshot of every month, newest first (one line per run)
        $history = VendorRating::where('tenant_id', $tenantId)->orderByDesc('id')->limit(1000)->get()
            ->groupBy('run_key')->map(fn ($group) => [
                'key' => $group->first()->run_key,
                'month' => $group->first()->period_month,
                'type' => $group->first()->run_type,
                'label' => $group->first()->typeLabel(),
                'at' => $group->first()->calculated_at,
                'by' => $group->first()->calculated_by,
                'until' => $group->first()->period_end,
                'count' => $group->count(),
                'grades' => $group->countBy('grade')->sortKeys()->map(fn ($n, $g) => "{$g} {$n}")->implode(' · '),
            ])->values();

        $runKey = (string) $request->input('run', '');
        $shown = $rows->where('run_key', $runKey);
        if ($runKey === '' || $shown->isEmpty()) {
            $runKey = '';
            $shown = $rows->where('run_type', VendorRating::TYPE_MONTHLY);
            if ($shown->isEmpty() && $rows->isNotEmpty()) {
                $shown = $rows->where('run_key', $rows->first()->run_key);
            }
        }

        $ratings = $shown
            ->when($request->filled('vendor_id'), fn ($c) => $c->where('vendor_id', (int) $request->vendor_id))
            ->sortByDesc('total_score')->values();

        $userNames = User::whereIn('id', $history->pluck('by')->filter()->unique())->pluck('name', 'id');

        return view('modules.purchase.vendor_ratings.index', [
            'ratings' => $ratings,
            'history' => $history,
            'runKey' => $runKey,
            'userNames' => $userNames,
            'month' => $month,
            'vendors' => Vendor::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'code']),
            'weights' => VendorRatingService::WEIGHTS,
            'canEdit' => $this->canEdit(),
        ]);
    }

    public function calculate(Request $request): RedirectResponse
    {
        $this->allow('purchase.vendors.edit');
        $tenantId = require_tenant_id();
        $request->validate(['month' => 'required|date_format:Y-m', 'vendor_id' => 'nullable|integer']);
        $month = $this->monthFrom($request);

        $ratings = $this->service->rateMonth($tenantId, $month, $request->filled('vendor_id') ? (int) $request->vendor_id : null, (int) auth()->id());

        if ($ratings->isEmpty()) {
            return redirect()->route('purchase.vendor-ratings.index', ['month' => $month->format('Y-m')])
                ->with('error', 'No vendor delivered in ' . $month->format('F Y') . ' so far (only tankers with a quality decision and receipts without a ticket count).');
        }

        $first = $ratings->first();
        $what = match ($first->run_type) {
            VendorRating::TYPE_INTERIM => 'Interim run saved: ' . $month->format('F Y') . ' up to ' . $first->period_end->format('d M Y') . '. No CAPA is raised from an interim run.',
            VendorRating::TYPE_RERUN => 'Re-run saved as a new snapshot. The month-end card of ' . $month->format('F Y') . ' is unchanged.',
            default => 'Month-end card of ' . $month->format('F Y') . ' saved.',
        };

        return redirect()->route('purchase.vendor-ratings.index', ['month' => $month->format('Y-m'), 'run' => $first->run_key])
            ->with('success', $ratings->count() . ' vendor(s) rated. ' . $what);
    }

    public function show(int $rating): View
    {
        $this->allow('purchase.vendors.view');
        $rating = VendorRating::where('tenant_id', require_tenant_id())->with(['vendor', 'capa'])->findOrFail($rating);

        return view('modules.purchase.vendor_ratings.show', ['rating' => $rating, 'weights' => VendorRatingService::WEIGHTS]);
    }

    // ───────────── Vendor CAPA records ─────────────

    public function capas(Request $request): View
    {
        $this->allow('purchase.vendors.view');
        $tenantId = require_tenant_id();

        $capas = VendorCapa::where('tenant_id', $tenantId)->with('vendor')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->orderByRaw("status = 'open' desc")->orderByDesc('period_month')->orderByDesc('id')->paginate(25)->withQueryString();

        return view('modules.purchase.vendor_ratings.capas', ['capas' => $capas]);
    }

    public function capaShow(int $capa): View
    {
        $this->allow('purchase.vendors.view');
        $tenantId = require_tenant_id();
        $capa = VendorCapa::where('tenant_id', $tenantId)->with(['vendor', 'rating', 'owner', 'closer'])->findOrFail($capa);

        return view('modules.purchase.vendor_ratings.capa', [
            'capa' => $capa,
            'users' => User::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']),
            'canEdit' => $this->canEdit(),
        ]);
    }

    public function capaUpdate(Request $request, int $capa): RedirectResponse
    {
        $this->allow('purchase.vendors.edit');
        $capa = VendorCapa::where('tenant_id', require_tenant_id())->findOrFail($capa);

        $data = $request->validate([
            'root_cause' => 'nullable|string|max:3000',
            'corrective_action' => 'nullable|string|max:3000',
            'preventive_action' => 'nullable|string|max:3000',
            'owner_id' => 'nullable|integer',
            'target_date' => 'nullable|date',
        ]);
        $capa->update($data);

        return back()->with('success', "CAPA {$capa->capa_number} saved.");
    }

    public function capaClose(Request $request, int $capa): RedirectResponse
    {
        $this->allow('purchase.vendors.edit');
        $capa = VendorCapa::where('tenant_id', require_tenant_id())->findOrFail($capa);
        $data = $request->validate(['closing_remarks' => 'nullable|string|max:3000']);

        if (!$capa->isOpen()) {
            return back()->with('error', "CAPA {$capa->capa_number} is already closed.");
        }
        if (trim((string) $capa->root_cause) === '' || (trim((string) $capa->corrective_action) === '' && trim((string) $capa->preventive_action) === '')) {
            return back()->with('error', 'Save the root cause and a corrective or preventive action before closing the CAPA.');
        }

        $capa->update([
            'status' => 'closed',
            'closing_remarks' => trim((string) ($data['closing_remarks'] ?? '')) ?: null,
            'closed_at' => now(),
            'closed_by' => auth()->id(),
        ]);

        return back()->with('success', "CAPA {$capa->capa_number} closed.");
    }
}

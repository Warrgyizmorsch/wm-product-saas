<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionEco;
use App\Domains\Production\Models\Routing;
use App\Domains\Production\Services\ProductionEcoService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ProductionEcoController extends Controller
{
    public function __construct(
        private readonly ProductionEcoService $ecoService
    ) {
    }

    public function index(Request $request): View
    {
        $this->authorize('viewAny', ProductionEco::class);

        $tenantId = require_tenant_id();

        $pendingApprovals = $this->ecoService->getPendingApprovals($tenantId);

        $query = ProductionEco::where('tenant_id', $tenantId)
            ->with([
                'product',
                'currentBom.product',
                'currentRouting',
                'creator',
            ]);

        if ($request->filled('status')) {
            $query->where('status', (string) $request->string('status'));
        }

        if ($request->filled('change_type')) {
            $query->where('change_type', (string) $request->string('change_type'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->string('search'));
            $query->where(function ($q) use ($search): void {
                $q->where('eco_number', 'LIKE', "%{$search}%")
                    ->orWhere('title', 'LIKE', "%{$search}%")
                    ->orWhereHas('currentBom', fn ($bq) => $bq->where('bom_number', 'LIKE', "%{$search}%")
                        ->orWhere('bom_name', 'LIKE', "%{$search}%"))
                    ->orWhereHas('currentRouting', fn ($rq) => $rq->where('routing_number', 'LIKE', "%{$search}%")
                        ->orWhere('name', 'LIKE', "%{$search}%"));
            });
        }

        $allowedSorts = ['created_at', 'eco_number', 'effective_date', 'status'];
        $sortBy = in_array($request->input('sort_by'), $allowedSorts, true)
            ? (string) $request->input('sort_by')
            : 'created_at';
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';

        $ecos = $query->orderBy($sortBy, $sortOrder)->paginate(10)->withQueryString();

        return view('modules.production.ecos.index', [
            'ecos' => $ecos,
            'pendingBoms' => $pendingApprovals['boms'],
            'pendingRoutings' => $pendingApprovals['routings'],
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorize('create', ProductionEco::class);

        $tenantId = require_tenant_id();
        $formData = $this->buildFormData($tenantId, null, $request);

        return view('modules.production.ecos.create', $formData);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', ProductionEco::class);

        $tenantId = require_tenant_id();
        $validated = $this->validateReworkOrder($request, $tenantId);

        try {
            $eco = $this->ecoService->createEco([
                ...$validated,
                'tenant_id' => $tenantId,
            ], auth()->id());

            return redirect()
                ->route('production.ecos.show', $eco->id)
                ->with('success', "ECO rework order {$eco->eco_number} issued and notification sent.");
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', $e->getMessage());
        }
    }

    public function show(int $id): View
    {
        $tenantId = require_tenant_id();
        $eco = ProductionEco::where('tenant_id', $tenantId)
            ->with([
                'product',
                'currentBom.product',
                'currentBom.routing',
                'currentRouting.boms.product',
                'approvals.user',
                'creator',
            ])
            ->findOrFail($id);

        $this->authorize('view', $eco);

        $relatedVersions = $this->ecoService->getRelatedVersions($eco);

        return view('modules.production.ecos.show', [
            'eco' => $eco,
            'relatedBoms' => $relatedVersions['boms'],
            'relatedRoutings' => $relatedVersions['routings'],
        ]);
    }

    public function edit(int $id): View
    {
        $tenantId = require_tenant_id();
        $eco = $this->findEcoForTenant($tenantId, $id);

        $this->authorize('update', $eco);

        return view('modules.production.ecos.create', $this->buildFormData($tenantId, $eco));
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $eco = $this->findEcoForTenant($tenantId, $id);

        $this->authorize('update', $eco);

        $validated = $this->validateReworkOrder($request, $tenantId);

        try {
            $eco = $this->ecoService->updateEco($eco, $validated, auth()->id());

            return redirect()
                ->route('production.ecos.show', $eco->id)
                ->with('success', "ECO {$eco->eco_number} updated and engineering notified.");
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', $e->getMessage());
        }
    }

    public function complete(Request $request, int $id): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $eco = $this->findEcoForTenant($tenantId, $id);

        $this->authorize('complete', $eco);

        $request->validate(['comments' => 'nullable|string|max:1000']);

        try {
            $this->ecoService->complete($eco, $request->input('comments'), auth()->id());

            return redirect()->back()->with('success', "ECO {$eco->eco_number} marked as completed.");
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function cancel(Request $request, int $id): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $eco = $this->findEcoForTenant($tenantId, $id);

        $this->authorize('cancel', $eco);

        $request->validate(['reason' => 'nullable|string|max:1000']);

        try {
            $this->ecoService->cancel($eco, $request->input('reason'), auth()->id());

            return redirect()->back()->with('warning', "ECO {$eco->eco_number} cancelled.");
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function notify(int $id): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $eco = $this->findEcoForTenant($tenantId, $id);

        $this->authorize('update', $eco);

        try {
            $this->ecoService->resendNotification($eco, auth()->id());

            return redirect()->back()->with('success', "Notification reminder sent for ECO {$eco->eco_number}.");
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function destroy(int $id): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $eco = $this->findEcoForTenant($tenantId, $id);

        $this->authorize('delete', $eco);

        $eco->delete();

        return redirect()
            ->route('production.ecos.index')
            ->with('success', 'ECO deleted successfully.');
    }

    /**
     * Accept (approve) a submitted BOM directly from the ECO screen.
     */
    public function approveBom(int $bomId): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $bom = ProductionBom::where('tenant_id', $tenantId)->findOrFail($bomId);

        $this->authorize('approve', $bom);

        try {
            $this->ecoService->approveBom($bom->id, (int) auth()->id());

            return redirect()
                ->back()
                ->with('success', "BOM {$bom->bom_number} (v{$bom->version}) approved successfully.");
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Reject a submitted BOM directly from the ECO screen.
     */
    public function rejectBom(Request $request, int $bomId): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $bom = ProductionBom::where('tenant_id', $tenantId)->findOrFail($bomId);

        $this->authorize('approve', $bom);

        $validated = $request->validate(['comments' => 'nullable|string|max:1000']);

        try {
            $this->ecoService->rejectBom($bom->id, (int) auth()->id(), $validated['comments'] ?? null);

            return redirect()
                ->back()
                ->with('warning', "BOM {$bom->bom_number} (v{$bom->version}) rejected and returned to draft.");
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Accept (approve) a submitted Routing directly from the ECO screen.
     */
    public function approveRouting(int $routingId): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $routing = Routing::where('tenant_id', $tenantId)->findOrFail($routingId);

        Gate::authorize('approve', $routing);

        try {
            $this->ecoService->approveRouting($routing->id, (int) auth()->id());

            return redirect()
                ->back()
                ->with('success', "Routing {$routing->routing_number} (v{$routing->version}) approved successfully.");
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Reject a submitted Routing directly from the ECO screen.
     */
    public function rejectRouting(Request $request, int $routingId): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $routing = Routing::where('tenant_id', $tenantId)->findOrFail($routingId);

        Gate::authorize('reject', $routing);

        $validated = $request->validate(['comments' => 'nullable|string|max:1000']);

        try {
            $this->ecoService->rejectRouting($routing->id, (int) auth()->id(), $validated['comments'] ?? null);

            return redirect()
                ->back()
                ->with('warning', "Routing {$routing->routing_number} (v{$routing->version}) rejected and returned to draft.");
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    private function findEcoForTenant(int $tenantId, int $id): ProductionEco
    {
        return ProductionEco::where('tenant_id', $tenantId)->findOrFail($id);
    }

    /**
     * Validate ECO Rework Order input strictly within the tenant (no target product required).
     */
    private function validateReworkOrder(Request $request, int $tenantId): array
    {
        $changeType = (string) $request->input('change_type', ProductionEco::CHANGE_TYPE_BOM);
        $includesBom = in_array($changeType, [
            ProductionEco::CHANGE_TYPE_BOM,
            ProductionEco::CHANGE_TYPE_BOM_AND_ROUTING,
        ], true);
        $includesRouting = in_array($changeType, [
            ProductionEco::CHANGE_TYPE_ROUTING,
            ProductionEco::CHANGE_TYPE_BOM_AND_ROUTING,
        ], true);

        return $request->validate([
            'title' => 'required|string|max:255',
            'change_type' => 'required|string|in:BOM_CHANGE,ROUTING_CHANGE,BOM_AND_ROUTING_CHANGE',
            'current_bom_id' => [
                Rule::requiredIf($includesBom),
                'nullable',
                'integer',
                Rule::exists('production_boms', 'id')->where('tenant_id', $tenantId)->whereNull('deleted_at'),
            ],
            'current_routing_id' => [
                Rule::requiredIf($includesRouting),
                'nullable',
                'integer',
                Rule::exists('routings', 'id')->where('tenant_id', $tenantId)->whereNull('deleted_at'),
            ],
            'effective_date' => 'required|date',
            'reason' => 'nullable|string|max:2000',
            'description' => 'nullable|string|max:5000',
        ], [
            'current_bom_id.required' => __('production.eco_bom_required'),
            'current_routing_id.required' => __('production.eco_routing_required'),
        ]);
    }

    /**
     * Build direct BOM & Routing dropdowns and prefill defaults for create/edit forms.
     *
     * @return array<string, mixed>
     */
    private function buildFormData(int $tenantId, ?ProductionEco $eco = null, ?Request $request = null): array
    {
        $boms = ProductionBom::where('tenant_id', $tenantId)
            ->with(['product', 'routing'])
            ->where(function ($q) use ($eco): void {
                $q->whereIn('status', [
                    ProductionBom::STATUS_APPROVED,
                    ProductionBom::STATUS_SCHEDULED,
                    ProductionBom::STATUS_DRAFT,
                    ProductionBom::STATUS_PENDING_APPROVAL,
                ]);
                if ($eco?->current_bom_id) {
                    $q->orWhere('id', $eco->current_bom_id);
                }
            })
            ->orderBy('bom_number')
            ->orderByDesc('revision')
            ->get();

        $routings = Routing::where('tenant_id', $tenantId)
            ->where(function ($q) use ($eco): void {
                $q->whereIn('status', [
                    Routing::STATUS_ACTIVE,
                    Routing::STATUS_SCHEDULED,
                    Routing::STATUS_DRAFT,
                    Routing::STATUS_PENDING_APPROVAL,
                ]);
                if ($eco?->current_routing_id) {
                    $q->orWhere('id', $eco->current_routing_id);
                }
            })
            ->orderBy('routing_number')
            ->orderByDesc('revision')
            ->get();

        $prefillBomId = null;
        $prefillRoutingId = null;
        $prefillChangeType = null;

        if (!$eco && $request) {
            if ($request->filled('bom_id')) {
                $prefillBomId = (int) $request->input('bom_id');
            } elseif ($request->filled('product_id')) {
                $matchedBom = $boms->firstWhere('product_id', (int) $request->input('product_id'));
                $prefillBomId = $matchedBom?->id;
            }

            if ($request->filled('routing_id')) {
                $prefillRoutingId = (int) $request->input('routing_id');
            }

            if ($prefillBomId && $prefillRoutingId) {
                $prefillChangeType = ProductionEco::CHANGE_TYPE_BOM_AND_ROUTING;
            } elseif ($prefillRoutingId) {
                $prefillChangeType = ProductionEco::CHANGE_TYPE_ROUTING;
            } elseif ($prefillBomId) {
                $prefillChangeType = ProductionEco::CHANGE_TYPE_BOM;
            }
        }

        return compact('eco', 'boms', 'routings', 'prefillBomId', 'prefillRoutingId', 'prefillChangeType');
    }
}

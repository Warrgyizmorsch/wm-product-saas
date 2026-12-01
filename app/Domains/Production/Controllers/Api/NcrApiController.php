<?php

namespace App\Domains\Production\Controllers\Api;

use App\Domains\Production\Models\ProductionNcr;
use App\Domains\Production\Requests\NcrDispositionRequest;
use App\Domains\Production\Requests\StoreNcrRequest;
use App\Domains\Production\Resources\Api\NcrResource;
use App\Domains\Production\Services\NcrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * NcrApiController
 *
 * REST API controller for Non-Conformance Reports (NCR) and Quality Scrap Disposals.
 */
class NcrApiController extends ApiBaseController
{
    public function __construct(
        private readonly NcrService $ncrService,
    ) {
    }

    /**
     * GET /api/v1/production/quality/ncrs
     * List NCRs with pagination and filters.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('view', ProductionNcr::class);

        $tenantId = $this->getTenantId();

        $query = ProductionNcr::where('tenant_id', $tenantId)
            ->with(['order:id,order_number']);

        if ($request->filled('search')) {
            $search = '%' . trim($request->query('search')) . '%';
            $query->where(function ($q) use ($search) {
                $q->where('ncr_number', 'like', $search)
                  ->orWhere('description', 'like', $search);
            });
        }

        if ($request->filled('category')) {
            $query->where('category', $request->query('category'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('production_order_id')) {
            $query->where('production_order_id', (int) $request->query('production_order_id'));
        }

        $perPage = $this->getPerPage($request);
        $paginator = $query->orderBy('id', 'desc')->paginate($perPage);

        return $this->paginatedResponse($paginator, NcrResource::class, 'NCR records retrieved successfully.');
    }

    /**
     * GET /api/v1/production/quality/ncrs/{id}
     * Show a single NCR.
     */
    public function show(int $id): JsonResponse
    {
        Gate::authorize('view', ProductionNcr::class);

        $tenantId = $this->getTenantId();

        $ncr = ProductionNcr::where('tenant_id', $tenantId)
            ->with(['order:id,order_number'])
            ->findOrFail($id);

        return $this->successResponse(
            new NcrResource($ncr),
            'NCR details retrieved successfully.'
        );
    }

    /**
     * POST /api/v1/production/quality/ncrs
     * Create a new NCR.
     */
    public function store(StoreNcrRequest $request): JsonResponse
    {
        Gate::authorize('manage', ProductionNcr::class);

        $tenantId = $this->getTenantId();

        try {
            $ncr = $this->ncrService->createNcr($tenantId, $request->validated());

            return $this->createdResponse(
                new NcrResource($ncr->load('order:id,order_number')),
                "Non-conformance report {$ncr->ncr_number} logged successfully."
            );
        } catch (\Throwable $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * POST /api/v1/production/quality/ncrs/{id}/disposition
     * Register disposition for an NCR.
     */
    public function disposition(NcrDispositionRequest $request, int $id): JsonResponse
    {
        Gate::authorize('manage', ProductionNcr::class);

        $tenantId = $this->getTenantId();
        $ncr = ProductionNcr::where('tenant_id', $tenantId)->findOrFail($id);

        try {
            // QU-05 / QU-06: same decision as the NCR page (rework / scrap / use as is with a valid waiver)
            app(\App\Domains\Production\Services\NcrDecisionService::class)->decide($ncr, $request->validated(), (int) auth()->id());

            return $this->successResponse(
                new NcrResource($ncr->fresh(['order:id,order_number'])),
                'NCR units decided successfully.'
            );
        } catch (\Throwable $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * POST /api/v1/production/quality/ncrs/{id}/close
     * Close an NCR.
     */
    public function close(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve', ProductionNcr::class);

        $tenantId = $this->getTenantId();
        $ncr = ProductionNcr::where('tenant_id', $tenantId)->findOrFail($id);

        \App\Domains\Production\Support\ESignature::verify($request->input('esignature')); // QU-02
        $signature = 'login-password';

        try {
            $this->ncrService->closeNcr($id, auth()->id(), $signature, $tenantId);

            return $this->successResponse(
                new NcrResource($ncr->fresh(['order:id,order_number'])),
                'NCR closed and verified successfully.'
            );
        } catch (\Throwable $e) {
            return $this->handleDomainException($e);
        }
    }

    // QU-05 Q-3: no scrap approval step any more — scrap decided on an NCR is final (the approve endpoint is removed)
}

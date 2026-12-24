<?php

namespace App\Domains\Production\Controllers\Api;

use App\Domains\Production\Models\ProductionQualityInspection;
use App\Domains\Production\Repositories\ProductionQualityRepositoryInterface;
use App\Domains\Production\Requests\Api\QualityInspectionResultsApiRequest;
use App\Domains\Production\Requests\Api\StoreQualityInspectionApiRequest;
use App\Domains\Production\Resources\Api\QualityInspectionResource;
use App\Domains\Production\Services\QualityInspectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * QualityInspectionApiController
 *
 * REST API controller for Quality Control inspections and results recording.
 */
class QualityInspectionApiController extends ApiBaseController
{
    public function __construct(
        private readonly ProductionQualityRepositoryInterface $qualityRepository,
        private readonly QualityInspectionService $inspectionService,
    ) {
    }

    /**
     * GET /api/v1/production/quality/inspections
     * List quality inspections (paginated).
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('view', ProductionQualityInspection::class);

        $filters = $request->only(['search', 'status', 'result']);
        $perPage = $this->getPerPage($request);
        $paginator = $this->qualityRepository->paginateInspections($filters, $perPage);

        return $this->paginatedResponse($paginator, QualityInspectionResource::class, 'Quality inspections retrieved successfully.');
    }

    /**
     * GET /api/v1/production/quality/inspections/{id}
     * Show quality inspection details.
     */
    public function show(int $id): JsonResponse
    {
        $this->authorize('view', ProductionQualityInspection::class);

        $tenantId = $this->getTenantId();
        $inspection = ProductionQualityInspection::where('tenant_id', $tenantId)
            ->with(['order:id,order_number', 'operation:id,operation_name'])
            ->findOrFail($id);

        return $this->successResponse(
            new QualityInspectionResource($inspection),
            'Quality inspection details retrieved successfully.'
        );
    }

    /**
     * POST /api/v1/production/quality/inspections
     * Create a new inspection checklist.
     */
    public function store(StoreQualityInspectionApiRequest $request): JsonResponse
    {
        $this->authorize('manage', ProductionQualityInspection::class);

        $tenantId = $this->getTenantId();

        try {
            $inspection = $this->inspectionService->createInspection($tenantId, $request->validated());

            return $this->createdResponse(
                new QualityInspectionResource($inspection),
                'Quality inspection created successfully.'
            );
        } catch (\Throwable $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * POST /api/v1/production/quality/inspections/{inspection}/submit
     * Submit criteria inspection results.
     */
    public function submitResults(QualityInspectionResultsApiRequest $request, int $inspection): JsonResponse
    {
        return $this->saveResults($request, $inspection);
    }

    /**
     * POST /api/v1/production/quality/inspections/{id}/results
     * Record criteria inspection results.
     */
    public function saveResults(QualityInspectionResultsApiRequest $request, int $id): JsonResponse
    {
        $this->authorize('manage', ProductionQualityInspection::class);

        $tenantId = $this->getTenantId();
        ProductionQualityInspection::where('tenant_id', $tenantId)->findOrFail($id);

        try {
            $this->inspectionService->recordResults($id, $request->validated('results'), $tenantId);

            return $this->successResponse(null, 'Inspection results recorded successfully.');
        } catch (\Throwable $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * POST /api/v1/production/quality/inspections/{id}/approve
     * Approve quality inspection.
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $this->authorize('approve', ProductionQualityInspection::class);

        $tenantId = $this->getTenantId();
        ProductionQualityInspection::where('tenant_id', $tenantId)->findOrFail($id);

        \App\Domains\Production\Support\ESignature::verify($request->input('esignature')); // QU-02
        $signature = 'login-password';

        try {
            $this->inspectionService->approveInspection($id, auth()->id(), $signature, $tenantId);

            return $this->successResponse(null, 'Inspection approved and audited successfully.');
        } catch (\Throwable $e) {
            return $this->handleDomainException($e);
        }
    }
}

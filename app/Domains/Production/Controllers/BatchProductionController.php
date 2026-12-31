<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\ProductionBatch;
use App\Domains\Production\Requests\CreateBatchRequest;
use App\Domains\Production\Requests\MergeBatchesRequest;
use App\Domains\Production\Requests\SplitBatchRequest;
use App\Domains\Production\Services\BatchProductionService;
use App\Http\Controllers\Controller;

class BatchProductionController extends Controller
{
    public function __construct(
        private readonly BatchProductionService $batchService
    ) {
    }

    public function create(CreateBatchRequest $request)
    {
        return redirect()->back()->with('error', 'Manual WIP batch creation is disabled. Batches are auto-created when an operation starts; use Split or Merge to reorganize.');
    }

    public function split(SplitBatchRequest $request)
    {
        $this->authorize('manage', ProductionBatch::class);

        $tenantId = require_tenant_id();

        try {
            $this->batchService->splitBatch(
                $tenantId,
                (int) $request->input('parent_batch_id'),
                (array) $request->input('splits', []),
                $request->filled('operation_id') ? (int) $request->input('operation_id') : null
            );

            return redirect()->back()->with('success', 'Batch split successfully.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function merge(MergeBatchesRequest $request)
    {
        $this->authorize('manage', ProductionBatch::class);

        $tenantId = require_tenant_id();

        try {
            $this->batchService->mergeBatches(
                $tenantId,
                (array) $request->input('parent_batch_ids', []),
                (float) $request->input('target_planned_quantity', 0),
                $request->input('remarks'),
                $request->filled('operation_id') ? (int) $request->input('operation_id') : null
            );

            return redirect()->back()->with('success', 'Batches merged successfully.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }
}

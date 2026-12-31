<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\ProductionSerialNumber;
use App\Domains\Production\Requests\GenerateSerialNumberRequest;
use App\Domains\Production\Requests\ManualAssignSerialNumberRequest;
use App\Domains\Production\Services\SerialNumberService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class SerialNumberController extends Controller
{
    public function __construct(
        private readonly SerialNumberService $serialService
    ) {}

    public function generate(GenerateSerialNumberRequest $request)
    {
        return redirect()->back()->with('error', 'Manual serial generation is disabled. WIP serial numbers are auto-created when an operation starts.');
    }

    public function manualAssign(ManualAssignSerialNumberRequest $request)
    {
        return redirect()->back()->with('error', 'Manual serial registration is disabled. WIP serial numbers are auto-created when an operation starts.');
    }

    public function defineFlexibleSizes(Request $request)
    {
        $this->authorize('manage', ProductionSerialNumber::class);
        $request->validate([
            'production_order_id' => 'required|integer',
            'operation_id'        => 'required|integer',
            'batch_id'            => 'nullable|integer',
            'sizes'               => 'required|array|min:1',
            'sizes.*'             => 'required|numeric|min:0.0001',
        ]);

        try {
            $tenantId = require_tenant_id();
            $created = $this->serialService->defineFlexibleSerialSizes(
                $tenantId,
                (int) $request->input('production_order_id'),
                (int) $request->input('operation_id'),
                (array) $request->input('sizes', []),
                $request->filled('batch_id') ? (int) $request->input('batch_id') : null,
                auth()->id()
            );

            return redirect()->back()->with('success', 'Created ' . count($created) . ' WIP serial number(s) with flexible sizes.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function swapBatches(Request $request)
    {
        $this->authorize('manage', ProductionSerialNumber::class);
        $request->validate([
            'production_order_id' => 'required|integer',
            'operation_id'        => 'required|integer',
            'batch_a_id'          => 'required|integer|different:batch_b_id',
            'batch_b_id'          => 'required|integer',
            'serial_ids_a'        => 'required|array|min:1',
            'serial_ids_a.*'      => 'integer',
            'serial_ids_b'        => 'required|array|min:1',
            'serial_ids_b.*'      => 'integer',
            'remarks'             => 'nullable|string|max:500',
        ]);

        try {
            $tenantId = require_tenant_id();
            $this->serialService->swapSerialsBetweenBatches(
                $tenantId,
                (int) $request->input('production_order_id'),
                (int) $request->input('operation_id'),
                (int) $request->input('batch_a_id'),
                (int) $request->input('batch_b_id'),
                (array) $request->input('serial_ids_a', []),
                (array) $request->input('serial_ids_b', []),
                auth()->id(),
                $request->input('remarks')
            );

            return redirect()->back()->with('success', 'Serial numbers swapped between batches and recorded in history.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }
}

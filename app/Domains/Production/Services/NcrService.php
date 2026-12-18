<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionNcr;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionQualityInspection;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class NcrService
{
    public function __construct(
        private readonly ProductionEventService $eventService
    ) {}

    /**
     * Create a manual Non-Conformance Report (NCR).
     *
     * QU-03 (user 2026-12-01): a manual NCR is raised only against a COMPLETED order. It may point at one of that
     * order's performed QC records (final QC or an operation record); the operation is then read from that record.
     */
    public function createNcr(int $tenantId, array $data): ProductionNcr
    {
        $order = !empty($data['production_order_id'])
            ? ProductionOrder::where('tenant_id', $tenantId)->find($data['production_order_id'])
            : null;
        if (!$order) {
            throw new \InvalidArgumentException('Pick the completed production order this NCR is raised against.');
        }
        if (!in_array($order->status, [ProductionOrder::STATUS_COMPLETED, ProductionOrder::STATUS_CLOSED], true)) {
            throw new \InvalidArgumentException("A manual NCR can be raised only against a completed order — {$order->order_number} is " . str_replace('_', ' ', (string) $order->status) . '.');
        }

        $inspection = null;
        if (!empty($data['quality_inspection_id'])) {
            $inspection = ProductionQualityInspection::where('tenant_id', $tenantId)
                ->where('production_order_id', $order->id)
                ->where('status', 'approved')
                ->find($data['quality_inspection_id']);
            if (!$inspection) {
                throw new \InvalidArgumentException("The QC record picked is not a performed QC record of {$order->order_number}.");
            }
        }

        $quantity = isset($data['quantity']) && $data['quantity'] !== '' && $data['quantity'] !== null ? round((float) $data['quantity'], 4) : null;

        $ncr = DB::transaction(function () use ($tenantId, $data, $order, $inspection, $quantity) {
            $ncr = ProductionNcr::create([
                'tenant_id'                     => $tenantId,
                'ncr_number'                    => 'NCR-'.strtoupper(uniqid()),
                'category'                      => $data['category'],
                'source'                        => ProductionNcr::SOURCE_MANUAL,
                'quantity'                      => $quantity > 0 ? $quantity : null,
                'status'                        => 'open',
                'production_order_id'           => $order->id,
                'quality_inspection_id'         => $inspection?->id,
                'production_order_operation_id' => $inspection?->production_order_operation_id,
                'description'                   => $data['description'],
            ]);

            // Manual NCRs require a CAPA (auto-raised in Open stage)
            app(CapaService::class)->raiseCapa($tenantId, $ncr->id, auth()->id());

            return $ncr;
        });

        $this->eventService->writeEvent($tenantId, [
            'production_order_id'            => $ncr->production_order_id,
            'production_order_operation_id'  => $ncr->production_order_operation_id,
            'machine_id'                     => $ncr->machine_id,
            'operator_id'                    => $ncr->operator_id,
            'event_type'                     => 'NCR Logged',
            'title'                          => 'Quality Defect Logged (NCR)',
            'description'                    => "Non-conformance report {$ncr->ncr_number} has been logged.",
            'severity'                       => 'warning',
            'event_source'                   => 'NcrService',
        ]);

        app(ProductionNotificationService::class)->notifyNcrCreated($ncr);

        return $ncr;
    }

    /**
     * Create automatic NCR from failed inspection.
     */
    public function createAutoNcr(int $inspectionId): ProductionNcr
    {
        $inspection = ProductionQualityInspection::findOrFail($inspectionId);

        $ncr = ProductionNcr::create([
            'tenant_id' => $inspection->tenant_id,
            'ncr_number' => 'NCR-AUTO-'.strtoupper(uniqid()),
            'category' => 'process',
            // QU-03: a failed inspection's NCR says where it came from and how many units failed
            'source' => $inspection->stage === 'final' ? ProductionNcr::SOURCE_FINAL_QC : ProductionNcr::SOURCE_OPERATION_QC,
            'quantity' => (float) $inspection->failed_qty > 0 ? $inspection->failed_qty : null,
            'status' => 'open',
            'quality_inspection_id' => $inspection->id,
            'production_order_id' => $inspection->production_order_id,
            'production_order_operation_id' => $inspection->production_order_operation_id,
            'machine_id' => $inspection->machine_id,
            'operator_id' => $inspection->operator_id,
            'batch_id' => $inspection->batch_id,
            'serial_number_id' => $inspection->serial_number_id,
            'description' => "Automatic NCR generated due to failed inspection #{$inspection->id}.",
        ]);

        // Publish timeline event
        $this->eventService->writeEvent($ncr->tenant_id, [
            'production_order_id' => $ncr->production_order_id,
            'machine_id' => $ncr->machine_id,
            'event_type' => 'NCR Logged',
            'title' => 'Quality Defect Logged (NCR)',
            'description' => "Non-conformance report {$ncr->ncr_number} has been logged.",
            'severity' => 'warning',
            'event_source' => 'NcrService',
        ]);

        app(ProductionNotificationService::class)->notifyNcrCreated($ncr);

        return $ncr;
    }

    /**
     * QU-05 Q-2: units rejected on a subcontract receipt get an NCR, decided on the NCR page like QC rejects.
     */
    public function createReceiptNcr(\App\Domains\Production\Models\ProductionOrderOperation $op, float $qty, ?int $batchId, int $userId, string $receiptNumber): ProductionNcr
    {
        $fmt = rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
        $ncr = ProductionNcr::create([
            'tenant_id' => $op->tenant_id,
            'ncr_number' => 'NCR-SR-' . strtoupper(uniqid()),
            'category' => 'subcontract',
            'source' => ProductionNcr::SOURCE_SUBCONTRACT_RECEIPT,
            'quantity' => $qty,
            'status' => 'open',
            'disposition_type' => 'pending',
            'production_order_id' => $op->production_order_id,
            'production_order_operation_id' => $op->id,
            'batch_id' => $batchId,
            'operator_id' => $userId,
            'description' => "Subcontract receipt {$receiptNumber}: {$fmt} unit(s) rejected on operation {$op->operation_number}.",
        ]);

        app(ProductionNotificationService::class)->notifyNcrCreated($ncr);

        return $ncr;
    }

    /**
     * Close NCR. QU-05: an NCR raised by QC / a receipt closes only once every unit is decided and no rework is still
     * open (a failed rework sends its units back to the NCR). A manual NCR (record only) closes at any time.
     */
    public function closeNcr(int $ncrId, int $userId, string $signature, ?int $tenantId = null): void
    {
        $ncr = ProductionNcr::query()
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->findOrFail($ncrId);

        if ($ncr->status === 'closed') {
            return;
        }

        if ($ncr->source === ProductionNcr::SOURCE_MANUAL) {
            $capa = $ncr->capa;
            if ($capa && !$capa->isClosed()) {
                throw new \InvalidArgumentException("Manual NCR {$ncr->ncr_number} requires its CAPA ({$capa->capa_number}) to be filled and signed before closing.");
            }
        } else {
            $decisions = app(NcrDecisionService::class);
            $undecided = $decisions->undecidedQuantity($ncr);
            if ($undecided > 0.0001) {
                throw new \InvalidArgumentException('NCR ' . $ncr->ncr_number . ': ' . rtrim(rtrim(number_format($undecided, 4, '.', ''), '0'), '.') . ' unit(s) are still to be decided — decide them before closing.');
            }
            if ($decisions->hasOpenRework($ncr)) {
                throw new \InvalidArgumentException("NCR {$ncr->ncr_number} has a rework order still open — close it after the rework is completed or failed.");
            }
        }

        $ncr->update([
            'status' => 'closed',
            'closed_by' => $userId,
            'closed_at' => Carbon::now(),
            'esignature_closed' => $ncr->source === ProductionNcr::SOURCE_MANUAL
                ? null
                : hash('sha256', $userId.$ncrId.'closed'.now()->timestamp),
        ]);

        $this->eventService->writeEvent($ncr->tenant_id, [
            'production_order_id' => $ncr->production_order_id,
            'machine_id' => $ncr->machine_id,
            'event_type' => 'NCR Closed',
            'title' => 'Non-Conformance Resolved',
            'description' => "NCR {$ncr->ncr_number} closed and verified.",
            'style_class' => 'success',
            'severity' => 'success',
            'event_source' => 'NcrService',
        ]);
    }
}

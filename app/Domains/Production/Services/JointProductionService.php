<?php

namespace App\Domains\Production\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductWarehouseStock;
use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Inventory\Models\Tank;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\ProductionBatch;
use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionJointRun;
use App\Domains\Production\Models\ProductionJointShiftLog;
use App\Domains\Production\Models\ProductionJointShiftOutput;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderIssue;
use App\Domains\Production\Models\ProductionOrderReceipt;
use App\Domains\Production\Models\ProductionOrderReservation;
use App\Domains\Production\Models\ProductionRequisitionSlipItem;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\Sales\Services\MaterialRequestService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Joint-product production run (VCI PDF 6.1, 6.2, 6.5, S14, PRD-02, PRD-03): ONE input (crude coal tar) split into several outputs by yield %.
 *
 * The run IS a production order (production_type = joint) so the material request, the issue, the receipt, the lot trace, the batch and the
 * DCS reconciliation all use the app's own records; only the screens and this service are joint specific (a routed order's engine does not fit
 * a single continuous process). Flow, per shift:
 *   1. chargeShift():      material request to the store (one slip per shift) -> issue of the tar FROM A TANK (and the chemicals) to the run.
 *   2. postShiftOutput():  the operator posts what the shift made (5 products + water + loss). outputs + water + loss must match the charge;
 *                          an output above the charge + 0.5% is blocked (S14). Each product goes into its tank with its production batch.
 *   3. closeRun():         the pitch batches are merged into the composite (PT301-COMP), the yield variance against the BOM standard is worked
 *                          out and the abnormal loss is put up for approval. Accounting (cost split, abnormal loss journal) is a later step.
 */
class JointProductionService
{
    /** S14: outputs may not exceed the input by more than this percentage. */
    public const OUTPUT_LIMIT_PERCENT = 0.5;

    /** Output product SKU => the tank it is received into (PDF 3.3). */
    public const OUTPUT_TANKS = [
        'FG-LO' => 'T-201',
        'FG-NO' => 'T-202',
        'FG-WO' => 'T-203',
        'FG-AO' => 'T-204',
        'FG-CTP' => 'PT-301',
    ];

    public function __construct(
        private readonly ProductionOrderService $orders,
        private readonly ProductionMaterialService $materials,
        private readonly BatchProductionService $batches,
        private readonly ProductionEventService $events,
        private readonly JointCostingService $costing,
    ) {
    }

    // ───────────────────────────── create ─────────────────────────────

    /**
     * Create the run: a DRAFT order of type joint from a joint BOM. The planned materials are the BOM inputs scaled to the quantity
     * (crude tar 600 and process chemicals 6 for 600 MT); the standard yields are frozen on the run.
     *
     * @param array{bom_id:int, quantity:float, order_number?:string, start_date?:string, end_date?:string} $data
     */
    public function createRun(int $tenantId, ?int $userId, array $data): ProductionOrder
    {
        return DB::transaction(function () use ($tenantId, $userId, $data) {
            $bom = ProductionBom::withoutGlobalScopes()->with(['items', 'outputs'])->where('tenant_id', $tenantId)->findOrFail((int) $data['bom_id']);
            if ($bom->bom_structure !== 'joint') {
                throw new InvalidArgumentException('Only a joint BOM can start a joint production run.');
            }
            if (!in_array($bom->status, ['approved', 'active'], true)) {
                throw new InvalidArgumentException('The BOM must be approved.');
            }
            $quantity = round((float) $data['quantity'], 4);
            if ($quantity <= 0) {
                throw new InvalidArgumentException('The quantity must be greater than zero.');
            }
            $baseQty = (float) $bom->base_quantity > 0 ? (float) $bom->base_quantity : 100.0;
            $scale = $quantity / $baseQty;

            $yieldTotal = (float) $bom->outputs->sum('yield_percentage');
            if (abs($yieldTotal - 100.0) > 0.0001) {
                throw new InvalidArgumentException("The BOM outputs add up to {$yieldTotal}%, they must total 100%.");
            }

            $branchId = branch_id() ?? app(\App\Core\Branch\BranchContext::class)->id();
            $companyId = company_id() ?? app(\App\Core\Company\CompanyContext::class)->id();
            $number = $data['order_number'] ?? $this->nextRunNumber($tenantId);

            $order = ProductionOrder::create([
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'order_number' => $number,
                'product_id' => $bom->product_id,
                'bom_id' => $bom->id,
                'quantity_ordered' => $quantity,
                'start_date' => $data['start_date'] ?? now()->toDateString(),
                'end_date' => $data['end_date'] ?? now()->addDays(5)->toDateString(),
                'status' => ProductionOrder::STATUS_DRAFT,
                'production_type' => ProductionOrder::TYPE_JOINT,
                'description' => 'Joint-product run: ' . $bom->bom_name,
                'created_by' => $userId,
            ]);

            foreach ($bom->items as $item) {
                ProductionOrderReservation::create([
                    'tenant_id' => $tenantId,
                    'production_order_id' => $order->id,
                    'bom_item_id' => $item->id,
                    'product_id' => $item->material_id,
                    'warehouse_id' => $this->warehouseFor($tenantId, (int) $item->material_id),
                    'quantity_planned' => round((float) $item->quantity * $scale, 4),
                    'quantity_reserved' => 0,
                    'quantity_issued' => 0,
                    'uom_id' => $item->uom_id,
                ]);
            }

            $standard = $bom->outputs->sortBy('sequence')->map(fn ($o) => [
                'product_id' => (int) $o->product_id,
                'yield_percentage' => (float) $o->yield_percentage,
                'standard_qty' => round($quantity * (float) $o->yield_percentage / 100, 4),
            ])->values()->all();

            ProductionJointRun::create([
                'tenant_id' => $tenantId,
                'production_order_id' => $order->id,
                'bom_id' => $bom->id,
                'run_reference' => $number,
                'input_product_id' => $bom->product_id,
                'planned_input' => $quantity,
                'standard_yields' => $standard,
                'status' => ProductionJointRun::STATUS_PLANNED,
            ]);

            $this->events->writeEvent($tenantId, [
                'production_order_id' => $order->id,
                'event_type' => 'Joint Run Created',
                'title' => 'Joint Production Run Created',
                'description' => "Joint run {$number}: {$quantity} MT of the joint BOM {$bom->bom_number}.",
                'severity' => 'info',
                'event_source' => 'JointProductionService',
                'triggered_by' => $userId,
            ]);

            return $order;
        });
    }

    // ───────────────────────────── shift charge ─────────────────────────────

    /**
     * Charge one shift: ONE material request to the store for the shift (tar and the chemicals in proportion), then the issue of the tar from
     * the given tank (its lot) and of the chemicals. The tank must hold the quantity.
     */
    public function chargeShift(ProductionOrder $order, string $shiftDate, string $shiftCode, int $tankId, float $quantity, ?int $userId = null): ProductionJointShiftLog
    {
        $run = $this->runOf($order);
        $tenantId = (int) $order->tenant_id;
        $quantity = round($quantity, 4);
        if ($quantity <= 0) {
            throw new InvalidArgumentException('The charge must be greater than zero.');
        }
        if ($run->status === ProductionJointRun::STATUS_COMPLETED) {
            throw new InvalidArgumentException('The run is completed.');
        }
        // one shift may draw from several tanks: only the same tank twice in the same shift is refused (a double click)
        if (ProductionJointShiftLog::where('tenant_id', $tenantId)->where('production_order_id', $order->id)
            ->whereDate('shift_date', $shiftDate)->where('shift_code', $shiftCode)->where('tank_id', $tankId)->exists()) {
            throw new InvalidArgumentException("Shift {$shiftCode} of {$shiftDate} is already charged from this tank. Pick another tank, or another shift.");
        }

        $tank = Tank::withoutGlobalScopes()->where('tenant_id', $tenantId)->findOrFail($tankId);
        if ((int) $tank->product_id !== (int) $run->input_product_id) {
            throw new InvalidArgumentException("Tank {$tank->code} does not hold the run's input product.");
        }
        $onHand = (float) $tank->stockQty();
        if ($quantity > $onHand + 0.00005) {
            throw new InvalidArgumentException("Tank {$tank->code} holds only " . $this->num($onHand) . ' MT.');
        }

        return DB::transaction(function () use ($order, $run, $shiftDate, $shiftCode, $tank, $quantity, $userId, $tenantId) {
            $lines = $this->orders->materialRequestLines($order);
            $tarLine = $lines->firstWhere('product_id', (int) $run->input_product_id);
            if (!$tarLine || $quantity > $tarLine['remaining'] + 0.0001) {
                throw new InvalidArgumentException('Only ' . $this->num($tarLine['remaining'] ?? 0) . ' MT of the planned input is left to charge.');
            }

            // the other planned inputs (chemicals) go in proportion to the tar of this shift
            $ratio = $quantity / max(0.0001, (float) $tarLine['planned']);
            $request = [['product_id' => (int) $run->input_product_id, 'quantity' => $quantity]];
            foreach ($lines as $line) {
                if ($line['product_id'] !== (int) $run->input_product_id && $line['planned'] > 0) {
                    $request[] = ['product_id' => $line['product_id'], 'quantity' => min($line['remaining'], round($line['planned'] * $ratio, 4))];
                }
            }
            $slip = $this->orders->sendMaterialRequest($order, $request, $userId, "Shift {$shiftCode} {$shiftDate}");

            $issueId = null;
            $lot = null;
            foreach ($request as $row) {
                $res = ProductionOrderReservation::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->where('product_id', $row['product_id'])->firstOrFail();
                $isTar = (int) $row['product_id'] === (int) $run->input_product_id;
                $issue = $this->materials->issueMaterial($res->id, (float) $row['quantity'], "Shift {$shiftCode} {$shiftDate}" . ($isTar ? " from {$tank->code}" : ''), $userId, null, $isTar ? $tank->id : null);
                if ($isTar) {
                    $issueId = $issue->id;
                    $lot = $issue->lot_reference;
                }
                $slipItem = ProductionRequisitionSlipItem::where('production_requisition_slip_id', $slip->id)->where('product_id', $row['product_id'])->first();
                $slipItem?->increment('quantity_issued', (float) $row['quantity']);
            }
            app(MaterialRequestService::class)->updateSlipStatus($slip->fresh());

            if ($order->fresh()->status !== ProductionOrder::STATUS_IN_PROGRESS) {
                $order->refresh();
                $order->status = ProductionOrder::STATUS_IN_PROGRESS;
                $order->actual_start_date = $order->actual_start_date ?? now()->toDateString();
                $order->released_by = $order->released_by ?? $userId;
                $order->released_at = $order->released_at ?? now();
                $order->save();
            }
            if ($run->status === ProductionJointRun::STATUS_PLANNED) {
                $run->update(['status' => ProductionJointRun::STATUS_RUNNING, 'started_at' => now()]);
            }

            $shiftId = ProductionShift::where('tenant_id', $tenantId)->where('code', $shiftCode)->value('id');

            return ProductionJointShiftLog::create([
                'tenant_id' => $tenantId,
                'production_order_id' => $order->id,
                'shift_date' => $shiftDate,
                'shift_id' => $shiftId,
                'shift_code' => $shiftCode,
                'tank_id' => $tank->id,
                'lot_reference' => $lot,
                'issue_id' => $issueId,
                'charge_qty' => $quantity,
                'logged_by' => $userId,
            ]);
        });
    }

    // ───────────────────────────── shift output ─────────────────────────────

    /**
     * Post what a shift made. $outputs = [product_id => quantity] for the valued products; water and loss are the non-valued normal losses.
     * Outputs + water + loss must match the shift charge (0.5% tolerance); the total of everything posted may never exceed the total charged
     * by more than 0.5% (S14). Each product is received into its tank with its production batch (pitch: PT301-L01, then PT301-L02).
     *
     * @param array<int,float|string> $outputs
     */
    public function postShiftOutput(ProductionJointShiftLog $log, array $outputs, float $water, float $loss, ?int $userId = null, ?string $remarks = null): ProductionJointShiftLog
    {
        $order = ProductionOrder::findOrFail($log->production_order_id);
        $run = $this->runOf($order);
        $tenantId = (int) $log->tenant_id;
        if ($log->output_posted_at) {
            throw new InvalidArgumentException('The output of this shift is already posted.');
        }

        $outputs = collect($outputs)->map(fn ($q) => round((float) $q, 4))->filter(fn ($q) => $q > 0);
        $water = round(max(0.0, $water), 4);
        $loss = round(max(0.0, $loss), 4);
        $standard = collect($run->standard_yields ?? [])->keyBy('product_id');
        foreach ($outputs->keys() as $productId) {
            $std = $standard->get((int) $productId);
            if (!$std || $this->isNormalLossProduct($tenantId, (int) $productId)) {
                throw new InvalidArgumentException("Product #{$productId} is not a valued output of this run's BOM.");
            }
        }

        $made = round($outputs->sum() + $water + $loss, 4);
        $charge = (float) $log->charge_qty;
        $limit = self::OUTPUT_LIMIT_PERCENT / 100;
        if ($made > $charge * (1 + $limit) + 0.00005) {
            throw new InvalidArgumentException('Blocked (S14): this shift made ' . $this->num($made) . ' MT from a charge of ' . $this->num($charge) . ' MT. Output cannot exceed the input by more than ' . self::OUTPUT_LIMIT_PERCENT . '%.');
        }
        if ($made < $charge * (1 - $limit) - 0.00005) {
            throw new InvalidArgumentException('The shift charged ' . $this->num($charge) . ' MT but only ' . $this->num($made) . ' MT is accounted for. Enter the difference as loss.');
        }
        $totalOut = (float) ProductionJointShiftOutput::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->sum('quantity')
            + (float) ProductionJointShiftLog::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->sum(DB::raw('water_qty + loss_qty'))
            + $made;
        $totalCharged = (float) ProductionJointShiftLog::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->sum('charge_qty');
        if ($totalOut > $totalCharged * (1 + $limit) + 0.00005) {
            throw new InvalidArgumentException('Blocked (S14): total output ' . $this->num($totalOut) . ' MT would exceed the total input ' . $this->num($totalCharged) . ' MT by more than ' . self::OUTPUT_LIMIT_PERCENT . '%.');
        }

        return DB::transaction(function () use ($log, $order, $outputs, $water, $loss, $userId, $remarks, $tenantId) {
            foreach ($outputs as $productId => $qty) {
                $product = Product::withoutGlobalScopes()->findOrFail((int) $productId);
                $tank = $this->tankFor($tenantId, $product);
                $batch = $this->batchFor($order, $product, $log->shift_date->toDateString());

                $tx = StockService::recordInflow(
                    $tenantId, (int) $productId, (int) $tank->warehouse_id, (float) $qty, 0.0, 'Production Receipt', $order->id,
                    $batch->batch_number, [], null, null, $tank->id
                );

                // lab QC: the batch waits in quarantine until its Certificate of Analysis is released
                \App\Domains\Inventory\Services\BatchReleaseService::quarantine($tenantId, $tx->batch_id ? (int) $tx->batch_id : null);

                $receipt = ProductionOrderReceipt::create([
                    'tenant_id' => $tenantId,
                    'company_id' => $order->company_id,
                    'branch_id' => $order->branch_id,
                    'production_order_id' => $order->id,
                    'product_id' => (int) $productId,
                    'warehouse_id' => $tank->warehouse_id,
                    'inventory_batch_id' => $tx->batch_id,
                    'quantity_received' => (float) $qty,
                    'quality_status' => 'passed',
                    'received_by' => $userId,
                    'received_at' => now(),
                    'remarks' => "Shift {$log->shift_code} {$log->shift_date->toDateString()} into {$tank->code}, batch {$batch->batch_number}",
                ]);

                $batch->update([
                    'actual_quantity' => round((float) $batch->actual_quantity + (float) $qty, 4),
                    'planned_quantity' => round((float) $batch->planned_quantity + (float) $qty, 4),
                    'status' => ProductionBatch::STATUS_IN_PROGRESS,
                ]);

                ProductionJointShiftOutput::create([
                    'tenant_id' => $tenantId,
                    'shift_log_id' => $log->id,
                    'production_order_id' => $order->id,
                    'product_id' => (int) $productId,
                    'quantity' => (float) $qty,
                    'tank_id' => $tank->id,
                    'production_batch_id' => $batch->id,
                    'receipt_id' => $receipt->id,
                ]);
            }

            $log->update([
                'water_qty' => $water, 'loss_qty' => $loss, 'output_posted_at' => now(), 'remarks' => $remarks ?? $log->remarks,
            ]);
            $order->update(['quantity_produced' => (float) ProductionJointShiftOutput::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->sum('quantity')]);

            $this->events->writeEvent($tenantId, [
                'production_order_id' => $order->id,
                'event_type' => 'Joint Shift Output Posted',
                'title' => "Shift {$log->shift_code} output posted",
                'description' => 'Outputs ' . $this->num((float) $outputs->sum()) . ' MT, water ' . $this->num($water) . ', loss ' . $this->num($loss) . " for shift {$log->shift_code} of {$log->shift_date->toDateString()}.",
                'severity' => 'info',
                'event_source' => 'JointProductionService',
                'triggered_by' => $userId,
            ]);

            return $log->fresh('outputs');
        });
    }

    // ───────────────────────────── close, variance, approval ─────────────────────────────

    /**
     * Close the run: every charged shift must be posted. Merges the pitch batches into the composite (the name PT301-COMP), completes the
     * remaining batches and the order, works out the yield variance against the BOM standard and, when the process loss is above the standard
     * (abnormal loss), puts it up for approval. Nothing is posted to Accounting here.
     */
    public function closeRun(ProductionOrder $order, ?int $userId = null, ?float $hours = null): ProductionJointRun
    {
        $run = $this->runOf($order);
        $tenantId = (int) $order->tenant_id;
        if ($run->status === ProductionJointRun::STATUS_COMPLETED) {
            throw new InvalidArgumentException('The run is already completed.');
        }
        $logs = ProductionJointShiftLog::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->get();
        if ($logs->isEmpty()) {
            throw new InvalidArgumentException('No shift has been charged yet.');
        }
        if ($logs->whereNull('output_posted_at')->isNotEmpty()) {
            throw new InvalidArgumentException('Post the output of every charged shift before closing the run.');
        }
        $this->costing->assertPricesReady($order);

        return DB::transaction(function () use ($order, $run, $tenantId, $userId, $hours) {
            $this->mergePitchBatches($order, $tenantId);
            ProductionBatch::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->where('status', ProductionBatch::STATUS_IN_PROGRESS)
                ->update(['status' => ProductionBatch::STATUS_COMPLETED, 'manufactured_at' => now()]);

            $variance = $this->computeVariance($order, $run);
            $abnormal = (float) $variance['abnormal_loss_qty'];

            $order->refresh();
            $order->status = ProductionOrder::STATUS_COMPLETED;
            $order->actual_end_date = now()->toDateString();
            $order->completed_at = now();
            $order->completed_by = $userId;
            $order->save();

            $run->update([
                'status' => ProductionJointRun::STATUS_COMPLETED,
                'completed_at' => now(),
                'variance' => $variance,
                'abnormal_loss_qty' => $abnormal,
                'variance_status' => $abnormal > 0.00005 ? ProductionJointRun::VARIANCE_PENDING : ProductionJointRun::VARIANCE_NONE,
                'variance_requested_by' => $abnormal > 0.00005 ? $userId : null,
            ]);

            $this->events->writeEvent($tenantId, [
                'production_order_id' => $order->id,
                'event_type' => 'Joint Run Completed',
                'title' => 'Joint Production Run Completed',
                'description' => "Run {$run->run_reference} completed. Abnormal loss " . $this->num($abnormal) . ' MT' . ($abnormal > 0.00005 ? ', waiting for approval.' : '.'),
                'severity' => $abnormal > 0.00005 ? 'warning' : 'success',
                'event_source' => 'JointProductionService',
                'triggered_by' => $userId,
            ]);

            // J4 and J5 now; J6 (finished goods and abnormal loss) now when there is no loss to approve, else when it is decided
            $run = $this->costing->postWip($order, $run->fresh(), $hours, $userId);
            if ($this->costing->readyForOutput($run)) {
                $run = $this->costing->postOutput($order, $run, $userId);
            }

            return $run->fresh();
        });
    }

    /** Approve or reject the abnormal loss of a completed run, then book the output (J6): approved = the loss goes to the profit and loss account, rejected = it stays in the product cost. */
    public function decideVariance(ProductionOrder $order, bool $approve, ?string $reason, ?int $userId = null): ProductionJointRun
    {
        $run = $this->runOf($order);
        if ($run->variance_status !== ProductionJointRun::VARIANCE_PENDING) {
            throw new InvalidArgumentException('There is no yield variance waiting for approval.');
        }
        if (!$approve && trim((string) $reason) === '') {
            throw new InvalidArgumentException('A reason is needed to reject.');
        }
        $run = DB::transaction(function () use ($order, $run, $approve, $reason, $userId) {
            $run->update([
                'variance_status' => $approve ? ProductionJointRun::VARIANCE_APPROVED : ProductionJointRun::VARIANCE_REJECTED,
                'variance_decided_by' => $userId,
                'variance_decided_at' => now(),
                'variance_reason' => $reason,
            ]);

            // the decision releases the output journal (J6); if it cannot be posted the decision is not saved either
            return $this->costing->postOutput($order, $run->fresh(), $userId);
        });

        $this->events->writeEvent((int) $order->tenant_id, [
            'production_order_id' => $order->id,
            'event_type' => 'Yield Variance ' . ($approve ? 'Approved' : 'Rejected'),
            'title' => 'Abnormal loss ' . ($approve ? 'approved' : 'rejected'),
            'description' => 'Abnormal loss ' . $this->num((float) $run->abnormal_loss_qty) . ' MT ' . ($approve ? 'approved' : 'rejected') . ($reason ? ": {$reason}" : '.'),
            'severity' => $approve ? 'info' : 'warning',
            'event_source' => 'JointProductionService',
            'triggered_by' => $userId,
        ]);

        return $run->fresh();
    }

    // ───────────────────────────── reads ─────────────────────────────

    /**
     * Everything the run screen shows: totals, per-product actual against standard, lot shares and the batch genealogy.
     *
     * @return array<string,mixed>
     */
    public function summary(ProductionOrder $order): array
    {
        $run = $this->runOf($order);
        $tenantId = (int) $order->tenant_id;
        $logs = ProductionJointShiftLog::with(['tank', 'outputs.product', 'outputs.tank', 'outputs.batch'])->where('tenant_id', $tenantId)
            ->where('production_order_id', $order->id)->get()
            ->sortBy(fn ($l) => $l->shift_date->toDateString() . array_search($l->shift_code, ['C', 'A', 'B'], true))->values();

        $charged = (float) $logs->sum('charge_qty');
        $water = (float) $logs->sum('water_qty');
        $loss = (float) $logs->sum('loss_qty');
        $actual = $logs->flatMap->outputs->groupBy('product_id')->map(fn (Collection $rows) => round((float) $rows->sum('quantity'), 4));

        $products = Product::withoutGlobalScopes()->whereIn('id', collect($run->standard_yields ?? [])->pluck('product_id'))->get()->keyBy('id');
        $rows = collect($run->standard_yields ?? [])->map(function ($s) use ($products, $actual, $charged) {
            $std = (float) $s['standard_qty'];
            $act = (float) ($actual[$s['product_id']] ?? 0);

            return [
                'product' => $products->get($s['product_id']),
                'yield_percentage' => (float) $s['yield_percentage'],
                'standard' => $std,
                'actual' => $act,
                'variance' => round($act - $std, 4),
                'actual_percent' => $charged > 0 ? round($act / $charged * 100, 4) : null,
            ];
        });

        $lots = $logs->groupBy('lot_reference')->map(fn (Collection $g, $lot) => [
            'lot' => $lot ?: '-', 'tank' => $g->first()->tank?->code, 'qty' => round((float) $g->sum('charge_qty'), 4),
            'percent' => $charged > 0 ? round((float) $g->sum('charge_qty') / $charged * 100, 4) : 0.0,
        ])->values();

        $batches = ProductionBatch::with(['product', 'parentGenealogies.parentBatch', 'childGenealogies.childBatch'])->where('tenant_id', $tenantId)
            ->where('production_order_id', $order->id)->orderBy('id')->get();

        $compositeOut = $logs->flatMap->outputs->filter(fn ($o) => $o->product?->sku === 'FG-CTP')->sum('quantity');
        $recall = $lots->map(fn ($l) => $l + ['pitch_qty' => round($compositeOut * $l['percent'] / 100, 4)]);

        return compact('run', 'logs', 'charged', 'water', 'loss', 'rows', 'lots', 'batches', 'recall');
    }

    /** The tanks that can feed the run: tanks holding the input product. */
    public function feedTanks(int $tenantId, int $productId): Collection
    {
        return Tank::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('product_id', $productId)->orderBy('code')->get()
            ->map(function (Tank $t) {
                $t->on_hand = (float) $t->stockQty();

                return $t;
            })->filter(fn ($t) => $t->on_hand > 0)->values();
    }

    // ───────────────────────────── helpers ─────────────────────────────

    public function runOf(ProductionOrder $order): ProductionJointRun
    {
        return ProductionJointRun::where('tenant_id', $order->tenant_id)->where('production_order_id', $order->id)->firstOr(function () {
            throw new InvalidArgumentException('This order is not a joint production run.');
        });
    }

    private function nextRunNumber(int $tenantId): string
    {
        $prefix = 'CT-' . now()->format('ym') . '-';
        $last = ProductionOrder::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('order_number', 'like', $prefix . '%')->orderByDesc('id')->value('order_number');
        $n = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad((string) $n, 2, '0', STR_PAD_LEFT);
    }

    private function warehouseFor(int $tenantId, int $productId): ?int
    {
        $stock = ProductWarehouseStock::where('tenant_id', $tenantId)->where('product_id', $productId)->where('available_qty', '>', 0)->orderByDesc('available_qty')->first();

        return $stock?->warehouse_id
            ?? \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->where('is_default', true)->value('id');
    }

    private function isNormalLossProduct(int $tenantId, int $productId): bool
    {
        return in_array(Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('id', $productId)->value('type'), ['normal_loss'], true);
    }

    private function tankFor(int $tenantId, Product $product): Tank
    {
        $code = self::OUTPUT_TANKS[$product->sku] ?? null;
        $tank = $code ? Tank::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('code', $code)->first() : null;
        if (!$tank) {
            throw new InvalidArgumentException("No receiving tank is set for {$product->name} ({$product->sku}).");
        }

        return $tank;
    }

    /**
     * The production batch a product's output goes into. Pitch has two batches (PDF 6.5): PT301-L01 for days 1-3 of the run, PT301-L02 for
     * days 4-5; every other product has one batch for the run, named "{SKU}-{run}". The batch number doubles as the inventory batch number.
     */
    private function batchFor(ProductionOrder $order, Product $product, string $shiftDate): ProductionBatch
    {
        $tenantId = (int) $order->tenant_id;
        $name = $product->sku . '-' . $order->order_number;
        if ($product->sku === 'FG-CTP') {
            $firstDay = ProductionJointShiftLog::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->min('shift_date');
            $dayNo = (int) \Carbon\Carbon::parse($firstDay ?? $shiftDate)->diffInDays(\Carbon\Carbon::parse($shiftDate)) + 1;
            $name = $dayNo <= 3 ? 'PT301-L01' : 'PT301-L02';
            // Batch numbers are unique. The PDF names belong to the first run; a later run carries its own number in the name.
            $taken = ProductionBatch::where('tenant_id', $tenantId)->where('batch_number', $name)->where('production_order_id', '!=', $order->id)->exists();
            if ($taken) {
                $name = 'PT301-' . $order->order_number . ($dayNo <= 3 ? '-L01' : '-L02');
            }
        }

        $batch = ProductionBatch::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->where('product_id', $product->id)->where('batch_number', $name)->first();
        if ($batch) {
            return $batch;
        }
        $batch = $this->batches->createBatch($tenantId, $order->id, $product->id, 0.0, ProductionBatch::STATUS_IN_PROGRESS, null, "Joint run {$order->order_number}");
        $batch->update(['batch_number' => $name]);

        return $batch->fresh();
    }

    private function mergePitchBatches(ProductionOrder $order, int $tenantId): void
    {
        $pitchId = Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('sku', 'FG-CTP')->value('id');
        $parents = ProductionBatch::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->where('product_id', $pitchId)
            ->where(fn ($q) => $q->where('batch_number', 'like', 'PT301-%L0_'))->get();
        if ($parents->count() < 2) {
            return;
        }
        $parents->each(fn ($b) => $b->update(['status' => ProductionBatch::STATUS_COMPLETED]));
        $composite = $this->batches->mergeBatches($tenantId, $parents->pluck('id')->all(), (float) $parents->sum('planned_quantity'), 'Pitch composite: ' . $parents->pluck('batch_number')->implode(' + '));
        $composite->update([
            'batch_number' => ProductionBatch::where('tenant_id', $tenantId)->where('batch_number', 'PT301-COMP')->exists() ? 'PT301-' . $order->order_number . '-COMP' : 'PT301-COMP',
            'actual_quantity' => (float) $parents->sum('actual_quantity'),
            'status' => ProductionBatch::STATUS_COMPLETED,
            'manufactured_at' => now(),
        ]);
    }

    /**
     * Yield variance against the BOM standard (PDF 6.1/S14): actual - standard for each product, water and loss. The abnormal loss is the
     * process loss above its standard; it is valued at the average cost per MT of the tar the run was issued.
     *
     * @return array<string,mixed>
     */
    private function computeVariance(ProductionOrder $order, ProductionJointRun $run): array
    {
        $tenantId = (int) $order->tenant_id;
        $logs = ProductionJointShiftLog::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->get();
        $charged = (float) $logs->sum('charge_qty');
        $actual = ProductionJointShiftOutput::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->get()->groupBy('product_id')->map(fn ($r) => (float) $r->sum('quantity'));
        $products = Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->get()->keyBy('id');

        $lines = [];
        $standardWater = $standardLoss = 0.0;
        foreach ($run->standard_yields ?? [] as $s) {
            $p = $products->get($s['product_id']);
            // the standard is applied to what was really charged, not to the planned input
            $std = round($charged * (float) $s['yield_percentage'] / 100, 4);
            if ($p && $p->type === 'normal_loss') {
                $act = $p->sku === 'BP-H2O' ? (float) $logs->sum('water_qty') : (float) $logs->sum('loss_qty');
                $p->sku === 'BP-H2O' ? $standardWater = $std : $standardLoss = $std;
            } else {
                $act = (float) ($actual[$s['product_id']] ?? 0);
            }
            $lines[] = [
                'product_id' => (int) $s['product_id'], 'sku' => $p?->sku, 'name' => $p?->name, 'yield_percentage' => (float) $s['yield_percentage'],
                'standard' => $std, 'actual' => round($act, 4), 'variance' => round($act - $std, 4), 'normal_loss' => (bool) ($p && $p->type === 'normal_loss'),
            ];
        }

        $tarTx = StockTransaction::where('tenant_id', $tenantId)->where('reference_type', 'Production Material Issue')->where('reference_id', $order->id)
            ->where('product_id', $run->input_product_id)->get();
        $tarQty = (float) $tarTx->sum('quantity');
        $unit = $tarQty > 0 ? round((float) $tarTx->sum('total_value') / $tarQty, 4) : (float) (Product::withoutGlobalScopes()->find($run->input_product_id)?->cost_price ?? 0);

        $abnormal = max(0.0, round((float) $logs->sum('loss_qty') - $standardLoss, 4));

        return [
            'charged' => round($charged, 4), 'lines' => $lines, 'unit_value' => $unit,
            'abnormal_loss_qty' => $abnormal, 'abnormal_loss_value' => round($abnormal * $unit, 2),
        ];
    }

    private function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') ?: '0';
    }
}

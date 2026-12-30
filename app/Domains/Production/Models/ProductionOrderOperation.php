<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionOrderOperation extends BaseModel
{
    protected $table = 'production_order_operations';

    public const STATUS_WAITING   = 'waiting';
    public const STATUS_READY     = 'ready';
    public const STATUS_RUNNING   = 'running';
    public const STATUS_PAUSED    = 'paused';
    public const STATUS_QC_PENDING = 'qc_pending';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_SKIPPED   = 'skipped';
    public const STATUS_CANCELLED = 'cancelled';
    // Outsourced operation states (docs/subcontracting_module_audit_2026-11-26.md N-12): set by the dispatch slip /
    // the subcontract receipt only, never by the readiness refresh (C-01)
    public const STATUS_VENDOR_DISPATCHED     = 'vendor_dispatched';
    public const STATUS_SUBCONTRACT_QC_PENDING = 'subcontract_qc_pending';

    public const STATUSES = [
        self::STATUS_WAITING,
        self::STATUS_READY,
        self::STATUS_RUNNING,
        self::STATUS_PAUSED,
        self::STATUS_QC_PENDING,
        self::STATUS_COMPLETED,
        self::STATUS_SKIPPED,
        self::STATUS_CANCELLED,
        self::STATUS_VENDOR_DISPATCHED,
        self::STATUS_SUBCONTRACT_QC_PENDING,
    ];

    protected $fillable = [
        'tenant_id',
        'production_order_id',
        'rework_order_id',
        'routing_operation_id',
        'selected_routing_material_ids', // PO-IMPL-01
        'previous_operation_id',
        'source_product_id',
        'source_bom_id',
        'source_routing_id',
        'bom_level',
        'plan_key',
        'execution_order',
        'target_produced_qty',
        'reduced_qty',
        'replenish_qty',
        'is_intermediate',
        'quantity_claimed',
        'quantity_consumed',
        'sequence',
        'operation_number',
        'name',
        'work_center_id',
        'section_id',
        'machine_id',
        'section_manual_production_id',
        'labor_rate_per_minute',
        'machine_rate_per_minute',
        'overhead_rate_per_hour',
        'status',
        'setup_time_planned',
        'processing_time_planned',
        'total_time_planned',
        'setup_time_actual',
        'processing_time_actual',
        'actual_start_time',
        'actual_end_time',
        'quantity_produced',
        'quantity_rejected',
        'quantity_scrapped',
        'machine_used_id',
        'operator_id',
        'executed_by',
        'is_external',
        'vendor_id',
        'vendor_dispatch_hours',      // SF-1: our floor → vendor (hours)
        'vendor_processing_hours',    // SF-1: the vendor's work (hours)
        'vendor_receipt_hours',       // SF-1: vendor → our floor (hours)
        'uses_previous_op_output', // TF-01: BOM "Previous OP materials" — works on the previous operation's output
        'wip_source_operation_ids', // Explicit upstream order operation IDs whose WIP feeds this op
        'vendor_supplies_materials', // SF-2: BOM "Vendor-supplied materials" — the vendor uses its own materials
        'purchase_order_id',
        'purchase_order_item_id',
        'quality_required',
        'parallel_group',
        'is_parallel',
        'parallel_type',
        'queue_threshold_enabled',
        'transfer_batch_percent',
        'transfer_lag_minutes',
        'quantity_transferred_out',
        'quantity_transferred_in',
    ];

    protected $casts = [
        'sequence'                => 'integer',
        'bom_level'               => 'integer',
        'execution_order'         => 'integer',
        'section_id'              => 'integer',
        'section_manual_production_id' => 'integer',
        'rework_order_id'         => 'integer',
        'labor_rate_per_minute'   => 'float',
        'machine_rate_per_minute' => 'float',
        'overhead_rate_per_hour'  => 'float',
        'selected_routing_material_ids' => 'array',
        'target_produced_qty'     => 'float',
        'reduced_qty'             => 'float',
        'replenish_qty'           => 'float',
        'is_intermediate'         => 'boolean',
        'quantity_claimed'        => 'float',
        'quantity_consumed'       => 'float',
        'setup_time_planned'      => 'float',
        'processing_time_planned' => 'float',
        'total_time_planned'      => 'float',
        'setup_time_actual'       => 'float',
        'processing_time_actual'  => 'float',
        'is_external'             => 'boolean',
        'quality_required'        => 'boolean',
        'uses_previous_op_output' => 'boolean',
        'wip_source_operation_ids' => 'array',
        'vendor_supplies_materials' => 'boolean',
        'vendor_dispatch_hours'     => 'float',
        'vendor_processing_hours'   => 'float',
        'vendor_receipt_hours'      => 'float',
        'quantity_produced'       => 'float',
        'quantity_rejected'       => 'float',
        'quantity_scrapped'       => 'float',
        'actual_start_time'       => 'datetime',
        'actual_end_time'         => 'datetime',
        'queue_threshold_enabled' => 'boolean',
        'transfer_batch_percent'  => 'float',
        'transfer_lag_minutes'    => 'integer',
        'quantity_transferred_out'=> 'float',
        'quantity_transferred_in' => 'float',
    ];

    /** Effective target qty after NCR reductions and replenishment reopenings. */
    public function effectiveTargetQuantity(): float
    {
        $base = (float) ($this->target_produced_qty > 0 ? $this->target_produced_qty : ($this->order?->quantity_ordered ?? 0.0));
        return max(0.0, round($base - (float) ($this->reduced_qty ?? 0.0) + (float) ($this->replenish_qty ?? 0.0), 4));
    }

    /** Threshold qty computed dynamically from queue threshold percentage (0 when disabled/unset). */
    public function effectiveThresholdQty(?float $targetOverride = null): float
    {
        $pct = (float) ($this->transfer_batch_percent ?? ($this->routingOperation?->transfer_batch_percent ?? 0.0));
        $enabled = (bool) ($this->queue_threshold_enabled ?? $this->overlap_enabled ?? false) || $pct > 0.0;
        if (!$enabled || $pct <= 0.0) {
            return 0.0;
        }
        $target = $targetOverride ?? $this->effectiveTargetQuantity();
        return $target > 0.0 ? round($target * (min(100.0, $pct) / 100.0), 4) : 0.0;
    }

    /** Explicit upstream order operation IDs whose WIP this operation consumes (null = legacy fallback to previous_operation_id). */
    public function resolvedWipSourceOpIds(): array
    {
        if (is_array($this->wip_source_operation_ids)) {
            return array_values(array_unique(array_filter(array_map('intval', $this->wip_source_operation_ids))));
        }
        if ($this->previous_operation_id && ($this->uses_previous_op_output === null || $this->uses_previous_op_output)) {
            return [(int) $this->previous_operation_id];
        }
        return [];
    }

    public function sourceProduct(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Inventory\Models\Product::class, 'source_product_id');
    }

    public function sourceBom(): BelongsTo
    {
        return $this->belongsTo(ProductionBom::class, 'source_bom_id');
    }

    public function sourceRouting(): BelongsTo
    {
        return $this->belongsTo(Routing::class, 'source_routing_id');
    }

    public function predecessorDependencies(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'production_order_operation_dependencies',
            'operation_id',
            'predecessor_operation_id'
        )->withPivot('dependency_type')->withTimestamps();
    }

    /** @var array<int, int>|null memo for subAssemblyPredecessorIds() */
    protected ?array $subAssemblyPredecessorIdsMemo = null;

    /**
     * UR-07 — ids of the operations that make a sub-assembly this operation needs (dependency type cross_assembly / sub_assembly).
     * Such a link is ALWAYS strict finish-to-start: no overlap / transfer-batch early start, in the scheduler, the planner moves and
     * the checks. (Links of other types — FS inside a routing — keep the routing's own overlap setting.)
     *
     * @return array<int, int>
     */
    public function subAssemblyPredecessorIds(): array
    {
        if ($this->subAssemblyPredecessorIdsMemo === null) {
            $deps = $this->relationLoaded('predecessorDependencies')
                ? $this->predecessorDependencies
                : $this->predecessorDependencies()->get();

            $this->subAssemblyPredecessorIdsMemo = $deps
                ->filter(fn ($p) => in_array($p->pivot->dependency_type ?? null, ['cross_assembly', 'sub_assembly'], true))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        return $this->subAssemblyPredecessorIdsMemo;
    }

    /**
     * "OP-010 — op1 · test-semi-01 (L3)": operation number and name, plus the product it makes and its BOM level when it belongs to a
     * sub-assembly. Operation names and numbers repeat on every BOM level, so lists and selects need this to tell them apart.
     */
    public function contextLabel(): string
    {
        $label = trim(($this->operation_number ? $this->operation_number . ' — ' : '') . html_entity_decode((string) $this->name, ENT_QUOTES, 'UTF-8'));

        if ((int) ($this->bom_level ?? 1) > 1) {
            $label .= ' · ' . ($this->sourceProduct?->name ?? 'sub-assembly') . ' (L' . (int) $this->bom_level . ')';

            // UR-10: the same sub-assembly can be made once for each operation that needs it — say which one this set is for
            $for = $this->ownerLabel();
            if ($for !== null) {
                $label .= ' → ' . $for;
            }
        }

        return $label;
    }

    /** @var array<int, \Illuminate\Support\Collection> plan key => operation, per order (loaded once per request) */
    protected static array $planKeyMaps = [];

    /**
     * UR-10: the operation this sub-assembly operation was made for ("OP-020"), taken from its plan key; null for the order's own operations
     * and for operations of orders created before the per-operation plan.
     */
    public function ownerLabel(): ?string
    {
        $key = (string) ($this->plan_key ?? '');
        $slash = strrpos($key, '/');
        if ($key === '' || $slash === false) {
            return null;
        }

        $setKey = substr($key, 0, $slash);
        $arrow = strrpos($setKey, '>');
        if ($arrow === false) {
            return null;
        }
        $ownerKey = substr($setKey, 0, $arrow);

        $map = static::$planKeyMaps[$this->production_order_id] ??= static::where('production_order_id', $this->production_order_id)
            ->whereNotNull('plan_key')
            ->get(['id', 'plan_key', 'operation_number', 'sequence', 'name'])
            ->keyBy('plan_key');
        $owner = $map->get($ownerKey);

        return $owner ? ($owner->operation_number ?: ('OP-' . str_pad((string) $owner->sequence, 3, '0', STR_PAD_LEFT))) : null;
    }

    public function successorDependencies(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'production_order_operation_dependencies',
            'predecessor_operation_id',
            'operation_id'
        )->withPivot('dependency_type')->withTimestamps();
    }

    public function isEntryOperation(): bool
    {
        if ($this->previous_operation_id) {
            return false;
        }

        if ($this->routingOperation?->previous_operation_id) {
            return false;
        }

        $hasInterPred = \App\Domains\Production\Models\ProductionOrderOperationDependency::where('tenant_id', $this->tenant_id)
            ->where('production_order_id', $this->production_order_id)
            ->where('operation_id', $this->id)
            ->exists();

        if ($hasInterPred) {
            return false;
        }

        // Check if there is an earlier operation in the same product chain
        $hasEarlierOp = static::where('production_order_id', $this->production_order_id)
            ->where('id', '!=', $this->id)
            ->where(function ($q) {
                if ($this->source_product_id) {
                    $q->where('source_product_id', $this->source_product_id);
                } else {
                    $q->whereNull('source_product_id');
                }
            })
            ->where('sequence', '<', $this->sequence)
            ->exists();

        if ($hasEarlierOp) {
            return false;
        }

        return true;
    }

    public function getOverlapEnabledAttribute(): bool
    {
        return (bool) ($this->attributes['queue_threshold_enabled'] ?? $this->attributes['overlap_enabled'] ?? false);
    }

    public function setOverlapEnabledAttribute($value): void
    {
        $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN);
        $this->attributes['queue_threshold_enabled'] = $bool;
        if (array_key_exists('overlap_enabled', $this->attributes)) {
            $this->attributes['overlap_enabled'] = $bool;
        }
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function reworkOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionReworkOrder::class, 'rework_order_id');
    }

    public function isRework(): bool
    {
        return $this->rework_order_id !== null;
    }

    public function productionOrder(): BelongsTo
    {
        return $this->order();
    }

    public function routingOperation(): BelongsTo
    {
        return $this->belongsTo(RoutingOperation::class, 'routing_operation_id');
    }

    /** QR-17: snapshot of the Quality Plans this order operation must run (routing copy + looped-semi plans). */
    public function qualityPlanLinks(): HasMany
    {
        return $this->hasMany(ProductionOrderOperationQualityPlan::class, 'production_order_operation_id')->orderBy('sort_order')->orderBy('id');
    }

    public function previousOperation(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_operation_id');
    }

    public function workCenter(): BelongsTo
    {
        return $this->belongsTo(WorkCenter::class, 'work_center_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(WorkCenterSection::class, 'section_id');
    }

    /** Manual batch this operation runs on (an operation has a machine OR a manual batch). */
    public function manualProduction(): BelongsTo
    {
        return $this->belongsTo(SectionManualProduction::class, 'section_manual_production_id');
    }

    public function reworks(): HasMany
    {
        return $this->hasMany(ProductionOrderRework::class, 'production_order_operation_id');
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'machine_id');
    }

    public function machineUsed(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'machine_used_id');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function executedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Inventory\Models\Vendor::class, 'vendor_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Purchase\Models\PurchaseOrder::class, 'purchase_order_id');
    }

    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Purchase\Models\PurchaseOrderItem::class, 'purchase_order_item_id');
    }


    public function progressLogs(): HasMany
    {
        return $this->hasMany(ProductionOrderProgressLog::class, 'operation_id');
    }

    public function timeLogs(): HasMany
    {
        return $this->hasMany(ProductionOperationTimeLog::class, 'production_order_operation_id')
            ->orderBy('occurred_at')
            ->orderBy('id');
    }

    public function scheduleOperation(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ProductionScheduleOperation::class, 'production_order_operation_id');
    }

    public function operatorAssignments(): HasMany
    {
        return $this->hasMany(ProductionOperatorAssignment::class, 'production_order_operation_id');
    }

    public function deliveryChallans(): HasMany
    {
        return $this->hasMany(DeliveryChallan::class, 'production_order_operation_id');
    }

    public function latestDeliveryChallan(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(DeliveryChallan::class, 'production_order_operation_id')->latestOfMany();
    }

    public function isRunning(): bool
    {
        return $this->status === self::STATUS_RUNNING;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isOutsourced(): bool
    {
        return (bool) ($this->is_external || !empty($this->vendor_id) || $this->routingOperation?->isOutsourced() || $this->purchase_order_id !== null);
    }

    public function isWipJobWork(): bool
    {
        // SF-2 / TF-01: the dispatch slip sends the previous operation's output when the BOM ticks "Previous OP materials"
        return $this->isOutsourced() && (bool) $this->uses_previous_op_output;
    }

    /** SF-2: the BOM material rows of this operation — on an outsourced operation, our materials sent to the vendor */
    public function bomMaterialRows(): \Illuminate\Support\Collection
    {
        return $this->getExpectedComponents();
    }

    /**
     * SF-2 / SF-4: a dispatch slip is needed only when something of ours goes to the vendor — the previous operation's
     * output (BOM "Previous OP materials") or BOM material rows. A vendor-supplied-only operation is received directly.
     */
    public function needsDispatchSlip(): bool
    {
        return $this->isOutsourced() && ($this->isWipJobWork() || $this->bomMaterialRows()->isNotEmpty());
    }

    /** SF-1: total vendor time in hours (dispatch + processing + receipt) */
    public function vendorTotalHours(): float
    {
        return (float) ($this->vendor_dispatch_hours ?? 0) + (float) ($this->vendor_processing_hours ?? 0) + (float) ($this->vendor_receipt_hours ?? 0);
    }

    /** An outsourced operation in a vendor-side state that only the dispatch slip / subcontract receipt may change (C-01). */
    public function isAtVendorState(): bool
    {
        return in_array($this->status, [self::STATUS_VENDOR_DISPATCHED, self::STATUS_SUBCONTRACT_QC_PENDING], true);
    }

    public function getTargetProducedQtyAttribute(): float
    {
        if (array_key_exists('target_produced_qty', $this->attributes) && (float) $this->attributes['target_produced_qty'] > 0) {
            return (float) $this->attributes['target_produced_qty'];
        }

        $order = $this->order;
        if (!$order) {
            return 1.0;
        }

        if (!empty($this->source_product_id) && (int) $this->source_product_id !== (int) $order->product_id) {
            $bomItem = \App\Domains\Production\Models\ProductionBomItem::where('tenant_id', $this->tenant_id)
                ->where('bom_id', $order->bom_id)
                ->where('material_id', $this->source_product_id)
                ->first();
            if ($bomItem && (float) $bomItem->quantity > 0) {
                $baseQty = $order->bom?->base_quantity > 0 ? (float) $order->bom->base_quantity : 1.0;
                return (float) $order->quantity_ordered * ((float) $bomItem->quantity / $baseQty);
            }
        }

        return (float) ($order->quantity_ordered ?? 1.0);
    }

    /**
     * Compute current material balance for an issued raw material or component on this operation/order.
     * Enforces strict material-balance protection:
     *   Remaining = max(0, Issued - Consumed - AlreadyDisposed)
     */
    public function getMaterialBalance(int $productId): array
    {
        if ($this->isRework() && !$this->routing_operation_id && $this->reworkOrder?->operation) {
            return $this->reworkOrder->operation->getMaterialBalance($productId);
        }

        $order = $this->order;
        $res = $order ? $order->reservations()->where('product_id', $productId)->first() : null;
        $issuedQty = (float) ($res?->quantity_issued ?? 0.0);
        $plannedQty = (float) ($res?->quantity_planned ?? 0.0);

        // 1. Sum actual logged consumptions across the order first (covers qc_pending / multi-log ops accurately),
        //    falling back to BOM norm / issued ratio only for legacy orders without consumption rows.
        $consumedQty = 0.0;
        if (\Illuminate\Support\Facades\Schema::hasTable('production_operation_material_consumptions')) {
            $consumedQty = (float) ProductionOperationMaterialConsumption::where('tenant_id', $this->tenant_id)
                ->where('production_order_id', $this->production_order_id)
                ->where('product_id', $productId)
                ->sum('quantity');
        }
        if ($consumedQty <= 0.0) {
            if ((float) ($this->quantity_consumed ?? 0) > 0) {
                $consumedQty = (float) $this->quantity_consumed;
            } elseif ($order && $order->bom_id) {
                $bomItem = ProductionBomItem::where('tenant_id', $this->tenant_id)
                    ->where('bom_id', $order->bom_id)
                    ->where('material_id', $productId)
                    ->first();
                if ($bomItem && (float) $bomItem->quantity > 0) {
                    $baseQty = max(1.0, (float) ($order->bom?->base_quantity ?? 1.0));
                    $ratio = (float) $bomItem->quantity / $baseQty;
                    $consumedQty = (float) $this->quantity_produced * $ratio;
                }
            }
            if ($consumedQty == 0 && (float) $this->quantity_produced > 0 && (float) ($order->quantity_ordered ?? 0) > 0 && (int) $this->source_product_id !== $productId && (int) ($order->product_id ?? 0) !== $productId) {
                $consumedRatio = min(1.0, (float) $this->quantity_produced / (float) $order->quantity_ordered);
                $consumedQty = $issuedQty * $consumedRatio;
            }
        }
        $consumedQty = min($issuedQty, max(0.0, $consumedQty));

        // 2. Already disposed Scrap taken FROM THE UNUSED POOL (from_consumed drops do not reduce remaining_qty)
        $scrappedQty = (float) ProductionOrderScrap::where('tenant_id', $this->tenant_id)
            ->where('production_order_id', $this->production_order_id)
            ->where('product_id', $productId)
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('production_order_scraps', 'source_mode'), fn ($q) => $q->where('source_mode', 'from_pool'))
            ->sum('quantity');

        // 3. Already saved Remnants taken FROM THE UNUSED POOL (from_consumed offcuts do not reduce remaining_qty)
        $remnantedQty = (float) \App\Domains\Inventory\Models\InventoryRemnant::where('tenant_id', $this->tenant_id)
            ->where('source_production_order_id', $this->production_order_id)
            ->where('product_id', $productId)
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('inventory_remnants', 'source_mode'), fn ($q) => $q->where('source_mode', 'from_pool'))
            ->sum('initial_quantity');

        // 4. Extra raw material consumed beyond BOM standard on this production order
        $extraUsedQty = \Illuminate\Support\Facades\Schema::hasTable('production_order_material_extras')
            ? (float) ProductionOrderMaterialExtra::where('tenant_id', $this->tenant_id)
                ->where('production_order_id', $this->production_order_id)
                ->where('product_id', $productId)
                ->sum('quantity')
            : 0.0;

        $alreadyDisposedQty = $scrappedQty + $remnantedQty + $extraUsedQty;
        $remainingQty = max(0.0, round($issuedQty - $consumedQty - $alreadyDisposedQty, 4));

        return [
            'has_reservation' => ($res !== null),
            'issued_qty' => $issuedQty,
            'planned_qty' => $plannedQty,
            'consumed_qty' => round($consumedQty, 4),
            'already_disposed_qty' => round($alreadyDisposedQty, 4),
            'scrapped_qty' => round($scrappedQty, 4),
            'remnanted_qty' => round($remnantedQty, 4),
            'extra_used_qty' => round($extraUsedQty, 4),
            'remaining_qty' => $remainingQty,
            'reservation' => $res,
        ];
    }

    public function getScrappableMaterialsAttribute(): \Illuminate\Support\Collection
    {
        if ($this->isRework() && !$this->routing_operation_id && $this->reworkOrder?->operation) {
            return $this->reworkOrder->operation->scrappable_materials;
        }

        $materials = collect();
        $measService = app(\App\Domains\Inventory\Services\MaterialMeasurementService::class);
        $order = $this->order;

        $formatMaterial = function ($product, string $typeLabel) use ($measService) {
            if (!$product) {
                return null;
            }
            $product->loadMissing('uom');
            $uomCode = $product->uom?->code ?? $product->uom?->name ?? 'Pcs';
            $inferredType = $measService->inferMeasurementType($product);

            $balance = $this->getMaterialBalance($product->id);
            $issuedQty = $balance['issued_qty'];
            $consumedQty = $balance['consumed_qty'];
            $remainingQty = $balance['remaining_qty'];
            $warehouseId = $balance['reservation']?->warehouse_id;

            $stdLen = (float) ($product->length ?? 0);
            $isLinearMeter = ($inferredType === 'linear' && in_array(strtolower($uomCode), ['mtr', 'm', 'meter', 'meters']));
            $isLinearPiece = ($inferredType === 'linear' && $stdLen > 0);

            if ($issuedQty > 0) {
                if ($isLinearMeter) {
                    $issMm = round($issuedQty * 1000);
                    $conMm = round($consumedQty * 1000);
                    $remMm = round($remainingQty * 1000);
                    if ($consumedQty > 0) {
                        $balanceText = "Issued: {$issMm} mm • Consumed: {$conMm} mm • Remaining: {$remMm} mm";
                    } else {
                        $balanceText = "Issued: {$issMm} mm • Remaining: {$remMm} mm";
                    }
                    $issuedDisplay = "Issued: " . number_format($issuedQty, 2) . " {$uomCode} ({$issMm} mm)";
                } elseif ($isLinearPiece) {
                    $issMm = round($issuedQty * $stdLen);
                    $conMm = round($consumedQty * $stdLen);
                    $remMm = round($remainingQty * $stdLen);
                    if ($consumedQty > 0) {
                        $balanceText = "Issued: {$issMm} mm • Consumed: {$conMm} mm • Remaining: {$remMm} mm";
                    } else {
                        $balanceText = "Issued: {$issMm} mm • Remaining: {$remMm} mm";
                    }
                    $issuedDisplay = "Issued: " . number_format($issuedQty, 2) . " {$uomCode} ({$issMm} mm)";
                } else {
                    if ($consumedQty > 0) {
                        $balanceText = "Issued: " . number_format($issuedQty, 2) . " {$uomCode} • Consumed: " . number_format($consumedQty, 2) . " {$uomCode} • Remaining: " . number_format($remainingQty, 2) . " {$uomCode}";
                    } else {
                        $balanceText = "Issued: " . number_format($issuedQty, 2) . " {$uomCode} • Remaining: " . number_format($remainingQty, 2) . " {$uomCode}";
                    }
                    $issuedDisplay = "Issued: " . number_format($issuedQty, 2) . " {$uomCode}";
                }
            } elseif ($balance['planned_qty'] > 0) {
                $balanceText = "Planned: " . number_format($balance['planned_qty'], 2) . " {$uomCode}";
                $issuedDisplay = $balanceText;
            } else {
                $balanceText = "UOM: {$uomCode}";
                $issuedDisplay = $balanceText;
            }

            return [
                'id' => $product->id,
                'name' => $product->name . ($product->sku ? " ({$product->sku})" : ''),
                'type_label' => $typeLabel,
                'uom_code' => $uomCode,
                'measurement_type' => $inferredType,
                'issued_qty' => $issuedQty,
                'consumed_qty' => $consumedQty,
                'remaining_qty' => $remainingQty,
                'balance_text' => $balanceText,
                'issued_display' => $issuedDisplay,
                'standard_length' => $stdLen,
                'standard_width' => (float) ($product->width ?? 0),
                'standard_thickness' => (float) ($product->thickness ?? $product->height ?? 0),
                'warehouse_id' => $warehouseId,
            ];
        };

        // 1. Explicit RoutingOperationMaterial entries for this operation (PO-IMPL-01: this BOM + chosen materials only)
        if ($this->routing_operation_id) {
            $opMaterials = $this->getExpectedComponents();
            foreach ($opMaterials as $opMat) {
                if ($opMat->material) {
                    $formatted = $formatMaterial($opMat->material, 'Operation Input Raw Material');
                    if ($formatted) {
                        $materials->push($formatted);
                    }
                }
            }
        }

        // 2. Items from the source BOM or order BOM (legacy rows without operation allocations only)
        $bomId = $this->source_bom_id ?: $this->order?->bom_id;
        if ($bomId && !$this->routing_operation_id) {
            $bomItems = ProductionBomItem::where('bom_id', $bomId)->with(['material.uom'])->get();
            foreach ($bomItems as $item) {
                if ($item->material) {
                    $formatted = $formatMaterial($item->material, 'BOM Component / Input');
                    if ($formatted) {
                        $materials->push($formatted);
                    }
                }
            }
        }

        // 3. Operation target product (SFG component)
        if ($this->sourceProduct) {
            $formatted = $formatMaterial($this->sourceProduct, 'Operation Output Component');
            if ($formatted) {
                $materials->push($formatted);
            }
        }

        // 4. Master Production Order Product (FG)
        if ($this->order && $this->order->product) {
            $formatted = $formatMaterial($this->order->product, 'Finished Product Assembly');
            if ($formatted) {
                $materials->push($formatted);
            }
        }

        return $materials->unique('id')->values();
    }

    /**
     * PO-IMPL-01 (PO-12): the routing-operation materials this order operation consumes —
     * allocations of source_bom_id (reusable routings carry several BOMs) limited to the chosen ids;
     * legacy rows without a stored choice fall back to the primary allocations.
     */
    public function getExpectedComponents(): \Illuminate\Support\Collection
    {
        if (!$this->routing_operation_id) {
            return collect();
        }

        $bomId = $this->source_bom_id ?: $this->order?->bom_id;

        return RoutingOperationMaterial::withoutGlobalScopes()
            ->where('routing_operation_id', $this->routing_operation_id)
            ->when($bomId, fn ($q) => $q->where('bom_id', $bomId))
            ->when(
                is_array($this->selected_routing_material_ids),
                fn ($q) => $q->whereIn('id', $this->selected_routing_material_ids ?: [0]),
                fn ($q) => $q->where('is_alternative', false)
            )
            ->with(['material.uom'])
            ->get()
            // SF-2: a BOM material row is always our material (sent to the vendor on an outsourced operation);
            // the vendor's own materials are only the operation tick, never rows
            ->values();
    }
}

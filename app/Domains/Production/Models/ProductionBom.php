<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class ProductionBom extends BaseModel
{
    use HasFactory, SoftDeletes;

    protected $table = 'production_boms';

    public const USAGE_CONTEXTS = ['manufacturing', 'engineering', 'prototype', 'costing'];

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING_APPROVAL = 'pending_approval';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_ACTIVE = 'approved';
    public const STATUS_INACTIVE = 'inactive';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_SUPERSEDED = 'inactive';
    public const STATUS_UNDER_REVISION = 'under_revision';

    protected $fillable = [
        'tenant_id',
        'bom_number',
        'bom_name',
        'bom_type', // manufacturing, engineering, sales, phantom, subcontracting
        'usage_context', // manufacturing, engineering, prototype, costing
        'product_id',
        'routing_id',
        'base_quantity',
        'base_uom_id',
        'version',
        'revision',
        'revision_reason',
        'effective_date',
        'expiry_date',
        'status', // draft, pending_approval, approved, inactive, cancelled, under_revision
        'notes',
        'operation_input_flags', // TF-01
        'operation_wip_sources', // Explicit multi-source WIP map: {routing_op_id: [source_routing_op_ids]}
        'operation_vendor_material_flags', // SF-2
        'has_warning',
        'warning_reason',
        'calculated_material_cost',
        'calculated_routing_cost',
        'calculated_overhead_cost',
        'calculated_total_cost',
        'calculated_unit_cost',
        'cost_calculated_at',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'effective_date' => 'date',
        'expiry_date' => 'date',
        'approved_at' => 'datetime',
        'cost_calculated_at' => 'datetime',
        'revision' => 'integer',
        'base_quantity' => 'float',
        'calculated_material_cost' => 'float',
        'calculated_routing_cost' => 'float',
        'calculated_overhead_cost' => 'float',
        'calculated_total_cost' => 'float',
        'calculated_unit_cost' => 'float',
        'routing_id' => 'integer',
        'has_warning' => 'boolean',
        'operation_input_flags' => 'array', // TF-01 "Previous OP materials" per routing operation
        'operation_wip_sources' => 'array', // Multi-source WIP map: {routing_op_id: [source_routing_op_ids]}
        'operation_vendor_material_flags' => 'array', // SF-2 "Vendor-supplied materials" per outsourced routing operation
    ];

    /**
     * TF-01: does the routing operation work on the previous operation's output? An explicit choice on the BOM wins;
     * without one, a dependent operation (it has a predecessor and is not parallel) does.
     */
    public function usesPreviousOpOutput(?\App\Domains\Production\Models\RoutingOperation $op): bool
    {
        if (!$op) {
            return false;
        }
        $flags = (array) ($this->operation_input_flags ?? []);
        if (array_key_exists((string) $op->id, $flags)) {
            return (bool) $flags[(string) $op->id];
        }

        return !empty($op->previous_operation_id) && !$op->is_parallel;
    }

    /** Explicit routing_operation_id list whose WIP feeds $op; falls back to legacy flags/previous_operation_id. */
    public function wipSourceOpIds(?\App\Domains\Production\Models\RoutingOperation $op): array
    {
        if (!$op) {
            return [];
        }
        $map = (array) ($this->operation_wip_sources ?? []);
        if (array_key_exists((string) $op->id, $map)) {
            return array_values(array_unique(array_filter(array_map('intval', (array) $map[(string) $op->id]))));
        }
        if ($this->usesPreviousOpOutput($op) && !empty($op->previous_operation_id)) {
            return [(int) $op->previous_operation_id];
        }
        return [];
    }

    /** SF-2: does the vendor use its own materials on this outsourced routing operation? (BOM tick, default off) */
    public function vendorSuppliesMaterials(?\App\Domains\Production\Models\RoutingOperation $op): bool
    {
        if (!$op || !$op->isOutsourced()) {
            return false;
        }

        return (bool) (((array) ($this->operation_vendor_material_flags ?? []))[(string) $op->id] ?? false);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function baseUom(): BelongsTo
    {
        return $this->belongsTo(Uom::class, 'base_uom_id');
    }

    // [INVERSION-DECOUPLE-TRACK-03] Old inverse routings relationship commented out
    // public function routings(): HasMany
    // {
    //     return $this->hasMany(Routing::class, 'bom_id');
    // }

    /**
     * Inverted relationship: A BOM belongs directly to its process Routing.
     */
    public function routing(): BelongsTo
    {
        return $this->belongsTo(Routing::class, 'routing_id');
    }

    /**
     * BM-IMPL-14 / RT-IMPL-05: live routing advisories worked out from the linked routing's current status,
     * removed operations carrying materials, and outdated routing cost snapshots — never stored.
     *
     * @return array<int, array{code: string, message: string, blocks_approval: bool}>
     */
    public function getRoutingAdvisoryAttribute(): array
    {
        if (!$this->routing_id || in_array($this->status, [self::STATUS_CANCELLED, self::STATUS_INACTIVE], true)) {
            return [];
        }

        $deletedMsgs = $this->exists ? self::deletedOperationMessages($this->id) : [];

        return self::buildRoutingAdvisories($this->routing, $deletedMsgs);
    }

    /**
     * Build structured live routing advisories for a BOM header + deleted-operation list.
     *
     * @param  array<int, string>  $deletedOpMessages
     * @return array<int, array{code: string, message: string, blocks_approval: bool}>
     */
    public static function buildRoutingAdvisories(?Routing $routing, array $deletedOpMessages = []): array
    {
        $advisories = [];

        if (!$routing) {
            $advisories[] = [
                'code'            => 'not_active',
                'message'         => "The linked routing no longer exists. This BOM can't be approved until an active routing is linked.",
                'blocks_approval' => true,
            ];
        } elseif ($routing->status !== Routing::STATUS_ACTIVE) {
            $status = str_replace('_', ' ', $routing->status);
            $advisories[] = [
                'code'            => 'not_active',
                'message'         => "Linked routing {$routing->routing_number} is {$status}. This BOM can't be approved until the routing is active.",
                'blocks_approval' => true,
            ];
        }

        foreach ($deletedOpMessages as $msg) {
            $advisories[] = [
                'code'            => 'operation_removed',
                'message'         => $msg,
                'blocks_approval' => true,
            ];
        }

        if ($routing) {
            $costStatus = app(\App\Domains\Production\Services\RoutingCostStatusService::class)->check($routing);
            if (!empty($costStatus['outdated'])) {
                $advisories[] = [
                    'code'            => 'routing_outdated',
                    'message'         => "Linked routing {$routing->routing_number} has outdated operation costs. {$costStatus['action']}",
                    'blocks_approval' => false,
                ];
            }
            // BM-IMPL-14 #2: check c also covers inactive resources (RT-IMPL-18) — same shared routing check, warning only
            if (!empty($costStatus['inactive'])) {
                $advisories[] = [
                    'code'            => 'routing_outdated',
                    'message'         => "Linked routing {$routing->routing_number}: " . collect($costStatus['inactive'])->pluck('message')->implode(' ') . ' ' . ($costStatus['inactive_header'] ?? ''),
                    'blocks_approval' => false,
                ];
            }
        }

        return $advisories;
    }

    /**
     * RT-IMPL-09 (RT-10 rule 7): allocations of this BOM that point to an operation removed (soft-deleted) from the
     * routing — worked out live. One message per removed operation.
     *
     * @return array<int, string>
     */
    public function getDeletedOperationAdvisoriesAttribute(): array
    {
        if (!$this->exists || in_array($this->status, [self::STATUS_CANCELLED, self::STATUS_INACTIVE], true)) {
            return [];
        }

        return self::deletedOperationMessages($this->id);
    }

    /** @return array<int, string> one message per removed operation that still carries this BOM's materials */
    public static function deletedOperationMessages(int $bomId): array
    {
        $opIds = RoutingOperationMaterial::where('bom_id', $bomId)->pluck('routing_operation_id')->unique()->filter();
        if ($opIds->isEmpty()) {
            return [];
        }

        return RoutingOperation::onlyTrashed()->whereIn('id', $opIds)->with(['routing' => fn($q) => $q->withTrashed()])->get()
            ->map(fn($op) => "Routing changed: operation {$op->operation_number} ({$op->name}) was removed from routing "
                . ($op->routing?->routing_number ?? '#' . $op->routing_id) . '. Move or remove its materials before saving.')
            ->values()
            ->all();
    }

    /** @return array<int, string> */
    public static function deletedOperationNumbers(int $bomId): array
    {
        $opIds = RoutingOperationMaterial::where('bom_id', $bomId)->pluck('routing_operation_id')->unique()->filter();
        if ($opIds->isEmpty()) {
            return [];
        }

        return RoutingOperation::onlyTrashed()
            ->whereIn('id', $opIds)
            ->orderBy('sequence')
            ->pluck('operation_number')
            ->filter()
            ->values()
            ->all();
    }

    /**
     * BM-IMPL-08 #7: the ONE sub-BOM chosen for a material in this BOM (stored on its allocations), or null.
     */
    public function subBomFor(int $materialId): ?self
    {
        $childId = RoutingOperationMaterial::where('bom_id', $this->id)
            ->where('material_id', $materialId)
            ->whereNotNull('child_bom_id')
            ->value('child_bom_id');

        // withoutGlobalScopes() also drops the soft-delete filter: a deleted sub-BOM must not be exploded
        return $childId ? self::withoutGlobalScopes()->whereNull('deleted_at')->find($childId) : null;
    }

    public function getActiveRoutingAttribute(): ?Routing
    {
        return $this->routing;
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductionBomItem::class, 'bom_id');
    }

    public function operationMaterials(): HasMany
    {
        return $this->hasMany(RoutingOperationMaterial::class, 'bom_id');
    }

    public function allocations(): HasMany
    {
        return $this->operationMaterials();
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(ProductionBomApproval::class, 'bom_id')->orderBy('created_at', 'desc');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    // Status Helpers
    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('status', 'draft');
    }

    public function isPendingApproval(): bool
    {
        return $this->status === 'pending_approval';
    }

    public function isApproved(): bool
    {
        return in_array($this->status, ['approved', 'scheduled'], true);
    }

    public function isScheduled(): bool
    {
        return $this->status === 'scheduled'
            || (in_array($this->status, ['approved', 'active'], true) && $this->effective_date && $this->effective_date->toDateString() > Carbon::today()->toDateString());
    }

    public function isCurrentlyActive(): bool
    {
        if (!in_array($this->status, ['approved', 'active', 'scheduled'], true)) {
            return false;
        }

        $today = Carbon::today()->toDateString();
        $startDate = $this->effective_date ? $this->effective_date->toDateString() : null;
        $endDate = $this->expiry_date ? $this->expiry_date->toDateString() : null;

        if ($startDate && $startDate > $today) {
            return false;
        }

        if ($endDate && $endDate < $today) {
            return false;
        }

        return true;
    }

    public function isInactive(): bool
    {
        return $this->status === 'inactive';
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function isUnderRevision(): bool
    {
        return $this->status === 'under_revision';
    }

    // Active scope (approved/scheduled and current date fits effective range)
    public function scopeActive(Builder $query): void
    {
        $today = Carbon::today()->toDateString();
        // PO-IMPL-02: a NULL start date means "active now" (same as isCurrentlyActive())
        $query->whereIn('status', ['approved', 'active', 'scheduled'])
            ->where(fn (Builder $q) => $q->whereNull('effective_date')->orWhereDate('effective_date', '<=', $today))
            ->where(function (Builder $q) use ($today): void {
                $q->whereNull('expiry_date')
                    ->orWhereDate('expiry_date', '>=', $today);
            })
            ->orderBy('effective_date', 'desc')
            ->orderBy('id', 'desc');
    }

    /**
     * Inspect component sub-BOMs used in this BOM.
     * Generates warnings if:
     * 1. A connected sub-BOM has been cancelled or deactivated.
     * 2. A newer approved/active version of a component BOM has been released.
     */
    public function getComponentWarnings(): array
    {
        // Cancelled or inactive parent BOMs do not need warnings
        if (in_array($this->status, ['cancelled', 'inactive'], true)) {
            return [];
        }

        $warnings = [];
        $this->loadMissing([
            'operationMaterials.material',
            'operationMaterials.childBom',
            'operationMaterials.routingOperation',
            'items.material',
        ]);

        // Prefer 2-tier operation allocations; fall back to master items only for legacy BOMs without allocations
        $sourceRows = $this->operationMaterials->isNotEmpty()
            ? $this->operationMaterials
            : $this->items;

        $today = Carbon::today()->toDateString();

        foreach ($sourceRows as $row) {
            if (!$row->material_id) {
                continue;
            }

            $material = $row->material;
            $materialName = $material?->name ?? 'Component';
            $materialSku = $material?->sku ?? '';
            $opNumber = $row->routingOperation?->operation_number;
            $explicitChildBomId = $row->child_bom_id;
            $rowId = $row instanceof RoutingOperationMaterial ? $row->id : $row->id;
            $bomItemId = $row instanceof RoutingOperationMaterial ? $row->bom_item_id : $row->id;

            // Check if allocation has an explicit child_bom_id
            if ($explicitChildBomId) {
                $childBom = ($row instanceof RoutingOperationMaterial ? $row->childBom : null)
                    ?? self::withoutGlobalScopes()->find($explicitChildBomId);

                if ($childBom) {
                    // a soft-deleted sub-BOM is gone for good: warn exactly like a cancelled one
                    $childIsDeleted = method_exists($childBom, 'trashed') && $childBom->trashed();
                    $childStatusStr = $childIsDeleted ? 'Deleted' : ucfirst($childBom->status);
                    $isChildCancelled = $childIsDeleted || ($childBom->status === 'cancelled');
                    $childVerb = $childIsDeleted ? 'deleted' : 'cancelled';
                    $isChildInactive = in_array($childBom->status, ['inactive', 'superseded'], true)
                        || ($childBom->expiry_date && Carbon::parse($childBom->expiry_date)->toDateString() < $today);

                    // Check if a newer approved version exists for this component product
                    $latestApprovedBom = self::withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->where('tenant_id', $this->tenant_id)
                        ->where('product_id', $row->material_id)
                        ->whereIn('status', ['approved', 'active'])
                        ->where(function ($q) use ($today) {
                            $q->whereNull('expiry_date')
                              ->orWhere('expiry_date', '>=', $today);
                        })
                        ->where('id', '!=', $childBom->id)
                        ->orderByDesc('id')
                        ->first();

                    $hasNewerVersion = ($latestApprovedBom && $latestApprovedBom->id > $childBom->id);

                    if ($isChildCancelled) {
                        $message = $hasNewerVersion
                            ? "Sub-BOM {$childBom->bom_number} v{$childBom->version} [Status: {$childStatusStr}] for '{$materialName}' was {$childVerb} and a newer approved version v{$latestApprovedBom->version} [Status: Active] ({$latestApprovedBom->bom_number}) is available."
                            : "Sub-BOM {$childBom->bom_number} v{$childBom->version} [Status: {$childStatusStr}] for '{$materialName}' was {$childVerb} and has no active replacement.";

                        $warnings[] = [
                            'type'                => 'cancelled',
                            'item_id'             => $bomItemId,
                            'allocation_id'       => $rowId,
                            'operation_number'    => $opNumber,
                            'material_name'       => $materialName,
                            'material_sku'        => $materialSku,
                            'child_bom_id'        => $childBom->id,
                            'child_bom_number'    => $childBom->bom_number,
                            'child_bom_version'   => $childBom->version,
                            'child_bom_status'    => $childBom->status,
                            'latest_bom_id'       => $latestApprovedBom?->id,
                            'latest_bom_number'   => $latestApprovedBom?->bom_number,
                            'latest_bom_version'  => $latestApprovedBom?->version,
                            'latest_bom_status'   => $latestApprovedBom?->status,
                            'message'             => $message,
                        ];
                    } elseif ($isChildInactive) {
                        $message = $hasNewerVersion
                            ? "Sub-BOM {$childBom->bom_number} v{$childBom->version} [Status: {$childStatusStr}] for '{$materialName}' is inactive/expired and a newer approved version v{$latestApprovedBom->version} [Status: Active] ({$latestApprovedBom->bom_number}) is available."
                            : "Sub-BOM {$childBom->bom_number} v{$childBom->version} [Status: {$childStatusStr}] for '{$materialName}' is inactive/expired and has no active replacement.";

                        $warnings[] = [
                            'type'                => 'inactive',
                            'item_id'             => $bomItemId,
                            'allocation_id'       => $rowId,
                            'operation_number'    => $opNumber,
                            'material_name'       => $materialName,
                            'material_sku'        => $materialSku,
                            'child_bom_id'        => $childBom->id,
                            'child_bom_number'    => $childBom->bom_number,
                            'child_bom_version'   => $childBom->version,
                            'child_bom_status'    => $childBom->status,
                            'latest_bom_id'       => $latestApprovedBom?->id,
                            'latest_bom_number'   => $latestApprovedBom?->bom_number,
                            'latest_bom_version'  => $latestApprovedBom?->version,
                            'latest_bom_status'   => $latestApprovedBom?->status,
                            'message'             => $message,
                        ];
                    } elseif ($hasNewerVersion) {
                        $warnings[] = [
                            'type'                => 'version_updated',
                            'item_id'             => $bomItemId,
                            'allocation_id'       => $rowId,
                            'operation_number'    => $opNumber,
                            'material_name'       => $materialName,
                            'material_sku'        => $materialSku,
                            'child_bom_id'        => $childBom->id,
                            'child_bom_number'    => $childBom->bom_number,
                            'child_bom_version'   => $childBom->version,
                            'child_bom_status'    => $childBom->status,
                            'latest_bom_id'       => $latestApprovedBom->id,
                            'latest_bom_number'   => $latestApprovedBom->bom_number,
                            'latest_bom_version'  => $latestApprovedBom->version,
                            'latest_bom_status'   => $latestApprovedBom->status,
                            'message'             => "Sub-BOM {$childBom->bom_number} v{$childBom->version} [Status: {$childStatusStr}] for '{$materialName}' has a newer approved version v{$latestApprovedBom->version} [Status: Active] ({$latestApprovedBom->bom_number}).",
                        ];
                    }
                }
            } else {
                // If material has BOMs, but child_bom_id was not explicitly set on this row
                $activeChildBom = self::withoutGlobalScopes()
                    ->whereNull('deleted_at')
                    ->where('tenant_id', $this->tenant_id)
                    ->where('product_id', $row->material_id)
                    ->whereIn('status', ['approved', 'active', 'scheduled'])
                    ->where(function ($q) use ($today) {
                        $q->whereNull('expiry_date')
                          ->orWhere('expiry_date', '>=', $today);
                    })
                    ->orderByDesc('id')
                    ->first();

                $oldChildBom = self::withoutGlobalScopes()
                    ->where('tenant_id', $this->tenant_id)
                    ->where('product_id', $row->material_id)
                    ->whereIn('status', ['cancelled', 'inactive', 'superseded'])
                    ->where(function ($q) use ($activeChildBom) {
                        if ($activeChildBom) {
                            $q->where('id', '<', $activeChildBom->id);
                        }
                    })
                    ->latest('id')
                    ->first();

                if ($oldChildBom && $activeChildBom) {
                    $oldStatusStr = ucfirst($oldChildBom->status);
                    $warnings[] = [
                        'type'                => 'version_updated',
                        'item_id'             => $bomItemId,
                        'allocation_id'       => $rowId,
                        'operation_number'    => $opNumber,
                        'material_name'       => $materialName,
                        'material_sku'        => $materialSku,
                        'child_bom_id'        => $oldChildBom->id,
                        'child_bom_number'    => $oldChildBom->bom_number,
                        'child_bom_version'   => $oldChildBom->version,
                        'child_bom_status'    => $oldChildBom->status,
                        'latest_bom_id'       => $activeChildBom->id,
                        'latest_bom_number'   => $activeChildBom->bom_number,
                        'latest_bom_version'  => $activeChildBom->version,
                        'latest_bom_status'   => $activeChildBom->status,
                        'message'             => "Sub-BOM {$oldChildBom->bom_number} v{$oldChildBom->version} [Status: {$oldStatusStr}] for '{$materialName}' has a newer approved version v{$activeChildBom->version} [Status: Active] ({$activeChildBom->bom_number}).",
                    ];
                } elseif ($oldChildBom && !$activeChildBom) {
                    $oldStatusStr = ucfirst($oldChildBom->status);
                    $warnings[] = [
                        'type'              => 'cancelled',
                        'item_id'           => $bomItemId,
                        'allocation_id'     => $rowId,
                        'operation_number'  => $opNumber,
                        'material_name'     => $materialName,
                        'material_sku'      => $materialSku,
                        'child_bom_id'      => $oldChildBom->id,
                        'child_bom_number'  => $oldChildBom->bom_number,
                        'child_bom_version' => $oldChildBom->version,
                        'child_bom_status'  => $oldChildBom->status,
                        'message'           => "Sub-BOM {$oldChildBom->bom_number} v{$oldChildBom->version} [Status: {$oldStatusStr}] for '{$materialName}' was " . strtolower($oldStatusStr) . " and has no active replacement.",
                    ];
                } elseif (
                    !$activeChildBom
                    && $material
                    && in_array($material->type, ['semi_finished', 'semi_finished_goods'], true)
                    && in_array($material->supplier_method ?? 'manufacture', ['manufacture', 'both'], true)
                ) {
                    $warnings[] = [
                        'type'              => 'missing_sub_bom',
                        'item_id'           => $bomItemId,
                        'allocation_id'     => $rowId,
                        'operation_number'  => $opNumber,
                        'material_name'     => $materialName,
                        'material_sku'      => $materialSku,
                        'child_bom_id'      => null,
                        'child_bom_number'  => null,
                        'child_bom_version' => null,
                        'child_bom_status'  => null,
                        'message'           => "Manufactured sub-assembly '{$materialName}' has no active or scheduled approved sub-BOM.",
                    ];
                }
            }
        }

        return $warnings;
    }

    public function hasComponentWarning(): bool
    {
        if (in_array($this->status, ['cancelled', 'inactive'], true)) {
            return false;
        }

        return !empty($this->getComponentWarnings());
    }

    public function getComponentWarningSummary(): string
    {
        if (in_array($this->status, ['cancelled', 'inactive'], true)) {
            return '';
        }

        $warnings = $this->getComponentWarnings();
        if (empty($warnings)) {
            return '';
        }

        return implode('; ', array_column($warnings, 'message'));
    }

    public function refreshWarningStatus(): bool
    {
        if (in_array($this->status, ['cancelled', 'inactive'], true)) {
            if ($this->has_warning || $this->warning_reason !== null) {
                $this->update([
                    'has_warning'    => false,
                    'warning_reason' => null,
                ]);
            }
            return false;
        }

        $warnings = $this->getComponentWarnings();
        $hasWarning = !empty($warnings);
        $reason = $hasWarning ? $this->getComponentWarningSummary() : null;

        $this->update([
            'has_warning'    => $hasWarning,
            'warning_reason' => $reason,
        ]);

        return $hasWarning;
    }
}

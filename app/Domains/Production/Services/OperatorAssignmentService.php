<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionOperatorAssignment;
use App\Domains\Production\Models\ProductionOperatorAssignmentLog;
use App\Domains\Production\Models\SectionManualProduction;
use App\Domains\Production\Models\WorkCenterEmployeeAssignment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OperatorAssignmentService
{
    public function isSuperAdmin(?User $user): bool
    {
        if (!$user) {
            return false;
        }
        return in_array(strtolower($user->role ?? ''), ['super_admin', 'superadmin', 'admin', 'administrator'], true)
            || $user->email === 'admin@example.com';
    }

    /**
     * Enforce execution access rule:
     *  - Super Admin can always operate.
     *  - If the operation has NO active assigned operators, only Super Admin can operate.
     *  - Otherwise, only an actively assigned operator (or Super Admin) can operate.
     */
    public function assertCanOperate(?int $operatorId, ProductionOrderOperation $op, int $tenantId): void
    {
        $user = $operatorId ? User::find($operatorId) : null;
        if ($this->isSuperAdmin($user)) {
            return;
        }

        $activeUserIds = ProductionOperatorAssignment::where('tenant_id', $tenantId)
            ->where('production_order_operation_id', $op->id)
            ->whereIn('status', [
                ProductionOperatorAssignment::STATUS_ASSIGNED,
                ProductionOperatorAssignment::STATUS_ACCEPTED,
            ])
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($activeUserIds)) {
            throw new \LogicException('No operator is assigned to this operation. Only a Super Admin can operate an unassigned operation.');
        }

        if (!$operatorId || !in_array((int) $operatorId, $activeUserIds, true)) {
            throw new \LogicException('Only an assigned operator (or Super Admin) can perform this action.');
        }
    }

    /**
     * Return all tenant users with eligibility status and reason for an operation's work center / section / manual batch.
     *
     * @return Collection<int, array{user: User, eligible: bool, reason: string, already_assigned: bool}>
     */
    public function getOperatorOptionsForOperation(ProductionOrderOperation $op, int $tenantId): Collection
    {
        $users = User::where('tenant_id', $tenantId)->orderBy('name')->get();

        $assignedUserIds = ProductionOperatorAssignment::where('tenant_id', $tenantId)
            ->where('production_order_operation_id', $op->id)
            ->whereIn('status', [
                ProductionOperatorAssignment::STATUS_ASSIGNED,
                ProductionOperatorAssignment::STATUS_ACCEPTED,
            ])
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $wcAssignments = WorkCenterEmployeeAssignment::where('tenant_id', $tenantId)
            ->where('work_center_id', $op->work_center_id)
            ->where('active', true)
            ->with(['employee:id,user_id'])
            ->get()
            ->filter(fn ($a) => !empty($a->employee?->user_id))
            ->groupBy(fn ($a) => (int) $a->employee->user_id);

        // Active manual batch memberships (maps work_center_employee_id => batch names)
        $assignmentIds = $wcAssignments->flatten()->pluck('id')->all();
        $batchMap = [];
        if (!empty($assignmentIds)) {
            $rows = DB::table('production_section_manual_production_employees as mpe')
                ->join('production_section_manual_productions as mp', 'mp.id', '=', 'mpe.manual_production_id')
                ->whereIn('mpe.work_center_employee_id', $assignmentIds)
                ->where('mp.active', true)
                ->whereNull('mp.deleted_at')
                ->get(['mpe.work_center_employee_id', 'mp.id as batch_id', 'mp.batch_name']);
            foreach ($rows as $row) {
                $batchMap[(int) $row->work_center_employee_id][] = [
                    'batch_id' => (int) $row->batch_id,
                    'batch_name' => (string) $row->batch_name,
                ];
            }
        }

        $targetSectionId = $op->section_id ?: ($op->machine?->section_id ?? null);
        $targetBatchId = $op->section_manual_production_id ? (int) $op->section_manual_production_id : null;
        $targetBatchName = $targetBatchId
            ? (SectionManualProduction::where('id', $targetBatchId)->value('batch_name') ?? "Batch #{$targetBatchId}")
            : null;

        return $users->map(function (User $user) use ($assignedUserIds, $wcAssignments, $batchMap, $targetSectionId, $targetBatchId, $targetBatchName) {
            $alreadyAssigned = in_array((int) $user->id, $assignedUserIds, true);

            if ($this->isSuperAdmin($user)) {
                return [
                    'user' => $user,
                    'eligible' => true,
                    'reason' => 'Super Admin',
                    'already_assigned' => $alreadyAssigned,
                ];
            }

            $userWcRows = $wcAssignments->get((int) $user->id, collect());
            if ($userWcRows->isEmpty()) {
                return [
                    'user' => $user,
                    'eligible' => false,
                    'reason' => 'Not assigned to this work center',
                    'already_assigned' => $alreadyAssigned,
                ];
            }

            // Work-center level operator (section_id IS NULL) has access to all resources in this work center
            if ($userWcRows->contains(fn ($a) => $a->section_id === null)) {
                return [
                    'user' => $user,
                    'eligible' => true,
                    'reason' => 'Work Center Operator',
                    'already_assigned' => $alreadyAssigned,
                ];
            }

            // Manual-batch operation: worker must be assigned to this exact manual batch
            if ($targetBatchId) {
                foreach ($userWcRows as $a) {
                    foreach ($batchMap[$a->id] ?? [] as $b) {
                        if ($b['batch_id'] === $targetBatchId) {
                            return [
                                'user' => $user,
                                'eligible' => true,
                                'reason' => "Batch: {$b['batch_name']}",
                                'already_assigned' => $alreadyAssigned,
                            ];
                        }
                    }
                }
                return [
                    'user' => $user,
                    'eligible' => false,
                    'reason' => "Not assigned to manual batch {$targetBatchName}",
                    'already_assigned' => $alreadyAssigned,
                ];
            }

            // Machine operation: worker must be assigned to this section and NOT in any active manual batch
            $sectionRows = $targetSectionId
                ? $userWcRows->filter(fn ($a) => (int) $a->section_id === (int) $targetSectionId)
                : $userWcRows;

            if ($sectionRows->isEmpty()) {
                return [
                    'user' => $user,
                    'eligible' => false,
                    'reason' => 'Assigned to a different section',
                    'already_assigned' => $alreadyAssigned,
                ];
            }

            foreach ($sectionRows as $a) {
                if (empty($batchMap[$a->id])) {
                    return [
                        'user' => $user,
                        'eligible' => true,
                        'reason' => 'Section Operator',
                        'already_assigned' => $alreadyAssigned,
                    ];
                }
            }

            $firstBatch = $batchMap[$sectionRows->first()->id][0]['batch_name'] ?? 'manual batch';
            return [
                'user' => $user,
                'eligible' => false,
                'reason' => "Assigned to manual batch: {$firstBatch}",
                'already_assigned' => $alreadyAssigned,
            ];
        })->values();
    }

    /**
     * Add an operator to an operation (supports multiple active operators per operation).
     */
    public function assign(int $tenantId, int $operationId, int $operatorId, int $assignedBy, ?string $remarks = null): ProductionOperatorAssignment
    {
        return DB::transaction(function () use ($tenantId, $operationId, $operatorId, $assignedBy, $remarks) {
            $op = ProductionOrderOperation::with('machine')->findOrFail($operationId);

            if (in_array($op->status, [ProductionOrderOperation::STATUS_COMPLETED, ProductionOrderOperation::STATUS_CANCELLED], true)) {
                throw new \LogicException('Cannot assign operator: This operation is already ' . $op->status . '.');
            }

            $this->validateSchedulingRequirements($op);
            $this->validateOperatorQualification($operatorId, $op, $tenantId);

            $alreadyAssigned = ProductionOperatorAssignment::where('tenant_id', $tenantId)
                ->where('production_order_operation_id', $operationId)
                ->where('user_id', $operatorId)
                ->whereIn('status', [
                    ProductionOperatorAssignment::STATUS_ASSIGNED,
                    ProductionOperatorAssignment::STATUS_ACCEPTED,
                ])
                ->exists();

            if ($alreadyAssigned) {
                throw new \LogicException('This operator is already assigned to this operation.');
            }

            if (!$op->operator_id) {
                $op->update(['operator_id' => $operatorId]);
            }

            $assignment = ProductionOperatorAssignment::create([
                'tenant_id'                      => $tenantId,
                'production_order_operation_id'  => $operationId,
                'user_id'                        => $operatorId,
                'assigned_by'                    => $assignedBy,
                'assigned_at'                    => now(),
                'status'                         => ProductionOperatorAssignment::STATUS_ASSIGNED,
                'remarks'                        => $remarks,
            ]);

            ProductionOperatorAssignmentLog::create([
                'tenant_id'              => $tenantId,
                'operator_assignment_id' => $assignment->id,
                'previous_operator_id'   => null,
                'new_operator_id'        => $operatorId,
                'action'                 => 'assigned',
                'remarks'                => $remarks,
                'changed_by'             => $assignedBy,
            ]);

            app(ProductionNotificationService::class)->notifyOperatorAssignment($operatorId, $op, $assignedBy);

            return $assignment;
        });
    }

    /**
     * Remove a single operator assignment from a non-terminal operation.
     */
    public function remove(int $tenantId, int $assignmentId, int $removedBy, ?string $remarks = null): void
    {
        DB::transaction(function () use ($tenantId, $assignmentId, $removedBy, $remarks) {
            $assignment = ProductionOperatorAssignment::where('tenant_id', $tenantId)->findOrFail($assignmentId);
            $op = ProductionOrderOperation::findOrFail($assignment->production_order_operation_id);

            if (in_array($op->status, [ProductionOrderOperation::STATUS_COMPLETED, ProductionOrderOperation::STATUS_CANCELLED], true)) {
                throw new \LogicException('Cannot remove operator: This operation is already ' . $op->status . '.');
            }

            $oldOperatorId = $assignment->user_id;
            $hasWorked = \App\Domains\Production\Models\ProductionOperationTimeLog::where('tenant_id', $tenantId)
                ->where('production_order_operation_id', $op->id)
                ->where('operator_id', $oldOperatorId)
                ->where('is_active', true)
                ->exists();

            if ($hasWorked) {
                $assignment->update([
                    'status'       => ProductionOperatorAssignment::STATUS_COMPLETED,
                    'completed_at' => now(),
                ]);
            } else {
                $assignment->update(['status' => ProductionOperatorAssignment::STATUS_REJECTED]);
            }

            ProductionOperatorAssignmentLog::create([
                'tenant_id'              => $tenantId,
                'operator_assignment_id' => $assignment->id,
                'previous_operator_id'   => $oldOperatorId,
                'new_operator_id'        => null,
                'action'                 => $hasWorked ? 'completed' : 'removed',
                'remarks'                => $remarks ?? ($hasWorked ? 'Removed after logging work on operation' : null),
                'changed_by'             => $removedBy,
            ]);

            if ((int) $op->operator_id === (int) $oldOperatorId) {
                $nextUserId = ProductionOperatorAssignment::where('tenant_id', $tenantId)
                    ->where('production_order_operation_id', $op->id)
                    ->whereIn('status', [
                        ProductionOperatorAssignment::STATUS_ASSIGNED,
                        ProductionOperatorAssignment::STATUS_ACCEPTED,
                    ])
                    ->value('user_id');
                $op->update(['operator_id' => $nextUserId]);
            }
        });
    }

    /**
     * Complete all active operator assignments when the operation itself completes.
     */
    public function completeAllForOperation(int $tenantId, int $operationId, ?int $completedBy = null): void
    {
        $active = ProductionOperatorAssignment::where('tenant_id', $tenantId)
            ->where('production_order_operation_id', $operationId)
            ->whereIn('status', [
                ProductionOperatorAssignment::STATUS_ASSIGNED,
                ProductionOperatorAssignment::STATUS_ACCEPTED,
            ])
            ->get();

        foreach ($active as $assignment) {
            $assignment->update([
                'status'       => ProductionOperatorAssignment::STATUS_COMPLETED,
                'completed_at' => now(),
            ]);

            ProductionOperatorAssignmentLog::create([
                'tenant_id'              => $tenantId,
                'operator_assignment_id' => $assignment->id,
                'previous_operator_id'   => $assignment->user_id,
                'new_operator_id'        => $assignment->user_id,
                'action'                 => 'completed',
                'remarks'                => 'Operation completed',
                'changed_by'             => $completedBy ?? $assignment->user_id,
            ]);
        }
    }

    /**
     * Reassign operator.
     */
    public function reassign(int $tenantId, int $assignmentId, int $newOperatorId, int $changerId, ?string $remarks = null): ProductionOperatorAssignment
    {
        return DB::transaction(function () use ($tenantId, $assignmentId, $newOperatorId, $changerId, $remarks) {
            $assignment = ProductionOperatorAssignment::findOrFail($assignmentId);
            $op = ProductionOrderOperation::findOrFail($assignment->production_order_operation_id);

            $this->validateSchedulingRequirements($op);
            $this->validateOperatorQualification($newOperatorId, $op, $tenantId);

            if ($this->isOperationStarted($op)) {
                throw new \LogicException("Cannot change operator: This operation has already started.");
            }

            $oldOperatorId = $assignment->user_id;

            $op->update(['operator_id' => $newOperatorId]);

            $assignment->update([
                'user_id'     => $newOperatorId,
                'assigned_by' => $changerId,
                'assigned_at' => now(),
                'status'      => ProductionOperatorAssignment::STATUS_ASSIGNED,
                'remarks'     => $remarks,
            ]);

            ProductionOperatorAssignmentLog::create([
                'tenant_id'              => $tenantId,
                'operator_assignment_id' => $assignment->id,
                'previous_operator_id'   => $oldOperatorId,
                'new_operator_id'        => $newOperatorId,
                'action'                 => 'reassigned',
                'remarks'                => $remarks,
                'changed_by'             => $changerId,
            ]);

            app(ProductionNotificationService::class)->notifyOperatorAssignment($newOperatorId, $op, $changerId);

            return $assignment;
        });
    }

    /**
     * Accept assignment.
     */
    public function accept(int $tenantId, int $assignmentId, int $operatorId, ?string $remarks = null): ProductionOperatorAssignment
    {
        return DB::transaction(function () use ($tenantId, $assignmentId, $operatorId, $remarks) {
            $assignment = ProductionOperatorAssignment::findOrFail($assignmentId);

            if ($assignment->user_id !== $operatorId) {
                throw new \LogicException("You are not authorized to accept this assignment.");
            }

            $assignment->update([
                'status'      => ProductionOperatorAssignment::STATUS_ACCEPTED,
                'accepted_at' => now(),
            ]);

            ProductionOperatorAssignmentLog::create([
                'tenant_id'              => $tenantId,
                'operator_assignment_id' => $assignment->id,
                'previous_operator_id'   => null,
                'new_operator_id'        => $operatorId,
                'action'                 => 'accepted',
                'remarks'                => $remarks,
                'changed_by'             => $operatorId,
            ]);

            return $assignment;
        });
    }

    /**
     * Reject assignment.
     */
    public function reject(int $tenantId, int $assignmentId, int $operatorId, ?string $remarks = null): ProductionOperatorAssignment
    {
        return DB::transaction(function () use ($tenantId, $assignmentId, $operatorId, $remarks) {
            $assignment = ProductionOperatorAssignment::findOrFail($assignmentId);

            if ($assignment->user_id !== $operatorId) {
                throw new \LogicException("You are not authorized to reject this assignment.");
            }

            $assignment->update([
                'status' => ProductionOperatorAssignment::STATUS_REJECTED,
            ]);

            ProductionOperatorAssignmentLog::create([
                'tenant_id'              => $tenantId,
                'operator_assignment_id' => $assignment->id,
                'previous_operator_id'   => null,
                'new_operator_id'        => $operatorId,
                'action'                 => 'rejected',
                'remarks'                => $remarks,
                'changed_by'             => $operatorId,
            ]);

            return $assignment;
        });
    }

    /**
     * Complete assignment.
     */
    public function complete(int $tenantId, int $assignmentId, int $operatorId, ?string $remarks = null): ProductionOperatorAssignment
    {
        return DB::transaction(function () use ($tenantId, $assignmentId, $operatorId, $remarks) {
            $assignment = ProductionOperatorAssignment::findOrFail($assignmentId);

            if ($assignment->user_id !== $operatorId) {
                throw new \LogicException("You are not authorized to complete this assignment.");
            }

            $assignment->update([
                'status'       => ProductionOperatorAssignment::STATUS_COMPLETED,
                'completed_at' => now(),
            ]);

            ProductionOperatorAssignmentLog::create([
                'tenant_id'              => $tenantId,
                'operator_assignment_id' => $assignment->id,
                'previous_operator_id'   => null,
                'new_operator_id'        => $operatorId,
                'action'                 => 'completed',
                'remarks'                => $remarks,
                'changed_by'             => $operatorId,
            ]);

            return $assignment;
        });
    }

    /**
     * Validate if operator is eligible for the operation based on WC / Section / Manual-batch assignment rules.
     */
    public function validateOperatorQualification(int $operatorId, ProductionOrderOperation $op, int $tenantId): void
    {
        $opt = $this->getOperatorOptionsForOperation($op, $tenantId)
            ->first(fn ($row) => (int) $row['user']->id === (int) $operatorId);

        if (!$opt) {
            throw new \LogicException('Operator not found in this tenant.');
        }

        if (!$opt['eligible']) {
            throw new \LogicException('Operator is not eligible: ' . $opt['reason'] . '.');
        }
    }

    /**
     * Validate that a schedule exists for the production order.
     */
    private function validateSchedulingRequirements(ProductionOrderOperation $op): void
    {
        $order = $op->order;
        if (!$order || $order->schedules()->count() === 0) {
            throw new \LogicException("Cannot assign operator: A schedule must be generated for the production order first.");
        }
    }

    /**
     * Check if an operation has started execution.
     */
    public function isOperationStarted(ProductionOrderOperation $op): bool
    {
        $schedOp = \App\Domains\Production\Models\ProductionScheduleOperation::where('production_order_operation_id', $op->id)->first();

        return ($schedOp && in_array($schedOp->status, [
            \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_RUNNING,
            \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_PAUSED,
            \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_COMPLETED,
        ]))
        || in_array($op->status, [
            ProductionOrderOperation::STATUS_RUNNING,
            ProductionOrderOperation::STATUS_PAUSED,
            ProductionOrderOperation::STATUS_COMPLETED,
        ])
        || !empty($op->actual_start_time)
        || ($schedOp && !empty($schedOp->actual_start))
        || (float)($op->quantity_produced ?? 0) > 0;
    }
}

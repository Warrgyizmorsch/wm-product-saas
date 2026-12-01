<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionDeviation;
use App\Domains\Production\Models\ProductionNcrDecision;
use App\Domains\Production\Models\ProductionQualityPlan;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * QU-06 (docs/quality_rework_scrap_map_2026-12-01.md §8): deviation waivers per QC plan.
 *  - fields: QC plan (an approved plan version, W-3), start date, expiry date, details
 *  - draft: editable and deletable; finalized with the e-signature (checked by the controller), no edits after (W-2)
 *  - delete = soft delete, only while no NCR has used the waiver for "use as is"
 */
class DeviationService
{
    public function createDeviation(int $tenantId, array $data): ProductionDeviation
    {
        $plan = $this->approvedPlan($tenantId, (int) ($data['quality_plan_id'] ?? 0));

        return DB::transaction(fn () => ProductionDeviation::create([
            'tenant_id' => $tenantId,
            'deviation_number' => 'DEV-' . strtoupper(uniqid()),
            'quality_plan_id' => $plan->id,
            'description' => trim((string) $data['description']),
            'start_date' => $data['start_date'],
            'expiration_date' => $data['expiration_date'],
            'status' => ProductionDeviation::STATUS_DRAFT,
        ]));
    }

    public function updateDeviation(int $deviationId, array $data, int $tenantId): ProductionDeviation
    {
        $deviation = ProductionDeviation::where('tenant_id', $tenantId)->findOrFail($deviationId);
        if ($deviation->isFinalized()) {
            throw new InvalidArgumentException("Waiver {$deviation->deviation_number} is finalized and can no longer be edited.");
        }
        $plan = $this->approvedPlan($tenantId, (int) ($data['quality_plan_id'] ?? 0));

        $deviation->update([
            'quality_plan_id' => $plan->id,
            'description' => trim((string) $data['description']),
            'start_date' => $data['start_date'],
            'expiration_date' => $data['expiration_date'],
        ]);

        return $deviation;
    }

    /** Finalize (the old "approve"): needs the e-signature, checked by the controller (QU-02) */
    public function approveDeviation(int $deviationId, int $userId, string $signature, ?int $tenantId = null): void
    {
        DB::transaction(function () use ($deviationId, $userId, $tenantId) {
            $deviation = ProductionDeviation::query()
                ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
                ->lockForUpdate()
                ->findOrFail($deviationId);

            if ($deviation->isFinalized()) {
                return;
            }
            if (!$deviation->quality_plan_id || !$deviation->start_date || !$deviation->expiration_date) {
                throw new InvalidArgumentException("Waiver {$deviation->deviation_number} needs a QC plan, a start date and an expiry date.");
            }
            if ($deviation->expiration_date->lt(now()->startOfDay())) {
                throw new InvalidArgumentException("Waiver {$deviation->deviation_number} has already expired.");
            }

            $deviation->update([
                'status' => ProductionDeviation::STATUS_FINALIZED,
                'approved_by' => $userId,
                'approved_at' => Carbon::now(),
                'esignature' => hash('sha256', $userId . $deviationId . 'approved' . now()->timestamp),
            ]);
        });
    }

    /** Soft delete — refused once an NCR has used the waiver for "use as is" */
    public function deleteDeviation(int $deviationId, int $tenantId): void
    {
        $deviation = ProductionDeviation::where('tenant_id', $tenantId)->findOrFail($deviationId);
        if (ProductionNcrDecision::where('tenant_id', $tenantId)->where('deviation_id', $deviation->id)->exists()) {
            throw new InvalidArgumentException("Waiver {$deviation->deviation_number} has been used on an NCR and cannot be deleted.");
        }

        $deviation->delete();
    }

    private function approvedPlan(int $tenantId, int $planId): ProductionQualityPlan
    {
        $plan = ProductionQualityPlan::where('tenant_id', $tenantId)->find($planId);
        if (!$plan || !$plan->isApproved()) {
            throw new InvalidArgumentException('Pick an approved QC plan for the waiver.');
        }

        return $plan;
    }
}

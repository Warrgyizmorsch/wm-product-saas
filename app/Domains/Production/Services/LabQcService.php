<?php

namespace App\Domains\Production\Services;

use App\Domains\Inventory\Services\BatchReleaseService;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionBatch;
use App\Domains\Production\Models\ProductionBatchGenealogy;
use App\Domains\Production\Models\ProductionCoa;
use App\Domains\Production\Models\ProductionJointShiftOutput;
use App\Domains\Production\Models\ProductionLabSample;
use App\Domains\Production\Models\ProductionLabSampleResult;
use App\Domains\Production\Models\ProductionQualityPlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Laboratory QC (VCI PDF 6.4, QC-02, QC-03, LIMS): register a sample, enter its readings against the product's approved quality plan,
 * release the Certificate of Analysis.
 *
 *  - Result entry is BLOCKED when the instrument's calibration is overdue (the machine's next due date, from its PM calibration schedule).
 *  - An out-of-spec reading marks the sample failed, raises an alert in the production event log and keeps the batch in quarantine: no CoA.
 *  - A release sample must cover every parameter of the plan; its CoA moves the batch (and, for a composite, the batches it was merged
 *    from) from quarantine to released, which is what lets a dispatch take the stock.
 *  - A composite batch's reading can be CALCULATED from its parent batches (weighted average by quantity), the way the PDF gets 106.0.
 */
class LabQcService
{
    public const RETAIN_DAYS = 90;

    public function __construct(private readonly ProductionEventService $events)
    {
    }

    // ───────────────────────────── register ─────────────────────────────

    /**
     * @param array{sample_type:string, production_batch_id?:int|null, product_id?:int|null, machine_id?:int|null, quantity_mt?:float|null, tank_id?:int|null, remarks?:string|null} $data
     */
    public function registerSample(int $tenantId, array $data, ?int $userId = null): ProductionLabSample
    {
        if (!in_array($data['sample_type'] ?? '', [ProductionLabSample::TYPE_IN_PROCESS, ProductionLabSample::TYPE_RELEASE], true)) {
            throw new InvalidArgumentException('The sample type must be in-process or release.');
        }

        return DB::transaction(function () use ($tenantId, $data, $userId) {
            $batch = !empty($data['production_batch_id']) ? ProductionBatch::where('tenant_id', $tenantId)->findOrFail((int) $data['production_batch_id']) : null;
            $productId = (int) ($batch?->product_id ?? $data['product_id'] ?? 0);
            if ($productId <= 0) {
                throw new InvalidArgumentException('Select the batch or the material.');
            }
            if ($data['sample_type'] === ProductionLabSample::TYPE_RELEASE && !$batch) {
                throw new InvalidArgumentException('A release sample needs the batch the Certificate of Analysis is for.');
            }
            $plan = $this->planFor($tenantId, $productId);
            if (!$plan) {
                throw new InvalidArgumentException('The material has no approved quality plan.');
            }

            $now = now();
            $prefix = 'LS-' . $now->format('ym') . '-';
            $count = ProductionLabSample::where('tenant_id', $tenantId)->where('sample_number', 'like', $prefix . '%')->count();

            return ProductionLabSample::create([
                'tenant_id' => $tenantId,
                'sample_number' => $prefix . str_pad((string) ($count + 1), 3, '0', STR_PAD_LEFT),
                'sample_type' => $data['sample_type'],
                'product_id' => $productId,
                'quality_plan_id' => $plan->id,
                'production_order_id' => $batch?->production_order_id,
                'production_batch_id' => $batch?->id,
                'tank_id' => $data['tank_id'] ?? ($batch ? $this->tankOfBatch($batch) : null),
                'machine_id' => $data['machine_id'] ?? null,
                'quantity_mt' => $data['quantity_mt'] ?? null,
                'sampled_at' => $now,
                'sampled_by' => $userId,
                'retain_until' => $now->copy()->addDays(self::RETAIN_DAYS)->toDateString(),
                'status' => 'open',
                'remarks' => $data['remarks'] ?? null,
            ]);
        });
    }

    // ───────────────────────────── results ─────────────────────────────

    /**
     * Enter the readings of a sample. Each reading: parameter_id, value, optional label (IBP / FBP of a distillation range) and calculated flag.
     *
     * @param array<int,array{parameter_id:int, value:float|string, label?:string|null, calculated?:bool}> $readings
     */
    public function enterResults(ProductionLabSample $sample, array $readings, ?int $userId = null): ProductionLabSample
    {
        if ($sample->status !== 'open') {
            throw new InvalidArgumentException('The results of this sample are already entered.');
        }
        $this->assertInstrumentCalibrated($sample);

        $plan = ProductionQualityPlan::with('parameters')->where('tenant_id', $sample->tenant_id)->findOrFail($sample->quality_plan_id);
        $params = $plan->parameters->keyBy('id');
        $readings = collect($readings)->filter(fn ($r) => isset($r['value']) && $r['value'] !== '' && $r['value'] !== null)->values();
        if ($readings->isEmpty()) {
            throw new InvalidArgumentException('Enter at least one result.');
        }

        // a release sample covers every parameter of the plan (a distillation range = IBP and FBP)
        if ($sample->sample_type === ProductionLabSample::TYPE_RELEASE) {
            foreach ($params as $p) {
                $need = $this->isRange($p->name) ? ['IBP', 'FBP'] : [null];
                foreach ($need as $label) {
                    if (!$readings->contains(fn ($r) => (int) $r['parameter_id'] === (int) $p->id && ($r['label'] ?? null) === $label)) {
                        throw new InvalidArgumentException("A release sample needs a result for {$p->name}" . ($label ? " ({$label})" : '') . '.');
                    }
                }
            }
        }

        return DB::transaction(function () use ($sample, $readings, $params, $userId) {
            $failed = false;
            foreach ($readings as $r) {
                $p = $params->get((int) $r['parameter_id']);
                if (!$p) {
                    throw new InvalidArgumentException('A result does not belong to the quality plan of this material.');
                }
                $label = !empty($r['label']) ? (string) $r['label'] : null;
                $min = $p->min_value;
                $max = $p->max_value;
                if ($label === 'IBP') {
                    $max = null;   // the start of the range may not be below the minimum
                } elseif ($label === 'FBP') {
                    $min = null;   // the end of the range may not be above the maximum
                }
                $value = round((float) $r['value'], 4);
                $pass = ($min === null || $value >= (float) $min) && ($max === null || $value <= (float) $max);
                $failed = $failed || !$pass;

                ProductionLabSampleResult::create([
                    'tenant_id' => $sample->tenant_id, 'sample_id' => $sample->id, 'parameter_id' => $p->id, 'parameter_name' => $p->name,
                    'label' => $label, 'value' => $value, 'spec_min' => $min, 'spec_max' => $max, 'outcome' => $pass ? 'pass' : 'fail',
                    'calculated' => (bool) ($r['calculated'] ?? false),
                ]);
            }

            $inProcess = $sample->sample_type === ProductionLabSample::TYPE_IN_PROCESS;
            $sample->update([
                'status' => 'resulted', 'result' => $failed ? 'failed' : 'passed', 'tested_at' => now(), 'tested_by' => $userId,
                'disposition' => $failed ? ($inProcess ? 'Out of spec, alert' : 'Out of spec, held in quarantine') : ($inProcess ? 'Pass' : 'Pass, ready for CoA'),
                'action' => $failed ? 'Alert raised. The batch stays in quarantine, no Certificate of Analysis can be issued.' : null,
            ]);

            if ($failed) {
                $bad = $sample->results()->where('outcome', 'fail')->get()->map(fn ($x) => $x->displayName() . ' ' . $this->num($x->value) . ' (spec ' . $x->specText() . ')')->implode('; ');
                $this->events->writeEvent((int) $sample->tenant_id, [
                    'production_order_id' => $sample->production_order_id,
                    'production_batch_id' => $sample->production_batch_id,
                    'event_type' => 'QC Out Of Spec',
                    'title' => "QC alert: sample {$sample->sample_number} out of specification",
                    'description' => "Sample {$sample->sample_number} ({$sample->product?->name}" . ($sample->batch ? ", batch {$sample->batch->batch_number}" : '') . "): {$bad}.",
                    'severity' => 'warning',
                    'event_source' => 'LabQcService',
                    'triggered_by' => $userId,
                ]);
            }

            return $sample->fresh(['results', 'product', 'batch']);
        });
    }

    /**
     * The weighted average of a parameter over the parent batches of a merged (composite) batch, by quantity, from each parent's latest
     * resulted sample. Null when the batch has no parents or a parent has no result for it.
     */
    public function weightedAverageFromParents(ProductionBatch $batch, int $parameterId, ?string $label = null): ?float
    {
        $links = ProductionBatchGenealogy::where('tenant_id', $batch->tenant_id)->where('child_batch_id', $batch->id)->where('type', 'merge')->get();
        if ($links->isEmpty()) {
            return null;
        }
        $sum = $weight = 0.0;
        foreach ($links as $link) {
            $row = ProductionLabSampleResult::whereHas('sample', fn ($q) => $q->where('production_batch_id', $link->parent_batch_id)->where('status', 'resulted'))
                ->where('parameter_id', $parameterId)->when($label, fn ($q) => $q->where('label', $label))->orderByDesc('id')->first();
            if (!$row) {
                return null;
            }
            $sum += (float) $link->quantity * (float) $row->value;
            $weight += (float) $link->quantity;
        }

        return $weight > 0 ? round($sum / $weight, 4) : null;
    }

    // ───────────────────────────── Certificate of Analysis ─────────────────────────────

    /** Release the CoA of a passed release sample: number CoA-yymm-nnn, signed by the user, batch(es) moved from quarantine to released. */
    public function issueCoa(ProductionLabSample $sample, ?int $userId = null): ProductionCoa
    {
        if ($sample->sample_type !== ProductionLabSample::TYPE_RELEASE) {
            throw new InvalidArgumentException('A Certificate of Analysis is issued for a release sample.');
        }
        if ($sample->status !== 'resulted' || $sample->result !== 'passed') {
            throw new InvalidArgumentException('The sample has no passing result, a Certificate of Analysis cannot be issued.');
        }
        if ($sample->coa()->exists()) {
            throw new InvalidArgumentException('The Certificate of Analysis of this sample is already issued.');
        }
        $batch = $sample->batch;
        if (!$batch) {
            throw new InvalidArgumentException('The sample has no batch.');
        }

        return DB::transaction(function () use ($sample, $batch, $userId) {
            $now = now();
            $prefix = 'CoA-' . $now->format('ym') . '-';
            $count = ProductionCoa::where('tenant_id', $sample->tenant_id)->where('coa_number', 'like', $prefix . '%')->count();

            $coa = ProductionCoa::create([
                'tenant_id' => $sample->tenant_id,
                'coa_number' => $prefix . str_pad((string) ($count + 1), 3, '0', STR_PAD_LEFT),
                'sample_id' => $sample->id,
                'product_id' => $sample->product_id,
                'production_batch_id' => $batch->id,
                'batch_number' => $batch->batch_number,
                'lines' => $sample->results->map(fn ($r) => [
                    'parameter' => $r->displayName(), 'value' => (float) $r->value, 'spec' => $r->specText(), 'outcome' => $r->outcome === 'pass' ? 'Pass' : 'Fail',
                    'calculated' => (bool) $r->calculated,
                ])->all(),
                'status' => 'released',
                'released_at' => $now,
                'signed_by' => $userId,
                'retain_until' => $sample->retain_until,
            ]);

            $released = $this->releaseBatchTree($batch);
            $sample->update(['disposition' => 'Released', 'action' => null]);

            $this->events->writeEvent((int) $sample->tenant_id, [
                'production_order_id' => $sample->production_order_id,
                'production_batch_id' => $batch->id,
                'event_type' => 'CoA Released',
                'title' => "{$coa->coa_number} released",
                'description' => "Certificate of Analysis {$coa->coa_number} released for batch {$batch->batch_number}; stock moved from quarantine to released (" . implode(', ', $released) . ').',
                'severity' => 'success',
                'event_source' => 'LabQcService',
                'triggered_by' => $userId,
            ]);

            return $coa;
        });
    }

    // ───────────────────────────── reads ─────────────────────────────

    public function planFor(int $tenantId, int $productId): ?ProductionQualityPlan
    {
        return ProductionQualityPlan::with('parameters')->where('tenant_id', $tenantId)->where('product_id', $productId)->get()->first(fn ($p) => $p->isApproved());
    }

    /** Instruments of the laboratory (machines of type laboratory) with their calibration status. */
    public function instruments(int $tenantId): Collection
    {
        return Machine::where('tenant_id', $tenantId)->where('machine_type', 'like', 'Laboratory%')->orderBy('code')->get()
            ->each(function (Machine $m) {
                $m->calibration_overdue = $m->next_maintenance_due_date && $m->next_maintenance_due_date->lt(today());
            });
    }

    public function isRange(string $parameterName): bool
    {
        return stripos($parameterName, 'range') !== false;
    }

    // ───────────────────────────── helpers ─────────────────────────────

    /** Block result entry when the sample's instrument is overdue for calibration (PDF 6.4: "result entry must block once overdue"). */
    private function assertInstrumentCalibrated(ProductionLabSample $sample): void
    {
        $machine = $sample->machine_id ? Machine::find($sample->machine_id) : null;
        if ($machine && $machine->next_maintenance_due_date && $machine->next_maintenance_due_date->lt(today())) {
            throw new InvalidArgumentException("{$machine->name} ({$machine->code}) calibration was due on {$machine->next_maintenance_due_date->toDateString()}. Result entry is blocked until it is calibrated.");
        }
    }

    /** Release the batch and every batch it was merged from; returns the batch numbers. */
    private function releaseBatchTree(ProductionBatch $batch): array
    {
        $numbers = [];
        if (BatchReleaseService::releaseByNumber((int) $batch->tenant_id, (int) $batch->product_id, $batch->batch_number) > 0) {
            $numbers[] = $batch->batch_number;
        }
        $parents = ProductionBatchGenealogy::where('tenant_id', $batch->tenant_id)->where('child_batch_id', $batch->id)->pluck('parent_batch_id');
        foreach (ProductionBatch::whereIn('id', $parents)->get() as $parent) {
            $numbers = array_merge($numbers, $this->releaseBatchTree($parent));
        }

        return $numbers;
    }

    private function tankOfBatch(ProductionBatch $batch): ?int
    {
        $tank = ProductionJointShiftOutput::where('tenant_id', $batch->tenant_id)->where('production_batch_id', $batch->id)->value('tank_id');
        if ($tank) {
            return (int) $tank;
        }
        $parents = ProductionBatchGenealogy::where('tenant_id', $batch->tenant_id)->where('child_batch_id', $batch->id)->pluck('parent_batch_id');

        return $parents->isEmpty() ? null : (ProductionJointShiftOutput::where('tenant_id', $batch->tenant_id)->whereIn('production_batch_id', $parents)->value('tank_id') ?: null);
    }

    private function num($v): string
    {
        return rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.') ?: '0';
    }
}

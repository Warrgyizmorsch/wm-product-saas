<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionCapa;
use App\Domains\Production\Models\ProductionNcr;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * 3-stage CAPA lifecycle:
 *  1. open   — raised from an NCR (1 CAPA per NCR; compulsory for manual NCRs, optional for QC-failed NCRs)
 *  2. filled — 5 Whys + corrective and/or preventive action locked (immutable even before sign-off)
 *  3. closed — signed by deciding authority; manual NCRs record their disposition outcome here (QC-failed NCRs cannot re-decide)
 */
class CapaService
{
    public function __construct(
        private readonly ProductionEventService $eventService
    ) {}

    /** Stage 1: Raise an open CAPA immediately for an NCR (no 5 Whys required yet). */
    public function raiseCapa(int $tenantId, int $ncrId, ?int $userId = null): ProductionCapa
    {
        return DB::transaction(function () use ($tenantId, $ncrId, $userId) {
            $ncr = ProductionNcr::where('tenant_id', $tenantId)->lockForUpdate()->find($ncrId);
            if (!$ncr) {
                throw new InvalidArgumentException('A CAPA is raised from an NCR — open the NCR and use "Raise CAPA".');
            }
            if ($existing = ProductionCapa::where('tenant_id', $tenantId)->where('ncr_id', $ncr->id)->first()) {
                return $existing;
            }

            $capa = ProductionCapa::create([
                'tenant_id'   => $tenantId,
                'capa_number' => 'CAPA-' . strtoupper(uniqid()),
                'ncr_id'      => $ncr->id,
                'raised_by'   => $userId ?? auth()->id(),
                'status'      => ProductionCapa::STATUS_OPEN,
            ]);

            $this->eventService->writeEvent($tenantId, [
                'production_order_id' => $ncr->production_order_id,
                'event_type'   => 'CAPA Created',
                'title'        => 'CAPA raised',
                'description'  => "CAPA {$capa->capa_number} raised (Open) for NCR {$ncr->ncr_number}.",
                'severity'     => 'warning',
                'event_source' => 'CapaService',
            ]);

            return $capa;
        });
    }

    /** Stage 2: Fill 5 Whys and actions, then lock the CAPA so details cannot be edited. */
    public function fillCapa(int $capaId, int $userId, array $data, ?int $tenantId = null): ProductionCapa
    {
        return DB::transaction(function () use ($capaId, $userId, $data, $tenantId) {
            $capa = ProductionCapa::query()
                ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
                ->lockForUpdate()
                ->findOrFail($capaId);

            if (!$capa->isOpen()) {
                throw new InvalidArgumentException('CAPA details are locked once filled and cannot be edited.');
            }

            $whys = array_values(array_map(fn ($v) => trim((string) $v), (array) ($data['five_whys'] ?? [])));
            $corrective = trim((string) ($data['corrective_action'] ?? '')) ?: null;
            $preventive = trim((string) ($data['preventive_action'] ?? '')) ?: null;
            if (count(array_filter($whys, fn ($v) => $v !== '')) < 5) {
                throw new InvalidArgumentException('Answer all 5 Whys.');
            }
            if ($corrective === null && $preventive === null) {
                throw new InvalidArgumentException('Give a corrective action, a preventive action, or both.');
            }

            $capa->update([
                'status'            => ProductionCapa::STATUS_FILLED,
                'filled_by'         => $userId,
                'filled_at'         => Carbon::now(),
                'rca_analysis_json' => ['five_whys' => $whys],
                'corrective_action' => $corrective,
                'preventive_action' => $preventive,
            ]);

            return $capa->fresh();
        });
    }

    public function createCapa(int $tenantId, array $data): ProductionCapa
    {
        $capa = $this->raiseCapa($tenantId, (int) ($data['ncr_id'] ?? 0), auth()->id());
        if ($capa->isOpen() && !empty($data['five_whys'])) {
            return $this->fillCapa($capa->id, (int) auth()->id(), $data, $tenantId);
        }

        return $capa;
    }

    /** Stage 3: Sign & authorize a filled CAPA. Manual NCRs decide outcome here; QC-failed NCRs cannot re-decide. */
    public function closeCapa(
        int $capaId,
        int $userId,
        ?string $remarks,
        string $signature,
        ?int $tenantId = null,
        ?string $dispositionOutcome = null,
        ?string $dispositionNotes = null
    ): void {
        DB::transaction(function () use ($capaId, $userId, $remarks, $tenantId, $dispositionOutcome, $dispositionNotes) {
            $capa = ProductionCapa::query()
                ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
                ->with('ncr')
                ->lockForUpdate()
                ->findOrFail($capaId);

            if ($capa->isClosed()) {
                return;
            }
            if (!$capa->isFilled()) {
                throw new InvalidArgumentException("CAPA {$capa->capa_number} must be filled (5 Whys and actions) before it can be signed.");
            }
            if (count($capa->fiveWhys()) < 5 || (!trim((string) $capa->corrective_action) && !trim((string) $capa->preventive_action))) {
                throw new InvalidArgumentException("CAPA {$capa->capa_number} needs its 5 Whys and a corrective or preventive action before it can be signed.");
            }

            $isManualNcr = $capa->ncr && $capa->ncr->source === ProductionNcr::SOURCE_MANUAL;
            $outcome = $dispositionOutcome !== null && trim($dispositionOutcome) !== '' ? trim($dispositionOutcome) : null;

            if ($isManualNcr) {
                if (!$outcome || !array_key_exists($outcome, ProductionCapa::OUTCOMES)) {
                    throw new InvalidArgumentException('Select the deciding authority outcome for this manual NCR CAPA.');
                }
            } elseif ($outcome !== null) {
                throw new InvalidArgumentException('Disposition for QC-failed NCRs is decided on the NCR and cannot be decided again on the CAPA.');
            }

            $capa->update([
                'status'               => ProductionCapa::STATUS_CLOSED,
                'effectiveness_review' => ($remarks !== null && trim($remarks) !== '') ? trim($remarks) : null,
                'disposition_outcome'  => $isManualNcr ? $outcome : null,
                'disposition_notes'    => $isManualNcr && $dispositionNotes !== null && trim($dispositionNotes) !== '' ? trim($dispositionNotes) : null,
                'closed_by'            => $userId,
                'closed_at'            => Carbon::now(),
                'esignature_closed'    => hash('sha256', $userId . $capaId . 'closed' . now()->timestamp),
            ]);

            if ($isManualNcr && $capa->ncr && $capa->ncr->status !== 'closed') {
                $capa->ncr->update([
                    'status'    => 'closed',
                    'closed_by' => $userId,
                    'closed_at' => Carbon::now(),
                ]);
            }

            $this->eventService->writeEvent($capa->tenant_id, [
                'production_order_id' => $capa->ncr?->production_order_id,
                'event_type' => 'CAPA Closed',
                'title' => 'CAPA signed & completed',
                'description' => "CAPA {$capa->capa_number} signed and completed.",
                'severity' => 'success',
                'event_source' => 'CapaService',
            ]);
        });
    }
}

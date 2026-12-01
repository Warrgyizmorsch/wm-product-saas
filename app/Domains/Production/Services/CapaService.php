<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionCapa;
use App\Domains\Production\Models\ProductionNcr;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * QU-04 (docs/quality_rework_scrap_map_2026-12-01.md §8): a CAPA is a record raised from an NCR — one per NCR (C-1) —
 * holding the 5 Whys (C-2: no fishbone) and a corrective and/or preventive action. It affects nothing else: what happens
 * to the faulty goods is decided on the NCR. It is closed with the e-signature and optional closing remarks (C-3).
 */
class CapaService
{
    public function __construct(
        private readonly ProductionEventService $eventService
    ) {}

    public function createCapa(int $tenantId, array $data): ProductionCapa
    {
        $ncr = ProductionNcr::where('tenant_id', $tenantId)->find($data['ncr_id'] ?? 0);
        if (!$ncr) {
            throw new InvalidArgumentException('A CAPA is raised from an NCR — open the NCR and use "Raise CAPA".');
        }
        if (ProductionCapa::where('tenant_id', $tenantId)->where('ncr_id', $ncr->id)->exists()) {
            throw new InvalidArgumentException("NCR {$ncr->ncr_number} already has a CAPA.");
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

        $capa = ProductionCapa::create([
            'tenant_id'         => $tenantId,
            'capa_number'       => 'CAPA-' . strtoupper(uniqid()),
            'ncr_id'            => $ncr->id,
            'raised_by'         => auth()->id(),
            'status'            => 'active',
            'rca_analysis_json' => ['five_whys' => $whys],
            'corrective_action' => $corrective,
            'preventive_action' => $preventive,
        ]);

        $this->eventService->writeEvent($tenantId, [
            'production_order_id' => $ncr->production_order_id,
            'event_type'   => 'CAPA Created',
            'title'        => 'CAPA raised',
            'description'  => "CAPA {$capa->capa_number} raised for NCR {$ncr->ncr_number}.",
            'severity'     => 'warning',
            'event_source' => 'CapaService',
        ]);

        return $capa;
    }

    /** C-3: closed with the e-signature (checked by the controller) and optional closing remarks */
    public function closeCapa(int $capaId, int $userId, ?string $remarks, string $signature, ?int $tenantId = null): void
    {
        $capa = ProductionCapa::query()
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->findOrFail($capaId);

        if ($capa->status === 'closed') {
            return;
        }

        // CP-08: nothing is closed without its 5 Whys and an action
        if (count($capa->fiveWhys()) < 5 || (!trim((string) $capa->corrective_action) && !trim((string) $capa->preventive_action))) {
            throw new InvalidArgumentException("CAPA {$capa->capa_number} needs its 5 Whys and a corrective or preventive action before it can be closed.");
        }

        $capa->update([
            'status' => 'closed',
            'effectiveness_review' => ($remarks !== null && trim($remarks) !== '') ? trim($remarks) : null,
            'closed_by' => $userId,
            'closed_at' => Carbon::now(),
            'esignature_closed' => hash('sha256', $userId . $capaId . 'closed' . now()->timestamp),
        ]);

        $this->eventService->writeEvent($capa->tenant_id, [
            'event_type' => 'CAPA Closed',
            'title' => 'CAPA closed',
            'description' => "CAPA {$capa->capa_number} closed.",
            'severity' => 'success',
            'event_source' => 'CapaService',
        ]);
    }
}

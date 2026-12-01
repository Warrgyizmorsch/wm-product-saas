{{--
    QU-05 (docs/quality_rework_scrap_map_2026-12-01.md §8): rejected units are decided only on their NCR page.
    The MES row shows buttons, never a popup:
      - "NCR (N)": the NCR of the failed QC with N units still to decide (several NCRs → the NCR list filtered to this operation)
      - "Rework RWK-… (N)": a rework decided on the NCR and still open (Q-1) → the rework order page
    Expects: $actions = ['ncrs' => [...], 'reworks' => [...]] from NcrDecisionService::forOperations(), $opId.
--}}
@php
    $ncrList = $actions['ncrs'] ?? [];
    $reworkList = $actions['reworks'] ?? [];
    $undecidedTotal = array_sum(array_column($ncrList, 'undecided'));
    $fmtQty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
@endphp
@if(count($ncrList) === 1)
    <a href="{{ route('production.ncrs.show', $ncrList[0]['id']) }}"
        class="btn btn-xs btn-danger text-white fw-bold p-1 px-1.5 fs-10 d-inline-flex align-items-center gap-1 shadow-sm text-nowrap btn-badge-container text-decoration-none"
        title="{{ $ncrList[0]['number'] }}: {{ $fmtQty($undecidedTotal) }} unit(s) to decide — rework, scrap or use as is is decided on the NCR page">
        <i class="feather-alert-triangle fs-11"></i>NCR<span class="btn-badge-count">{{ $fmtQty($undecidedTotal) }}</span>
    </a>
@elseif(count($ncrList) > 1)
    <a href="{{ route('production.ncrs.index', ['operation_id' => $opId]) }}"
        class="btn btn-xs btn-danger text-white fw-bold p-1 px-1.5 fs-10 d-inline-flex align-items-center gap-1 shadow-sm text-nowrap btn-badge-container text-decoration-none"
        title="{{ count($ncrList) }} NCRs with {{ $fmtQty($undecidedTotal) }} unit(s) to decide — opens this operation's NCR list">
        <i class="feather-alert-triangle fs-11"></i>NCRs<span class="btn-badge-count">{{ $fmtQty($undecidedTotal) }}</span>
    </a>
@endif
@foreach($reworkList as $rw)
    <a href="{{ route('production.rework.show', $rw['id']) }}"
        class="btn btn-xs btn-warning text-dark fw-bold p-1 px-1.5 fs-10 d-inline-flex align-items-center gap-1 shadow-sm text-nowrap btn-badge-container text-decoration-none"
        title="Rework order {{ $rw['number'] }} ({{ str_replace('_', ' ', $rw['status']) }}) — opens the rework order page to start / complete it">
        <i class="feather-refresh-cw fs-11"></i>Rework<span class="btn-badge-count">{{ $fmtQty($rw['quantity']) }}</span>
    </a>
@endforeach

{{-- Operation-Wise Routing Header Card --}}
<x-ui.card class="mb-4 bg-soft-light border">
    <div class="row align-items-center g-3">
        <div class="col-md-3 border-end">
            <span class="text-muted fs-11 uppercase font-semibold d-block">Current Operation</span>
            <strong class="text-dark fs-14">{{ $op->operation_number }} — {{ $op->name }}</strong>
        </div>
        <div class="col-md-3 border-end">
            <span class="text-muted fs-11 uppercase font-semibold d-block">Routing Position</span>
            <x-ui.badge variant="info" soft class="fs-12 font-monospace">
                {{ $batchQueue['meta']['is_first_op'] ? 'Initial Operation (Sequence ' . $op->sequence . ')' : 'Successor Operation (Sequence ' . $op->sequence . ')' }}
            </x-ui.badge>
        </div>
        <div class="col-md-3 border-end">
            <span class="text-muted fs-11 uppercase font-semibold d-block">Transfer / Queue Rules</span>
            <span class="text-dark fs-13 font-monospace">
                {{ (float) ($op->transfer_batch_percent ?? $op->routingOperation?->transfer_batch_percent ?? 0) > 0 ? 'Queue Threshold (' . rtrim(rtrim(number_format((float) ($op->transfer_batch_percent ?? $op->routingOperation?->transfer_batch_percent ?? 0), 2, '.', ''), '0'), '.') . '% · ' . qty_format($op->effectiveThresholdQty()) . ' units)' : 'Standard Transfer' }}
            </span>
        </div>
        <div class="col-md-3">
            <span class="text-muted fs-11 uppercase font-semibold d-block">Next Destination</span>
            @if($batchQueue['meta']['next_op'])
                <strong class="text-primary font-monospace fs-13">
                    OP{{ $batchQueue['meta']['next_op']->sequence }} — {{ $batchQueue['meta']['next_op']->name }}
                </strong>
            @else
                <x-ui.badge variant="success" soft class="fs-11">Final Operation (Finished Goods)</x-ui.badge>
            @endif
        </div>
    </div>
</x-ui.card>

<div class="row g-4 mt-1">
    {{-- Active & Operation Queue Column --}}
    <div class="col-lg-8">

        {{-- Section 1: Active / Ready to Process Batches --}}
        <x-ui.card :title="__('production.active_batches') . ' at ' . $op->name" class="mb-4">
            <x-ui.odoo-form-ui type="table" class="align-middle mb-0 w-100">
                <thead>
                    <tr>
                        <th style="width: 22%">{{ __('production.batch_number') }}</th>
                        @if($batchQueue['meta']['is_first_op'])
                            <th style="width: 13%" class="text-end">Planned / Rem</th>
                        @else
                            <th style="width: 13%" class="text-end">In / Rem</th>
                        @endif
                        <th style="width: 26%" class="text-center">Output Metrics</th>
                        <th style="width: 9%" class="text-end">Out</th>
                        <th style="width: 13%" class="text-center">{{ __('production.status') }}</th>
                        <th style="width: 17%" class="text-center">{{ __('production.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($batchQueue['active'] as $item)
                        <tr>
                            <td>
                                <div class="fw-bold text-dark font-monospace text-break">{{ $item['batch']->batch_number }}</div>
                                @if(!$batchQueue['meta']['is_first_op'] && $item['previous_operation'])
                                    <div class="fs-10 text-muted"><i class="feather-corner-down-right me-1"></i>From: {{ $item['previous_operation']->name }}</div>
                                @endif
                            </td>
                            <td class="text-end fs-12">
                                <div class="fw-semibold text-primary" title="Planned / Transferred In">
                                    <span class="fs-10 text-muted me-1">In:</span>{{ number_format($batchQueue['meta']['is_first_op'] ? $item['planned_quantity'] : $item['input_received'], 2) }}
                                </div>
                                <div class="fw-semibold text-danger fs-11" title="Remaining to process">
                                    <span class="fs-10 text-muted me-1">Rem:</span>{{ number_format($item['remaining_to_process'], 2) }}
                                </div>
                            </td>
                            <td class="text-center">
                                <div class="d-flex flex-wrap gap-1 justify-content-center align-items-center">
                                    <span class="badge bg-soft-success text-success font-monospace fs-11 px-1 py-1" title="Processed Good Quantity">
                                        <i class="feather-check me-1"></i>{{ number_format($item['processed_at_operation'], 2) }} Good
                                    </span>
                                    @if(($item['pending_rejected_at_operation'] ?? 0) > 0)
                                        <span class="badge bg-soft-danger text-danger font-monospace fs-11 px-1 py-1" title="Pending Rejected Quantity">
                                            <i class="feather-x me-1"></i>{{ number_format($item['pending_rejected_at_operation'], 2) }} Rej
                                        </span>
                                    @endif
                                    @if(($item['scrap_at_operation'] ?? 0) > 0)
                                        <span class="badge bg-soft-warning text-warning font-monospace fs-11 px-1 py-1" title="Scrapped Quantity">
                                            <i class="feather-trash-2 me-1"></i>{{ number_format($item['scrap_at_operation'], 2) }} Scrap
                                        </span>
                                    @endif
                                </div>
                                @if(($item['rework_completed_at_operation'] ?? 0) > 0)
                                    <div class="fs-10 text-success font-semibold mt-1">
                                        <i class="feather-check-circle me-1"></i>{{ number_format($item['rework_completed_at_operation'], 2) }} Recovered
                                    </div>
                                @endif
                                @if(($item['rework_failed_scrapped_at_operation'] ?? 0) > 0)
                                    <div class="fs-10 text-danger font-semibold mt-1">
                                        <i class="feather-x-circle me-1"></i>{{ number_format($item['rework_failed_scrapped_at_operation'], 2) }} Rework Failed (Scrapped)
                                    </div>
                                @endif
                                @if(($item['pending_rejected_at_operation'] ?? 0) > 0)
                                    <div class="fs-10 text-warning font-semibold mt-1">
                                        <i class="feather-alert-triangle me-1"></i>{{ number_format($item['pending_rejected_at_operation'], 2) }} Pending Rework
                                    </div>
                                @endif
                            </td>
                            <td class="text-end text-muted fs-12 font-monospace">
                                {{ number_format($item['transferred_to_next'], 2) }}
                            </td>
                            <td class="text-center">
                                @php
                                    $badgeVariant = match ($item['display_status']) {
                                        'READY' => 'success',
                                        'PARTIALLY_PROCESSED' => 'primary',
                                        'WAITING_FOR_TRANSFER' => 'warning',
                                        default => 'secondary',
                                    };
                                @endphp
                                <x-ui.badge :variant="$badgeVariant" soft class="fs-10 px-1 py-1">
                                    {{ str_replace('_', ' ', $item['display_status']) }}
                                </x-ui.badge>
                            </td>
                            <td class="text-center">
                                <div class="d-flex gap-1 justify-content-center flex-wrap">
                                    @if($item['can_log_progress'])
                                        <x-ui.button variant="info" class="text-white py-1 px-2 fs-11"
                                            onclick="openLogProgressForBatch({{ $item['batch']->id }}, '{{ $item['batch']->batch_number }}', {{ $item['remaining_to_process'] }})"
                                            title="Log Progress">
                                            <i class="feather-edit-3 me-1"></i>{{ __('production.log') }}</x-ui.button>
                                    @endif

                                    @if($item['can_transfer'])
                                        @php
                                            $wipId = \App\Domains\Production\Models\ProductionWip::where('tenant_id', $op->tenant_id)
                                                ->where('production_order_id', $op->production_order_id)
                                                ->where('production_batch_id', $item['batch']->id)
                                                ->value('id');
                                        @endphp
                                        @if($wipId && $item['next_operation'])
                                            <x-ui.button variant="success" class="py-1 px-2 fs-11"
                                                onclick="openTransferModal({{ $wipId }}, {{ $item['batch']->id }}, '{{ $item['batch']->batch_number }}', {{ $op->routing_operation_id }}, {{ $item['next_operation']->routing_operation_id }}, '{{ $item['next_operation']->name }}', {{ $item['ready_to_transfer'] }})"
                                                title="Transfer WIP">
                                                <i class="feather-send me-1"></i>{{ __('production.transfer') }}</x-ui.button>
                                        @endif
                                    @endif

                                    <x-ui.button variant="light" class="border py-1 px-1 fs-11"
                                        href="{{ route('production.labels.batches.print', $item['batch']->id) }}" target="_blank"
                                        title="Print Label">
                                        <i class="feather-printer"></i>
                                    </x-ui.button>

                                    @if($item['can_split'] && (($op->order?->production_mode ?? 'standard') !== 'standard'))
                                        @php
                                            $splitPayloadsMap = $splitPayloadsMap ?? [];
                                            $splitPayloadsMap[$item['batch']->id] = [
                                                'id'       => $item['batch']->id,
                                                'number'   => $item['batch']->batch_number,
                                                'planned'  => (float) $item['planned_quantity'],
                                                'good'     => (float) $item['processed_at_operation'],
                                                'scrap'    => (float) $item['scrap_at_operation'],
                                                'rework'   => (float) $item['rework_at_operation'],
                                                'rejected' => (float) $item['pending_rejected_at_operation'],
                                                'serials'  => ($op->order?->production_mode ?? 'standard') === 'batch_and_serial'
                                                    ? \App\Domains\Production\Models\ProductionSerialNumber::where('tenant_id', $op->tenant_id)
                                                        ->where('batch_id', $item['batch']->id)
                                                        ->orderBy('id')
                                                        ->get(['id', 'serial_number', 'quantity', 'status'])
                                                        ->map(fn ($s) => [
                                                            'id'     => $s->id,
                                                            'label'  => $s->serial_number . ' (' . (float) ($s->quantity ?: 1) . ' · ' . $s->status . ')',
                                                            'qty'    => (float) ($s->quantity ?: 1),
                                                            'status' => strtolower((string) $s->status),
                                                        ])->values()->all()
                                                    : [],
                                            ];
                                        @endphp
                                        <button type="button" class="btn btn-sm btn-light border py-1 px-1 fs-11"
                                            onclick="openSplitModalById({{ $item['batch']->id }})"
                                            title="Split WIP Batch (creates new WIP- child batches)">
                                            <i class="feather-git-commit"></i>
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center py-4 text-muted">
                                No active batches currently requiring production at this operation.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.odoo-form-ui>
        </x-ui.card>

        {{-- Section 2: Waiting for Transfer Section --}}
        @if(!empty($batchQueue['waiting_transfer']))
            <x-ui.card title="Waiting for Transfer to Next Operation" class="mb-4 border-warning">
                <x-ui.odoo-form-ui type="table" class="align-middle mb-0 w-100">
                    <thead>
                        <tr>
                            <th>{{ __('production.batch_number') }}</th>
                            <th class="text-end">Good Qty</th>
                            <th class="text-end">Transferred</th>
                            <th class="text-end">{{ __('production.ready') }}</th>
                            <th>Destination</th>
                            <th class="text-center">{{ __('production.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($batchQueue['waiting_transfer'] as $item)
                            <tr>
                                <td><strong class="font-monospace text-dark text-break">{{ $item['batch']->batch_number }}</strong></td>
                                <td class="text-end fw-semibold text-success">{{ number_format($item['good_at_operation'], 2) }}</td>
                                <td class="text-end text-muted">{{ number_format($item['transferred_to_next'], 2) }}</td>
                                <td class="text-end fw-bold text-primary">{{ number_format($item['ready_to_transfer'], 2) }}</td>
                                <td>
                                    <x-ui.badge variant="info" soft class="font-monospace fs-11">
                                        {{ $item['next_operation']?->name ?? 'Next Operation' }}
                                    </x-ui.badge>
                                </td>
                                <td class="text-center">
                                    @php
                                        $wipId = \App\Domains\Production\Models\ProductionWip::where('tenant_id', $op->tenant_id)
                                            ->where('production_order_id', $op->production_order_id)
                                            ->where('production_batch_id', $item['batch']->id)
                                            ->value('id');
                                    @endphp
                                    @if($wipId && $item['next_operation'])
                                        <x-ui.button variant="warning" class="py-1 px-3 fs-11"
                                            onclick="openTransferModal({{ $wipId }}, {{ $item['batch']->id }}, '{{ $item['batch']->batch_number }}', {{ $op->routing_operation_id }}, {{ $item['next_operation']->routing_operation_id }}, '{{ $item['next_operation']->name }}', {{ $item['ready_to_transfer'] }})">
                                            <i class="feather-send me-1"></i>{{ __('production.transfer_wip') }}</x-ui.button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-ui.odoo-form-ui>
            </x-ui.card>
        @endif

        {{-- Section 3: Blocked / On Hold / Rework --}}
        @if(!empty($batchQueue['blocked']))
            <x-ui.card title="Blocked / Quality Hold / Rework" class="mb-4 border-danger">
                <x-ui.odoo-form-ui type="table" class="align-middle mb-0 w-100">
                    <thead>
                        <tr>
                            <th>{{ __('production.batch_number') }}</th>
                            <th class="text-end">Scrap</th>
                            <th class="text-end">Rework</th>
                            <th>Status / Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($batchQueue['blocked'] as $item)
                            <tr>
                                <td><strong class="font-monospace text-dark text-break">{{ $item['batch']->batch_number }}</strong></td>
                                <td class="text-end text-danger fw-semibold">{{ number_format($item['scrap_at_operation'], 2) }}</td>
                                <td class="text-end text-warning fw-semibold">{{ number_format($item['rework_at_operation'], 2) }}</td>
                                <td>
                                    <x-ui.badge variant="danger" soft class="fs-11">{{ $item['display_status'] }}</x-ui.badge>
                                    <span class="text-muted fs-11 ms-2">Quality intervention required</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-ui.odoo-form-ui>
            </x-ui.card>
        @endif

        {{-- Section 4: Waiting for Predecessor Output --}}
        @if(!$batchQueue['meta']['is_first_op'] && !empty($batchQueue['waiting_input']))
            <x-ui.alert variant="secondary" icon="feather-clock" class="mb-4">
                <strong class="text-dark">Waiting for Predecessor Output:</strong>
                <span class="text-muted fs-13">
                    {{ count($batchQueue['waiting_input']) }} batch(es) are currently processing at
                    <strong class="text-dark">{{ $batchQueue['meta']['previous_op']?->name ?? 'predecessor operation' }}</strong>
                    and have not yet transferred WIP into this operation.
                </span>
            </x-ui.alert>
        @endif

        {{-- Section 5: Completed at This Operation History (Collapsible) --}}
        @if(!empty($batchQueue['completed']))
            <div class="accordion mb-4" id="completedBatchesAccordion">
                <div class="accordion-item border rounded">
                    <h2 class="accordion-header" id="headingCompleted">
                        <button class="accordion-button collapsed bg-light text-dark fw-bold" type="button" data-bs-toggle="collapse" data-bs-target="#collapseCompleted" aria-expanded="false" aria-controls="collapseCompleted">
                            <i class="feather-check-circle text-success me-2"></i>
                            Completed at this Operation ({{ count($batchQueue['completed']) }} Batches)
                        </button>
                    </h2>
                    <div id="collapseCompleted" class="accordion-collapse collapse" aria-labelledby="headingCompleted" data-bs-parent="#completedBatchesAccordion">
                        <div class="accordion-body p-0">
                            <x-ui.odoo-form-ui type="table" class="mb-0 align-middle w-100">
                                <thead>
                                    <tr>
                                        <th style="width: 22%">{{ __('production.batch_number') }}</th>
                                        <th style="width: 15%" class="text-end">Good Qty</th>
                                        <th style="width: 26%" class="text-center">Defects & Scrap</th>
                                        <th style="width: 12%" class="text-end">Out</th>
                                        <th style="width: 15%">Destination</th>
                                        <th style="width: 10%" class="text-center">{{ __('production.status') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($batchQueue['completed'] as $item)
                                        <tr>
                                            <td><strong class="font-monospace text-dark text-break">{{ $item['batch']->batch_number }}</strong></td>
                                            <td class="text-end fw-semibold text-success">{{ number_format($item['processed_at_operation'], 2) }}</td>
                                            <td class="text-center">
                                                <div class="d-flex flex-wrap gap-1 justify-content-center align-items-center">
                                                    @if(($item['pending_rejected_at_operation'] ?? 0) > 0)
                                                        <span class="badge bg-soft-danger text-danger font-monospace fs-11 px-1 py-1" title="Pending Rejected Quantity">
                                                            <i class="feather-x me-1"></i>{{ number_format($item['pending_rejected_at_operation'], 2) }} Rej
                                                        </span>
                                                    @endif
                                                    @if(($item['scrap_at_operation'] ?? 0) > 0)
                                                        <span class="badge bg-soft-warning text-warning font-monospace fs-11 px-1 py-1" title="Scrapped Quantity">
                                                            <i class="feather-trash-2 me-1"></i>{{ number_format($item['scrap_at_operation'], 2) }} Scrap
                                                        </span>
                                                    @endif
                                                    @if(($item['pending_rejected_at_operation'] ?? 0) == 0 && ($item['scrap_at_operation'] ?? 0) == 0)
                                                        <span class="text-muted fs-11">—</span>
                                                    @endif
                                                </div>
                                                @if(($item['rework_completed_at_operation'] ?? 0) > 0)
                                                    <div class="fs-10 text-success font-semibold mt-1">
                                                        <i class="feather-check-circle me-1"></i>{{ number_format($item['rework_completed_at_operation'], 2) }} Recovered
                                                    </div>
                                                @endif
                                                @if(($item['rework_failed_scrapped_at_operation'] ?? 0) > 0)
                                                    <div class="fs-10 text-danger font-semibold mt-1">
                                                        <i class="feather-x-circle me-1"></i>{{ number_format($item['rework_failed_scrapped_at_operation'], 2) }} Rework Failed (Scrapped)
                                                    </div>
                                                @endif
                                                @if(($item['pending_rejected_at_operation'] ?? 0) > 0)
                                                    <div class="fs-10 text-warning font-semibold mt-1">
                                                        <i class="feather-alert-triangle me-1"></i>{{ number_format($item['pending_rejected_at_operation'], 2) }} Pending Rework
                                                    </div>
                                                @endif
                                            </td>
                                            <td class="text-end text-dark font-monospace">{{ number_format($item['transferred_to_next'], 2) }}</td>
                                            <td>
                                                <x-ui.badge variant="info" soft class="font-monospace fs-11">
                                                    {{ $item['next_operation']?->name ?? 'Finished Goods Receipt' }}
                                                </x-ui.badge>
                                            </td>
                                            <td class="text-center">
                                                <x-ui.badge variant="success" soft class="fs-10">COMPLETED</x-ui.badge>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </x-ui.odoo-form-ui>
                        </div>
                    </div>
                </div>
            </div>
        @endif

    </div>

    {{-- Merge & Info Column (manual batch creation removed) --}}
    <div class="col-lg-4">
        <x-ui.card class="mb-4 bg-light border">
            <div class="fs-12 text-muted">
                <i class="feather-info text-primary me-1"></i>
                WIP batches are <strong>auto-created</strong> when an operation starts (1 batch per operation). Expiry dates apply only at <strong>Finished Goods Receipt</strong>. Use <strong>Split</strong> (<i class="feather-git-commit"></i>) or <strong>Merge</strong> below to reorganize batches inside <strong>{{ $op->operation_number }}</strong>.
            </div>
        </x-ui.card>

        {{-- Shortcut to Swap Serials (also available on Serials tab) --}}
        @if(($op->order?->production_mode ?? 'standard') === 'batch_and_serial' && count($batches) >= 2)
            <x-ui.card class="mb-4 border">
                <div class="d-flex justify-content-between align-items-center gap-2">
                    <div>
                        <div class="fw-bold text-dark fs-13"><i class="feather-repeat text-warning me-1"></i>Swap Serials Between Batches</div>
                        <div class="fs-11 text-muted">Move matching serials between active batches with full audit history.</div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-warning text-nowrap" onclick="goToSerialSwapCard()">
                        Open Swap
                    </button>
                </div>
            </x-ui.card>
        @endif

        {{-- Merge Batches (Select2 + Add + Chips) --}}
        @if(count($batches) >= 2 && (($op->order?->production_mode ?? 'standard') !== 'standard'))
            @php
                $mergeMetaMap = [];
                foreach ($batchQueue['active'] as $qItem) {
                    $mergeMetaMap[$qItem['batch']->id] = [
                        'id'       => $qItem['batch']->id,
                        'number'   => $qItem['batch']->batch_number,
                        'planned'  => (float) $qItem['planned_quantity'],
                        'good'     => (float) $qItem['processed_at_operation'],
                        'scrap'    => (float) $qItem['scrap_at_operation'],
                        'rework'   => (float) $qItem['rework_at_operation'],
                        'rejected' => (float) $qItem['pending_rejected_at_operation'],
                    ];
                }
                foreach ($batchQueue['completed'] ?? [] as $qItem) {
                    $mergeMetaMap[$qItem['batch']->id] = [
                        'id'       => $qItem['batch']->id,
                        'number'   => $qItem['batch']->batch_number,
                        'planned'  => (float) $qItem['planned_quantity'],
                        'good'     => (float) $qItem['processed_at_operation'],
                        'scrap'    => (float) $qItem['scrap_at_operation'],
                        'rework'   => (float) $qItem['rework_at_operation'],
                        'rejected' => (float) $qItem['pending_rejected_at_operation'],
                    ];
                }
            @endphp
            <x-ui.card :title="__('production.merge_batches')" class="border">
                <form method="POST" action="{{ route('production.mes.batches.merge') }}" id="mergeBatchesForm">
                    @csrf
                    <input type="hidden" name="operation_id" value="{{ $op->id }}">
                    <input type="hidden" name="target_planned_quantity" id="mergeTargetPlannedInput" value="0">

                    <div id="mergeSelectedWrap" class="mb-2">
                        <div class="py-2 px-2.5 bg-light rounded border border-dashed text-muted fs-11" id="mergeEmptyNote">
                            No batches added yet — pick 2 or more below.
                        </div>
                        <div class="d-flex flex-wrap gap-1.5" id="mergeSelectedChips"></div>
                        <div id="mergeHiddenInputs"></div>
                    </div>

                    <div class="row g-2 align-items-center mb-3">
                        <div class="col">
                            <select id="mergeBatchPicker" class="form-select form-select-sm" data-select2-selector="default" data-placeholder="-- Choose WIP Batch --" style="width: 100%;">
                                <option value="">-- Choose WIP Batch --</option>
                                @foreach($batches as $b)
                                    <option value="{{ $b->id }}">{{ $b->batch_number }} (In: {{ number_format($b->planned_quantity, 2) }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-auto">
                            <button type="button" class="btn btn-sm btn-primary fw-semibold px-3" style="height: 36px;" onclick="addMergeBatch()">
                                <i class="feather-plus me-1"></i>Add
                            </button>
                        </div>
                    </div>

                    <div class="p-2.5 bg-light rounded border fs-11 mb-3" id="mergeSummaryBox">
                        <div class="d-flex justify-content-between mb-1"><span class="text-muted">Combined Planned:</span><strong id="mergeSumPlanned" class="font-monospace text-dark">0.00</strong></div>
                        <div class="d-flex justify-content-between mb-1"><span class="text-muted">Combined Good:</span><strong id="mergeSumGood" class="font-monospace text-success">0.00</strong></div>
                        <div class="d-flex justify-content-between"><span class="text-muted">Scrap / Rework / Rej:</span><strong id="mergeSumDefects" class="font-monospace text-danger">0.00 / 0.00 / 0.00</strong></div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-muted">{{ __('production.remarks') }}</label>
                        <input type="text" name="remarks" class="form-control form-control-sm" placeholder="Optional merge remarks...">
                    </div>

                    <button type="submit" class="btn btn-warning w-100 py-2 fw-semibold" id="mergeSubmitBtn" disabled>
                        <i class="feather-git-merge me-1"></i>{{ __('production.merge_selected_batches') }}
                    </button>
                </form>
            </x-ui.card>
            <script>
                window.__mergeBatchMeta = @json($mergeMetaMap);
                window.__mergeSelectedIds = [];

                function initMergeBatchPicker() {
                    const $sel = $('#mergeBatchPicker');
                    if (!$sel.length || typeof $.fn.select2 !== 'function') return;
                    if ($sel.hasClass('select2-hidden-accessible')) $sel.select2('destroy');
                    $sel.select2({
                        theme: 'bootstrap-5',
                        width: '100%',
                        placeholder: '-- Choose WIP Batch --',
                        allowClear: false,
                        closeOnSelect: true,
                    });
                }

                function addMergeBatch() {
                    const $sel = $('#mergeBatchPicker');
                    const id = parseInt($sel.val(), 10);
                    if (!id || window.__mergeSelectedIds.includes(id)) return;
                    window.__mergeSelectedIds.push(id);
                    renderMergeSelection();
                }

                function removeMergeBatch(id) {
                    window.__mergeSelectedIds = window.__mergeSelectedIds.filter(x => x !== id);
                    renderMergeSelection();
                }

                function renderMergeSelection() {
                    const $chips = $('#mergeSelectedChips').empty();
                    const $hidden = $('#mergeHiddenInputs').empty();
                    const ids = window.__mergeSelectedIds;
                    $('#mergeEmptyNote').toggleClass('d-none', ids.length > 0);

                    let sumP = 0, sumG = 0, sumS = 0, sumRw = 0, sumRj = 0;
                    ids.forEach(id => {
                        const m = window.__mergeBatchMeta[id] || { id, number: 'Batch #' + id, planned: 0, good: 0, scrap: 0, rework: 0, rejected: 0 };
                        sumP += m.planned; sumG += m.good; sumS += m.scrap; sumRw += m.rework; sumRj += m.rejected;
                        $chips.append(
                            $('<span>', { class: 'badge bg-white text-dark border d-inline-flex align-items-center gap-1 px-2 py-1 fs-11 font-monospace' })
                                .append($('<span>').text(`${m.number} (${m.planned.toFixed(2)})`))
                                .append($('<button>', { type: 'button', class: 'btn-close btn-close-sm ms-1', style: 'width:0.45rem;height:0.45rem;' }).on('click', () => removeMergeBatch(id)))
                        );
                        $hidden.append($('<input>', { type: 'hidden', name: 'parent_batch_ids[]', value: id }));
                    });

                    $('#mergeTargetPlannedInput').val(sumP.toFixed(4));
                    $('#mergeSumPlanned').text(sumP.toFixed(2));
                    $('#mergeSumGood').text(sumG.toFixed(2));
                    $('#mergeSumDefects').text(`${sumS.toFixed(2)} / ${sumRw.toFixed(2)} / ${sumRj.toFixed(2)}`);
                    $('#mergeSubmitBtn').prop('disabled', ids.length < 2);

                    const $sel = $('#mergeBatchPicker');
                    $sel.find('option').each(function () {
                        const v = parseInt($(this).val(), 10);
                        if (v) $(this).prop('disabled', ids.includes(v));
                    });
                    $sel.val('').trigger('change.select2');
                }

                document.addEventListener('DOMContentLoaded', () => {
                    if (typeof $ !== 'undefined') initMergeBatchPicker();
                });
            </script>
        @endif
    </div>
</div>

{{-- Manual WIP Transfer Modal --}}
<x-ui.modal 
    id="wipTransferModal" 
    title="Transfer WIP to Next Operation" 
    centered="true"
    formAction="#"
    submitText="Execute Transfer"
    closeText="Cancel"
>
    <input type="hidden" name="from_operation_id" id="transferFromOpId">
    <input type="hidden" name="to_operation_id" id="transferToOpId">

    <div class="mb-3 p-3 bg-light rounded text-dark fs-13 border">
        Batch: <strong id="transferBatchNumber" class="font-monospace text-primary"></strong><br>
        Destination: <strong id="transferNextOpName" class="text-dark"></strong><br>
        Ready to Transfer: <strong id="transferAvailableLabel" class="text-success font-monospace"></strong>
    </div>

    <x-ui.odoo-form-ui 
        type="input" 
        label="Transfer Quantity" 
        name="quantity" 
        id="transferQuantityInput" 
        inputType="number" 
        step="0.0001" 
        :required="true" 
    />
    <x-ui.odoo-form-ui 
        type="textarea" 
        label="Remarks" 
        name="remarks" 
        placeholder="Optional transfer comments..." 
        rows="2" 
    />
</x-ui.modal>

{{-- Split WIP Batch Modal (auto-generated WIP- child batches, strict bucket conservation) --}}
<x-ui.modal id="splitBatchModal" title="Split WIP Batch (auto-generated WIP- children)" centered="true" size="xl"
    formAction="{{ route('production.mes.batches.split') }}" submitText="Split Batch" closeText="Cancel">
    <input type="hidden" name="parent_batch_id" id="splitParentId">
    <input type="hidden" name="operation_id" value="{{ $op->id }}">

    <div class="p-3 mb-3 bg-light rounded text-dark fs-12 border">
        <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center">
            <div>Splitting WIP Batch: <strong id="splitBatchName" class="font-monospace text-primary"></strong></div>
            <div class="d-flex flex-wrap gap-2 font-monospace">
                <span class="badge bg-white text-dark border">Planned: <span id="splitParentPlanned">0</span></span>
                <span class="badge bg-soft-success text-success">Good: <span id="splitParentGood">0</span></span>
                <span class="badge bg-soft-warning text-warning">Scrap: <span id="splitParentScrap">0</span></span>
                <span class="badge bg-soft-info text-info">Rework: <span id="splitParentRework">0</span></span>
                <span class="badge bg-soft-danger text-danger">Rej: <span id="splitParentRej">0</span></span>
            </div>
        </div>
        <div class="fs-11 text-muted mt-1">Child names are auto-generated (<code>WIP-...-01</code>, <code>-02</code>). Sum of every column must match the parent batch. Leave serials unselected for automatic FIFO assignment.</div>
    </div>

    <div id="splitChildrenWrap"></div>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-2 border-top pb-1">
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" onclick="addSplitChildRow()">
            <i class="feather-plus me-1"></i>Add Child Batch
        </button>
        <div class="fs-12 font-monospace text-muted" id="splitBalanceHint"></div>
    </div>
</x-ui.modal>

<script>
    function openLogProgressForBatch(batchId, batchNumber, remainingQty) {
        let modalEl = document.getElementById('logProgressModal');
        if (modalEl) {
            let batchSelect = modalEl.querySelector('select[name="production_batch_id"]');
            if (batchSelect) {
                batchSelect.value = batchId;
            }
            let prodInput = modalEl.querySelector('#log_producedInput');
            if (prodInput) {
                prodInput.value = remainingQty > 0 ? remainingQty : 0;
            }
            let modal = new bootstrap.Modal(modalEl);
            modal.show();
        }
    }

    function openTransferModal(wipId, batchId, batchNumber, fromOpId, toOpId, nextOpName, readyQty) {
        let form = document.getElementById('wipTransferModal').querySelector('form');
        if (form) {
            form.action = '{{ url('production/wip') }}/' + wipId + '/transfer';

            let batchInput = form.querySelector('input[name="production_batch_id"]');
            if (!batchInput) {
                batchInput = document.createElement('input');
                batchInput.type = 'hidden';
                batchInput.name = 'production_batch_id';
                form.appendChild(batchInput);
            }
            batchInput.value = batchId;
        }
        document.getElementById('transferFromOpId').value = fromOpId;
        document.getElementById('transferToOpId').value = toOpId;
        document.getElementById('transferBatchNumber').innerText = batchNumber;
        document.getElementById('transferNextOpName').innerText = nextOpName;
        document.getElementById('transferAvailableLabel').innerText = readyQty;
        document.getElementById('transferQuantityInput').value = readyQty;

        let modalEl = document.getElementById('wipTransferModal');
        if (modalEl) {
            let modal = new bootstrap.Modal(modalEl);
            modal.show();
        }
    }

    window.__splitPayloads = @json($splitPayloadsMap ?? []);
    window.__splitState = { payload: null, rows: 0 };

    function openSplitModalById(batchId) {
        const payload = window.__splitPayloads[batchId] || window.__splitPayloads[String(batchId)];
        if (!payload) {
            alert('Unable to load batch details for split.');
            return;
        }
        openSplitModal(payload);
    }

    function goToSerialSwapCard() {
        const tabBtn = document.querySelector('[data-bs-target="#serial-content"], #serial-tab, a[href="#serial-content"]');
        if (tabBtn && typeof bootstrap !== 'undefined') {
            bootstrap.Tab.getOrCreateInstance(tabBtn).show();
        }
        setTimeout(() => {
            const swapCard = document.getElementById('serialSwapForm');
            if (swapCard) swapCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }, 180);
    }

    function refreshSplitNamePreviews() {
        const p = window.__splitState.payload;
        if (!p) return;
        const rows = document.querySelectorAll('#splitChildrenWrap .split-child-row');
        rows.forEach((row, i) => {
            const badge = row.querySelector('.split-preview-name');
            if (badge) {
                const suffix = String(i + 1).padStart(2, '0');
                badge.textContent = `${p.number}-${suffix}`;
            }
        });
    }

    window.__splitSerialPicked = {};

    function openSplitModal(payload) {
        window.__splitState.payload = payload;
        window.__splitState.rows = 0;
        window.__splitSerialPicked = {};

        document.getElementById('splitParentId').value = payload.id;
        document.getElementById('splitBatchName').innerText = payload.number;
        document.getElementById('splitParentPlanned').innerText = Number(payload.planned || 0).toFixed(2);
        document.getElementById('splitParentGood').innerText = Number(payload.good || 0).toFixed(2);
        document.getElementById('splitParentScrap').innerText = Number(payload.scrap || 0).toFixed(2);
        document.getElementById('splitParentRework').innerText = Number(payload.rework || 0).toFixed(2);
        document.getElementById('splitParentRej').innerText = Number(payload.rejected || 0).toFixed(2);

        const wrap = document.getElementById('splitChildrenWrap');
        wrap.innerHTML = '';

        const halfP = Math.round((payload.planned / 2) * 10000) / 10000;
        const restP = Math.round((payload.planned - halfP) * 10000) / 10000;
        addSplitChildRow({ planned: halfP, good: payload.good, scrap: payload.scrap, rework: payload.rework, rejected: payload.rejected });
        addSplitChildRow({ planned: restP, good: 0, scrap: 0, rework: 0, rejected: 0 });
        updateSplitBalanceHint();

        let modalEl = document.getElementById('splitBatchModal');
        if (modalEl) {
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
            setTimeout(refreshAllSplitSerialPickers, 120);
        }
    }

    function addSplitChildRow(defaults = {}) {
        const idx = window.__splitState.rows++;
        window.__splitSerialPicked[idx] = [];
        const payload = window.__splitState.payload || { good: 0, scrap: 0, rework: 0, rejected: 0, serials: [] };
        const hasProgress = (payload.good + payload.scrap + payload.rework + payload.rejected) > 0.0001;
        const wrap = document.getElementById('splitChildrenWrap');

        const serialHtml = (payload.serials && payload.serials.length > 0) ? `
            <div class="mt-2 pt-2 border-top">
                <div class="d-flex justify-content-between align-items-center mb-1.5">
                    <label class="form-label fs-10 fw-bold text-uppercase text-muted mb-0">Pin Specific Serials <span class="fw-normal text-lowercase">(optional — remaining auto-filled via FIFO)</span></label>
                    <span class="badge bg-soft-info text-info fs-10" id="split-serial-badge-${idx}">Auto FIFO</span>
                </div>
                <div class="d-flex flex-wrap gap-1 mb-1.5" id="split-serial-chips-${idx}"></div>
                <div id="split-serial-hidden-${idx}"></div>
                <div id="split-serial-warning-${idx}" class="fs-11 mb-1.5 d-none"></div>
                <div class="row g-2 align-items-center">
                    <div class="col">
                        <select id="split-serial-picker-${idx}" class="form-select form-select-sm split-serial-picker" data-idx="${idx}" style="width: 100%;">
                            <option value="">-- Choose Serial Number --</option>
                        </select>
                    </div>
                    <div class="col-auto">
                        <button type="button" class="btn btn-sm btn-primary fw-semibold px-3" style="height: 36px;" onclick="addSplitSerial(${idx})">
                            <i class="feather-plus me-1"></i>Add
                        </button>
                    </div>
                </div>
            </div>` : '';

        const progressCols = hasProgress ? `
            <div class="col-md col-6"><label class="form-label fs-10 fw-semibold text-success mb-0.5">Good</label><input type="number" step="0.0001" min="0" name="splits[${idx}][good_quantity]" value="${defaults.good ?? 0}" class="form-control form-control-sm split-input" oninput="updateSplitBalanceHint()"></div>
            <div class="col-md col-6"><label class="form-label fs-10 fw-semibold text-warning mb-0.5">Scrap</label><input type="number" step="0.0001" min="0" name="splits[${idx}][scrap_quantity]" value="${defaults.scrap ?? 0}" class="form-control form-control-sm split-input" oninput="updateSplitBalanceHint()"></div>
            <div class="col-md col-6"><label class="form-label fs-10 fw-semibold text-info mb-0.5">Rework</label><input type="number" step="0.0001" min="0" name="splits[${idx}][rework_quantity]" value="${defaults.rework ?? 0}" class="form-control form-control-sm split-input" oninput="updateSplitBalanceHint()"></div>
            <div class="col-md col-6"><label class="form-label fs-10 fw-semibold text-danger mb-0.5">Rejected</label><input type="number" step="0.0001" min="0" name="splits[${idx}][rejected_quantity]" value="${defaults.rejected ?? 0}" class="form-control form-control-sm split-input" oninput="updateSplitBalanceHint()"></div>
        ` : '';

        const row = document.createElement('div');
        row.className = 'border rounded-2 p-3 mb-2.5 bg-light split-child-row shadow-xs';
        row.dataset.idx = idx;
        row.innerHTML = `
            <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                <div class="d-flex align-items-center gap-2">
                    <span class="fw-bold text-dark fs-12">Child Batch</span>
                    <span class="badge bg-soft-primary text-primary font-monospace fs-11 split-preview-name"></span>
                    <span class="text-muted fs-10">(preview — created on save)</span>
                </div>
                <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2 fs-11" title="Remove child batch" onclick="removeSplitChildRow(this)">
                    <i class="feather-trash-2"></i>
                </button>
            </div>
            <div class="row g-2 align-items-end">
                <div class="col-md-${hasProgress ? '2' : '4'} col-6">
                    <label class="form-label fs-10 fw-bold text-primary mb-0.5">Planned Qty *</label>
                    <input type="number" step="0.0001" min="0.0001" name="splits[${idx}][planned_quantity]" value="${defaults.planned ?? ''}" class="form-control form-control-sm fw-semibold split-input" oninput="updateSplitBalanceHint()" required>
                </div>
                ${progressCols}
                <div class="col-md-${hasProgress ? '3' : '8'} col-12">
                    <label class="form-label fs-10 fw-semibold text-muted mb-0.5">Remarks</label>
                    <input type="text" name="splits[${idx}][remarks]" class="form-control form-control-sm" placeholder="Optional...">
                </div>
            </div>
            ${serialHtml}`;
        wrap.appendChild(row);
        refreshSplitNamePreviews();
        refreshAllSplitSerialPickers();
        updateSplitBalanceHint();
    }

    function removeSplitChildRow(btn) {
        const row = btn.closest('.split-child-row');
        if (!row) return;
        const idx = row.dataset.idx;
        delete window.__splitSerialPicked[idx];
        row.remove();
        refreshSplitNamePreviews();
        refreshAllSplitSerialPickers();
        updateSplitBalanceHint();
    }

    function allPickedSplitSerialIds() {
        const set = new Set();
        Object.values(window.__splitSerialPicked || {}).forEach(arr => (arr || []).forEach(id => set.add(id)));
        return set;
    }

    function refreshAllSplitSerialPickers() {
        const payload = window.__splitState.payload;
        if (!payload || !payload.serials || !payload.serials.length) return;
        const usedIds = allPickedSplitSerialIds();
        const $modalContent = $('#splitBatchModal .modal-content');

        document.querySelectorAll('#splitChildrenWrap .split-child-row').forEach(row => {
            const idx = row.dataset.idx;
            const $sel = $(`#split-serial-picker-${idx}`);
            if (!$sel.length) return;

            if ($sel.hasClass('select2-hidden-accessible')) $sel.select2('destroy');
            $sel.empty().append(new Option('-- Choose Serial Number --', '', true, false));
            payload.serials.forEach(s => {
                if (!usedIds.has(s.id)) {
                    $sel.append(new Option(s.label, s.id, false, false));
                }
            });
            if (typeof $.fn.select2 === 'function') {
                $sel.select2({
                    theme: 'bootstrap-5',
                    dropdownParent: $modalContent.length ? $modalContent : $('#splitBatchModal'),
                    width: '100%',
                    placeholder: '-- Choose Serial Number --',
                    allowClear: false,
                    closeOnSelect: true,
                });
            }
            renderSplitSerialChips(idx);
        });
    }

    function addSplitSerial(idx) {
        const id = parseInt($(`#split-serial-picker-${idx}`).val(), 10);
        if (!id) return;
        window.__splitSerialPicked[idx] = window.__splitSerialPicked[idx] || [];
        if (!window.__splitSerialPicked[idx].includes(id)) {
            window.__splitSerialPicked[idx].push(id);
        }
        refreshAllSplitSerialPickers();
    }

    function removeSplitSerial(idx, id) {
        window.__splitSerialPicked[idx] = (window.__splitSerialPicked[idx] || []).filter(x => x !== id);
        refreshAllSplitSerialPickers();
    }

    function renderSplitSerialChips(idx) {
        const payload = window.__splitState.payload || { serials: [] };
        const picked = window.__splitSerialPicked[idx] || [];
        const $chips = $(`#split-serial-chips-${idx}`).empty();
        const $hidden = $(`#split-serial-hidden-${idx}`).empty();
        const $badge = $(`#split-serial-badge-${idx}`);

        if (picked.length === 0) {
            $badge.removeClass('bg-soft-primary text-primary').addClass('bg-soft-info text-info').text('Auto FIFO');
            return;
        }
        $badge.removeClass('bg-soft-info text-info').addClass('bg-soft-primary text-primary').text(`${picked.length} pinned`);
        picked.forEach(id => {
            const s = (payload.serials || []).find(x => x.id === id);
            if (!s) return;
            $chips.append(
                $('<span>', { class: 'badge bg-white text-dark border d-inline-flex align-items-center gap-1 px-2 py-1 fs-11 font-monospace' })
                    .append($('<span>').text(s.label))
                    .append($('<button>', { type: 'button', class: 'btn-close btn-close-sm ms-1', style: 'width:0.45rem;height:0.45rem;' }).on('click', () => removeSplitSerial(idx, id)))
            );
            $hidden.append($('<input>', { type: 'hidden', name: `splits[${idx}][serial_ids][]`, value: id }));
        });
        updateSplitBalanceHint();
    }

    function splitSerialBucket(status) {
        const st = String(status || '').toLowerCase();
        if (st === 'produced' || st === 'qc_pending') return 'good';
        if (st === 'scrapped') return 'scrap';
        if (st === 'rework' || st === 'reworked') return 'rework';
        return 'rem';
    }

    function syncChildBucketsToPinned(idx) {
        const payload = window.__splitState.payload || { serials: [] };
        const picked = (window.__splitSerialPicked[idx] || [])
            .map(id => payload.serials.find(s => s.id === id))
            .filter(Boolean);
        const totals = { good: 0, scrap: 0, rework: 0, rem: 0 };
        picked.forEach(s => { totals[splitSerialBucket(s.status)] += Number(s.qty || 1); });

        const row = document.querySelector(`#splitChildrenWrap .split-child-row[data-idx="${idx}"]`);
        if (!row) return;
        const setMin = (name, val) => {
            const el = row.querySelector(`input[name="splits[${idx}][${name}]"]`);
            if (el && val > (parseFloat(el.value) || 0)) el.value = Math.round(val * 10000) / 10000;
        };
        setMin('good_quantity', totals.good);
        setMin('scrap_quantity', totals.scrap);
        setMin('rework_quantity', totals.rework);
        const val = (name) => parseFloat(row.querySelector(`input[name="splits[${idx}][${name}]"]`)?.value) || 0;
        const minPlannedNeeded = val('good_quantity') + val('scrap_quantity') + Math.max(val('rework_quantity'), val('rejected_quantity')) + totals.rem;
        setMin('planned_quantity', minPlannedNeeded);
        updateSplitBalanceHint();
    }

    function updateSplitBalanceHint() {
        const p = window.__splitState.payload;
        if (!p) return;
        const sumField = (sel) => Array.from(document.querySelectorAll(sel)).reduce((a, el) => a + (parseFloat(el.value) || 0), 0);
        const sP = sumField('input[name$="[planned_quantity]"]');
        const sG = sumField('input[name$="[good_quantity]"]');
        const okP = Math.abs(sP - p.planned) <= 0.0001;
        const okG = (p.good <= 0.0001) || Math.abs(sG - p.good) <= 0.0001;

        let pinWarnings = 0;
        document.querySelectorAll('#splitChildrenWrap .split-child-row').forEach(row => {
            const idx = row.dataset.idx;
            const warnEl = document.getElementById(`split-serial-warning-${idx}`);
            if (!warnEl) return;
            const picked = (window.__splitSerialPicked[idx] || [])
                .map(id => (p.serials || []).find(s => s.id === id))
                .filter(Boolean);
            if (!picked.length) {
                warnEl.classList.add('d-none');
                warnEl.innerHTML = '';
                return;
            }
            const totals = { good: 0, scrap: 0, rework: 0, rem: 0 };
            picked.forEach(s => { totals[splitSerialBucket(s.status)] += Number(s.qty || 1); });

            const val = (name) => parseFloat(row.querySelector(`input[name="splits[${idx}][${name}]"]`)?.value) || 0;
            const cP = val('planned_quantity'), cG = val('good_quantity'), cS = val('scrap_quantity'), cRw = val('rework_quantity'), cRj = val('rejected_quantity');
            const cRem = Math.max(0, cP - cG - cS - Math.max(cRw, cRj));
            const msgs = [];
            if (totals.good > cG + 0.0001) msgs.push(`${totals.good} produced/QC pinned > Good (${cG})`);
            if (totals.scrap > cS + 0.0001) msgs.push(`${totals.scrap} scrapped pinned > Scrap (${cS})`);
            if (totals.rework > Math.max(cRw, cRj) + 0.0001) msgs.push(`${totals.rework} rework pinned > Rework/Rej (${Math.max(cRw, cRj)})`);
            if (totals.rem > cRem + 0.0001) msgs.push(`${totals.rem} planned pinned > Rem (${cRem})`);

            if (msgs.length) {
                pinWarnings++;
                warnEl.classList.remove('d-none');
                warnEl.innerHTML = `<div class="alert alert-warning py-1 px-2 mb-0 d-flex justify-content-between align-items-center gap-2">
                    <span><i class="feather-alert-triangle me-1"></i>${msgs.join(' · ')}</span>
                    <button type="button" class="btn btn-xs btn-warning text-nowrap" onclick="syncChildBucketsToPinned(${idx})">Sync to pinned</button>
                </div>`;
            } else {
                warnEl.classList.add('d-none');
                warnEl.innerHTML = '';
            }
        });

        const hint = document.getElementById('splitBalanceHint');
        if (hint) {
            hint.innerHTML = `Planned: <strong class="${okP ? 'text-success' : 'text-danger'}">${sP.toFixed(2)} / ${Number(p.planned).toFixed(2)}</strong>`
                + (p.good > 0.0001 ? ` · Good: <strong class="${okG ? 'text-success' : 'text-danger'}">${sG.toFixed(2)} / ${Number(p.good).toFixed(2)}</strong>` : '')
                + (pinWarnings > 0 ? ` · <strong class="text-warning">${pinWarnings} serial mismatch(es)</strong>` : '');
        }
    }
</script>
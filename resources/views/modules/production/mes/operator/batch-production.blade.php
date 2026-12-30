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
                                                onclick="openTransferModal({{ $wipId }}, '{{ $item['batch']->batch_number }}', {{ $op->routing_operation_id }}, {{ $item['next_operation']->routing_operation_id }}, '{{ $item['next_operation']->name }}', {{ $item['ready_to_transfer'] }})"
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
                                        <x-ui.button variant="light" class="border py-1 px-1 fs-11"
                                            onclick="openSplitModal({{ $item['batch']->id }}, '{{ $item['batch']->batch_number }}', {{ $item['input_available'] }})"
                                            title="Split WIP Batch (creates new WIP- batches)">
                                            <i class="feather-git-commit"></i>
                                        </x-ui.button>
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

    {{-- Create & Merge Batch Controls Column --}}
    <div class="col-lg-4">
        {{-- Create New Batch (Initial Operation Only) --}}
        @if($batchQueue['meta']['is_first_op'])
            @php
                $targetOpQty = ($op->target_produced_qty > 0) ? (float) $op->target_produced_qty : (float) $order->quantity_ordered;
                $opProductId = $op->source_product_id ?? $order->product_id;
                $sumActivePlanned = \App\Domains\Production\Models\ProductionBatch::where('production_order_id', $order->id)
                    ->where('product_id', $opProductId)
                    ->whereNotIn('status', [\App\Domains\Production\Models\ProductionBatch::STATUS_CANCELLED])
                    ->sum('planned_quantity');
                $unallocatedOrderQty = max(0.0, $targetOpQty - (float) $sumActivePlanned);
            @endphp
            <x-ui.card :title="__('production.create_new_batch')" class="mb-4 border">
                <form method="POST" action="{{ route('production.mes.batches.create') }}">
                    @csrf
                    <input type="hidden" name="production_order_id" value="{{ $order->id }}">
                    <input type="hidden" name="product_id" value="{{ $op->source_product_id ?? $order->product_id }}">

                    <div class="row g-3">
                        <div class="col-12">
                            <x-ui.odoo-form-ui type="input" :label="__('production.planned_qty')" name="planned_quantity"
                                inputType="number" step="0.0001" :value="$unallocatedOrderQty" :required="true" />
                            <div class="fs-12 text-muted mt-1">
                                Unallocated balance: <strong>{{ number_format($unallocatedOrderQty, 2) }}</strong> / {{ number_format($targetOpQty, 2) }}
                            </div>
                        </div>
                        <div class="col-12">
                            <x-ui.odoo-form-ui type="input" :label="__('production.expiry_date')" name="expiry_date"
                                inputType="date" />
                        </div>
                        <div class="col-12 mt-3">
                            <x-ui.button type="submit" variant="primary" icon="feather-plus me-1" class="w-100 py-2">
                                {{ __('production.generate_new_batch') }}
                            </x-ui.button>
                        </div>
                    </div>
                </form>
            </x-ui.card>
        @else
            <x-ui.card class="mb-4 bg-light border">
                <div class="fs-13 text-muted">
                    <i class="feather-info text-primary me-1"></i>
                    New production batches are generated at the <strong>initial operation (OP10)</strong> and flow sequentially into this stage via WIP transfers.
                </div>
            </x-ui.card>
        @endif

        {{-- Merge Batches --}}
        @if(count($batches) >= 2)
            <x-ui.card :title="__('production.merge_batches')" class="border">
                <form method="POST" action="{{ route('production.mes.batches.merge') }}">
                    @csrf
                    <div class="mb-3">
                        <x-ui.odoo-form-ui type="select" :label="__('production.select_batches_to_merge')"
                            name="parent_batch_ids[]" :multiple="true" select2Selector="tag" :required="true"
                            helperText="Select 2 or more batches to merge into a single target batch.">
                            @foreach($batches as $b)
                                <option value="{{ $b->id }}" data-qty="{{ $b->planned_quantity }}">{{ $b->batch_number }} (Qty:
                                    {{ number_format($b->planned_quantity, 2) }})</option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                    </div>
                    <div class="row g-3">
                        <div class="col-12">
                            <x-ui.odoo-form-ui type="input" :label="__('production.target_quantity')"
                                name="target_planned_quantity" id="target_planned_quantity_input" inputType="number"
                                step="0.0001" placeholder="Merged total qty..." :required="true" />
                        </div>
                        <div class="col-12">
                            <x-ui.odoo-form-ui type="input" :label="__('production.remarks')" name="remarks"
                                placeholder="Comments..." />
                        </div>
                        <div class="col-12 mt-3">
                            <x-ui.button type="submit" variant="warning" icon="feather-git-merge me-1" class="w-100 py-2">
                                {{ __('production.merge_selected_batches') }}
                            </x-ui.button>
                        </div>
                    </div>
                </form>
            </x-ui.card>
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

{{-- Split WIP Batch Modal (creates new WIP- child batches — separate from Time Log Split) --}}
<x-ui.modal id="splitBatchModal" title="Split WIP Batch (creates new WIP- batches)" centered="true" size="lg"
    formAction="{{ route('production.mes.batches.split') }}" submitText="Split Batch" closeText="Cancel">
    <input type="hidden" name="parent_batch_id" id="splitParentId">
    <div class="p-3 mb-3 bg-light rounded text-dark fs-13 border">
        Splitting WIP Batch: <strong id="splitBatchName" class="font-monospace text-primary"></strong>
        <span class="ms-3">Available Qty: <strong id="splitTotalLabel" class="text-dark"></strong></span>
        <div class="fs-11 text-muted mt-1">Leave child batch name blank to auto-generate (<code>WIP-...-01</code>, <code>-02</code>). Any custom name gets the <code>WIP-</code> prefix automatically.</div>
    </div>

    <div id="splitsContainer">
        <div class="row g-2 mb-3">
            <div class="col-4">
                <x-ui.odoo-form-ui type="input" label="Child Batch Name 1 (opt.)" name="splits[0][batch_number]"
                    placeholder="Auto: WIP-...-01" />
            </div>
            <div class="col-3">
                <x-ui.odoo-form-ui type="input" label="Child Qty 1" name="splits[0][planned_quantity]"
                    inputType="number" step="0.0001" placeholder="Qty..." :required="true" />
            </div>
            <div class="col-5">
                <x-ui.odoo-form-ui type="input" :label="__('production.remarks')" name="splits[0][remarks]"
                    placeholder="Optional comments..." />
            </div>
        </div>
        <div class="row g-2 mb-2">
            <div class="col-4">
                <x-ui.odoo-form-ui type="input" label="Child Batch Name 2 (opt.)" name="splits[1][batch_number]"
                    placeholder="Auto: WIP-...-02" />
            </div>
            <div class="col-3">
                <x-ui.odoo-form-ui type="input" label="Child Qty 2" name="splits[1][planned_quantity]"
                    inputType="number" step="0.0001" placeholder="Qty..." :required="true" />
            </div>
            <div class="col-5">
                <x-ui.odoo-form-ui type="input" :label="__('production.remarks')" name="splits[1][remarks]"
                    placeholder="Optional comments..." />
            </div>
        </div>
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

    function openSplitModal(id, number, qty) {
        document.getElementById('splitParentId').value = id;
        document.getElementById('splitBatchName').innerText = number;
        document.getElementById('splitTotalLabel').innerText = qty;

        let modalEl = document.getElementById('splitBatchModal');
        if (modalEl) {
            let modal = new bootstrap.Modal(modalEl);
            modal.show();
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        $(document).on('change.select2 change', 'select[name="parent_batch_ids[]"]', function () {
            let totalQty = 0;
            $(this).find('option:selected').each(function () {
                let qty = parseFloat($(this).data('qty')) || 0;
                totalQty += qty;
            });
            let targetInput = document.getElementById('target_planned_quantity_input');
            if (targetInput && totalQty > 0) {
                targetInput.value = totalQty.toFixed(4);
            }
        });
    });
</script>
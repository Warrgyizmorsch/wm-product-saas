@extends('layouts.duralux')

@section('title', 'NCR Details & Disposition | SaaS ERP')
@section('page-title', 'NCR Assessment & Verification')
@section('breadcrumb', 'NCR Details')

@section('page-actions')
    <a href="{{ route('production.ncrs.index') }}" class="btn btn-secondary me-2">
        <i class="feather-arrow-left me-2"></i>{{ __('production.back_to_list') }}</a>
    {{-- QU-04: a CAPA is raised only from an NCR, one per NCR --}}
    @if($ncr->capa)
        <a href="{{ route('production.capas.show', $ncr->capa->id) }}" class="btn btn-outline-primary">
            <i class="feather-shield me-2"></i>View CAPA ({{ $ncr->capa->statusLabel() }})</a>
    @else
        <form method="POST" action="{{ route('production.quality.capas.raise') }}" class="d-inline">
            @csrf
            <input type="hidden" name="ncr_id" value="{{ $ncr->id }}">
            <button type="submit" class="btn btn-outline-primary">
                <i class="feather-shield me-2"></i>Raise CAPA</button>
        </form>
    @endif
@endsection

@section('content')
    @php
        $fmtQty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
        $decisionTypeLabels = ['rework' => 'Rework', 'scrap' => 'Scrap', 'use_as_is' => 'Use As-Is', 'mixed' => 'Mixed'];
    @endphp
    <div class="erp-single-panel bg-white">

        {{-- Detail Header --}}
        <div class="d-flex justify-content-between align-items-center mb-4 pb-3 border-bottom">
            <div>
                <h4 class="fw-bold text-dark mb-1">Non-Conformance Report: {{ $ncr->ncr_number }}</h4>
                <div class="text-muted fs-12 d-flex gap-3 align-items-center">
                    <span>Category: <strong class="text-capitalize text-dark">{{ str_replace('_', ' ', $ncr->category) }}</strong></span>
                    <span>•</span>
                    <span>Decided:
                        @if(isset($decisionTypeLabels[$ncr->disposition_type]))
                            <span class="badge bg-light text-dark border px-2.5 py-0.5 text-uppercase fs-10 fw-bold">{{ $decisionTypeLabels[$ncr->disposition_type] }}</span>
                        @else
                            <span class="badge bg-light text-secondary border border-secondary px-2.5 py-0.5 text-uppercase fs-10 fw-bold">Pending</span>
                        @endif
                    </span>
                </div>
            </div>
            <div>
                <span class="badge bg-soft-danger text-danger px-3 py-1.5 rounded-pill text-uppercase">{{ $ncr->status }}</span>
            </div>
        </div>

        <div class="row g-4 mb-4">
            {{-- Left Column --}}
            <div class="col-md-6 border-end">
                <h5 class="fw-bold text-dark mb-3">Defect Investigation Details</h5>

                {{-- QU-03: where the NCR came from, the QC record, operation and quantity --}}
                <div class="row erp-form-row mb-2">
                    <div class="col-md-4">
                        <span class="fw-semibold text-muted fs-13">Source:</span>
                    </div>
                    <div class="col-md-8">
                        <span class="badge bg-soft-secondary text-dark">{{ $ncr->sourceLabel() }}</span>
                    </div>
                </div>

                <div class="row erp-form-row mb-2">
                    <div class="col-md-4">
                        <span class="fw-semibold text-muted fs-13">QC record:</span>
                    </div>
                    <div class="col-md-8">
                        <span class="text-dark fw-bold fs-13">
                            @if($ncr->inspection)
                                <a href="{{ route('production.inspections.show', $ncr->inspection->id) }}" class="text-primary font-monospace">
                                    {{ $ncr->inspection->inspection_number ?: '#' . $ncr->inspection->id }}
                                </a>
                                <span class="text-muted fw-normal fs-12">({{ $ncr->inspection->stage === 'final' ? 'Final QC' : 'Operation QC' }})</span>
                            @else
                                Not linked to a QC record
                            @endif
                        </span>
                    </div>
                </div>

                <div class="row erp-form-row mb-2">
                    <div class="col-md-4">
                        <span class="fw-semibold text-muted fs-13">Operation:</span>
                    </div>
                    <div class="col-md-8">
                        <span class="text-dark fw-bold fs-13">
                            {{ $ncr->operation ? trim($ncr->operation->operation_number . ' ' . $ncr->operation->name) : ($ncr->source === 'final_qc' ? 'Whole order (final QC)' : '—') }}
                        </span>
                    </div>
                </div>

                <div class="row erp-form-row mb-2">
                    <div class="col-md-4">
                        <span class="fw-semibold text-muted fs-13">Quantity:</span>
                    </div>
                    <div class="col-md-8">
                        <span class="text-dark fw-bold fs-13 font-monospace">{{ $total > 0 ? $fmtQty($total) . ' unit(s)' : '—' }}</span>
                        @if($ncr->source !== 'manual' && $total > 0)
                            <span class="text-muted fs-12 ms-2">({{ $fmtQty($undecided) }} still to decide)</span>
                        @endif
                    </div>
                </div>

                @php
                    $ncrBatchNames = \Illuminate\Support\Facades\DB::table('production_ncr_batches as pncrb')
                        ->join('production_batches as pb', 'pb.id', '=', 'pncrb.batch_id')
                        ->where('pncrb.ncr_id', $ncr->id)
                        ->pluck('pb.batch_number')->all();
                    if (empty($ncrBatchNames) && $ncr->batch_id) {
                        $bn = \App\Domains\Production\Models\ProductionBatch::where('id', $ncr->batch_id)->value('batch_number');
                        if ($bn) $ncrBatchNames[] = $bn;
                    }
                    $ncrSerialNames = \Illuminate\Support\Facades\DB::table('production_ncr_serials as pncrs')
                        ->leftJoin('production_serial_numbers as psn', 'psn.id', '=', 'pncrs.production_serial_number_id')
                        ->leftJoin('serial_numbers as sn', 'sn.id', '=', 'pncrs.inventory_serial_number_id')
                        ->where('pncrs.ncr_id', $ncr->id)
                        ->select('psn.serial_number as wip_sn', 'sn.serial_number as fg_sn')
                        ->get()->map(fn ($r) => $r->fg_sn ?: $r->wip_sn)->filter()->values()->all();
                    if (empty($ncrSerialNames) && $ncr->serial_number_id) {
                        $sn = \App\Domains\Production\Models\ProductionSerialNumber::where('id', $ncr->serial_number_id)->value('serial_number');
                        if ($sn) $ncrSerialNames[] = $sn;
                    }
                @endphp
                @if(!empty($ncrBatchNames) || !empty($ncrSerialNames))
                    <div class="row erp-form-row mb-2">
                        <div class="col-md-4">
                            <span class="fw-semibold text-muted fs-13">Batch / Serial:</span>
                        </div>
                        <div class="col-md-8 font-monospace fs-12">
                            @if(!empty($ncrBatchNames))
                                <span class="badge bg-light text-dark border me-1">Batch: {{ implode(', ', $ncrBatchNames) }}</span>
                            @endif
                            @if(!empty($ncrSerialNames))
                                <span class="badge bg-soft-primary text-primary border">Serial: {{ implode(', ', $ncrSerialNames) }}</span>
                            @endif
                        </div>
                    </div>
                @endif

                <div class="row erp-form-row mb-2">
                    <div class="col-md-4">
                        <span class="fw-semibold text-muted fs-13">Production Order:</span>
                    </div>
                    <div class="col-md-8">
                        <span class="text-dark fw-bold fs-13">
                            @if($ncr->order)
                                <div class="d-flex flex-column">
                                    <a href="{{ route('production.orders.show', $ncr->order->id) }}" class="text-primary fw-bold">
                                        {{ $ncr->order->order_number }}
                                    </a>
                                    @if($ncr->order->product)
                                        <span class="text-muted fs-11 mt-0.5 fw-normal">
                                            Product: <strong>{{ $ncr->order->product->name }}</strong> ({{ $ncr->order->product->sku }})
                                        </span>
                                    @endif
                                </div>
                            @else
                                —
                            @endif
                        </span>
                    </div>
                </div>

                <div class="row erp-form-row mb-2">
                    <div class="col-md-4">
                        <span class="fw-semibold text-muted fs-13">Reported Date:</span>
                    </div>
                    <div class="col-md-8">
                        <span class="text-dark fw-bold fs-13">{{ $ncr->created_at->format('Y-m-d H:i') }}</span>
                    </div>
                </div>

                <div class="mt-4 bg-light p-3 rounded border border-dashed">
                    <span class="fw-semibold text-muted d-block fs-11 text-uppercase mb-2">Detailed Defect Description</span>
                    <p class="mb-0 text-dark fs-13 text-justify">{{ $ncr->description }}</p>
                </div>
            </div>

            {{-- Right Column: QU-05 decisions --}}
            <div class="col-md-6">
                <h5 class="fw-bold text-dark mb-3">Decide the faulty units</h5>

                <div class="card border border-warning shadow-sm">
                    <div class="card-header bg-warning-subtle py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-bold text-warning-emphasis fs-13">Rework, scrap or use as is</span>
                        @if($ncr->source !== 'manual' && $total > 0)
                            <span class="badge bg-white text-dark border font-monospace">{{ $fmtQty($undecided) }} / {{ $fmtQty($total) }} to decide</span>
                        @endif
                    </div>
                    <div class="card-body">
                        @if($ncr->source === 'manual')
                            <div class="alert alert-light border py-2 px-3 mb-0 fs-13">
                                Manual NCR on a completed order: CAPA is compulsory. Fill and sign the linked CAPA
                                @if($ncr->capa)
                                    (<a href="{{ route('production.capas.show', $ncr->capa->id) }}" class="fw-semibold text-primary">{{ $ncr->capa->capa_number }}</a> — {{ $ncr->capa->statusLabel() }})
                                @endif
                                where the deciding authority records the outcome, then close this NCR below.
                            </div>
                        @elseif($canDecide)
                            <form method="POST" action="{{ route('production.quality.ncrs.disposition', $ncr->id) }}" id="ncrDecisionForm">
                                @csrf
                                <div class="row g-2 mb-3">
                                    <div class="col-7">
                                        <label class="form-label text-muted fw-semibold fs-12">Decision</label>
                                        <select id="ncr_decision_select" name="decision" class="form-select form-select-sm" required>
                                            <option value="rework" @selected(old('decision') === 'rework')>Rework</option>
                                            <option value="scrap" @selected(old('decision') === 'scrap')>Scrap</option>
                                            <option value="use_as_is" @selected(old('decision') === 'use_as_is') @disabled($waivers->isEmpty())>
                                                Use as is{{ $waivers->isEmpty() ? ' — needs a valid deviation waiver' : '' }}
                                            </option>
                                        </select>
                                    </div>
                                    <div class="col-5">
                                        <label class="form-label text-muted fw-semibold fs-12">Units</label>
                                        <input type="number" name="quantity" class="form-control form-control-sm font-monospace"
                                            value="{{ old('quantity', $fmtQty($undecided)) }}" min="0.0001" max="{{ $fmtQty($undecided) }}" step="any" required>
                                    </div>
                                </div>

                                {{-- Rework --}}
                                <div id="ncr_rework_fields">
                                    <div class="mb-3">
                                        <label class="form-label text-muted fw-semibold fs-12">Rework type</label>
                                        <select name="rework_type" class="form-select form-select-sm">
                                            @foreach(\App\Domains\Production\Models\ProductionReworkOrder::TYPES as $key => $label)
                                                <option value="{{ $key }}" @selected(old('rework_type', 'minor') === $key)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    @if($isOutsourced)
                                        <div class="mb-3">
                                            <label class="form-label text-muted fw-semibold fs-12">Where</label>
                                            <select name="rework_location" id="ncr_rework_location" class="form-select form-select-sm">
                                                <option value="vendor" @selected(old('rework_location', 'vendor') === 'vendor')>Back to the vendor ({{ $ncr->operation?->vendor?->name ?? 'subcontract vendor' }}) — rework slip</option>
                                                <option value="in_house" @selected(old('rework_location') === 'in_house')>In-house</option>
                                            </select>
                                        </div>
                                    @endif
                                    @php
                                        $defaultBaseResource = old('base_resource');
                                        if (!$defaultBaseResource) {
                                            if ($ncr->operation?->machine_id) {
                                                $defaultBaseResource = 'machine:' . $ncr->operation->machine_id;
                                            } elseif ($ncr->operation?->section_manual_production_id) {
                                                $defaultBaseResource = 'manual:' . $ncr->operation->section_manual_production_id;
                                            }
                                        }
                                    @endphp
                                    <div class="row g-2 mb-3" id="ncr_in_house_fields">
                                        <div class="col-6">
                                            <label class="form-label text-muted fw-semibold fs-12">Workstation</label>
                                            <select name="work_center_id" id="ncr_work_center_select" class="form-select form-select-sm" data-select2-selector="default">
                                                @foreach($workCenters as $wc)
                                                    <option value="{{ $wc->id }}" @selected((int) old('work_center_id', $ncr->operation?->work_center_id) === (int) $wc->id)>{{ $wc->name }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label text-muted fw-semibold fs-12">Base Resource</label>
                                            <select name="base_resource" id="ncr_base_resource_select" class="form-select form-select-sm"
                                                    data-url-template="{{ route('production.quality.ncrs.work-center-resources', ['workCenter' => '__WC__']) }}">
                                                <option value="">— select base resource —</option>
                                                <optgroup label="Machines">
                                                    @foreach($machines as $m)
                                                        <option value="machine:{{ $m->id }}" @selected($defaultBaseResource === 'machine:' . $m->id)>{{ $m->name }}</option>
                                                    @endforeach
                                                </optgroup>
                                                <optgroup label="Manual Batches">
                                                    @foreach($manualBatches as $b)
                                                        <option value="manual:{{ $b->id }}" @selected($defaultBaseResource === 'manual:' . $b->id)>{{ $b->batch_name }}</option>
                                                    @endforeach
                                                </optgroup>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label text-muted fw-semibold fs-12">Instructions</label>
                                        <textarea name="instructions" class="form-control form-control-sm" rows="2" placeholder="What to do to repair the units…">{{ old('instructions') }}</textarea>
                                    </div>
                                </div>

                                {{-- Scrap (2 permanent options: Reduce target qty vs Replenish upstream WIP routes) --}}
                                <div id="ncr_scrap_fields" style="display:none;">
                                    <div class="mb-2">
                                        <label class="form-label text-muted fw-semibold fs-12">Scrap reason</label>
                                        <input type="text" name="reason" class="form-control form-control-sm" value="{{ old('reason') }}" maxlength="500" placeholder="Why these units cannot be repaired…">
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label text-muted fw-semibold fs-12 d-block mb-1">How should the order handle these scrapped units?</label>
                                        <div class="form-check border rounded p-2 mb-2 bg-light">
                                            <input class="form-check-input ms-0 me-2" type="radio" name="scrap_action" id="scrap_action_reduce" value="reduce_qty" @checked(old('scrap_action', 'reduce_qty') === 'reduce_qty')>
                                            <label class="form-check-label fs-12 text-dark" for="scrap_action_reduce">
                                                <strong>Reduce final / downstream qty</strong>
                                                <div class="text-muted fs-11">Keeps original order qty for history, reduces effective target (so downstream ops can complete without deadlock and you see the shortfall to raise a new PO if needed).</div>
                                            </label>
                                        </div>
                                        <div class="form-check border rounded p-2 bg-light">
                                            <input class="form-check-input ms-0 me-2" type="radio" name="scrap_action" id="scrap_action_replenish" value="replenish" @checked(old('scrap_action') === 'replenish')>
                                            <label class="form-check-label fs-12 text-dark" for="scrap_action_replenish">
                                                <strong>Reopen routes to replenish scrapped units</strong>
                                                <div class="text-muted fs-11">Keeps final target unchanged and reopens this op (plus upstream ops whose WIP feeds it). Extra material shows in the Material Request modal under <em>Replenish</em>.</div>
                                            </label>
                                        </div>
                                    </div>
                                </div>

                                {{-- Use as is (QU-06) --}}
                                <div id="ncr_use_as_is_fields" style="display:none;">
                                    <div class="mb-3">
                                        <label class="form-label text-muted fw-semibold fs-12">Deviation waiver
                                            <i class="feather-info text-muted ms-1" data-bs-toggle="tooltip" title="Only finalized waivers within their dates, for a QC plan of this NCR's QC record, are listed."></i></label>
                                        <select name="deviation_id" class="form-select form-select-sm">
                                            @foreach($waivers as $w)
                                                <option value="{{ $w->id }}" @selected((int) old('deviation_id') === (int) $w->id)>
                                                    {{ $w->deviation_number }} · {{ $w->plan?->name }} v{{ $w->plan?->version }} · valid to {{ $w->expiration_date?->format('d M Y') }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>

                                <button type="submit" class="btn btn-warning btn-sm w-100">
                                    <i class="feather-check me-1"></i>Decide these units
                                </button>
                            </form>
                            <script>
                                document.addEventListener('DOMContentLoaded', function () {
                                    const sel = document.getElementById('ncr_decision_select');
                                    const parts = {
                                        rework: document.getElementById('ncr_rework_fields'),
                                        scrap: document.getElementById('ncr_scrap_fields'),
                                        use_as_is: document.getElementById('ncr_use_as_is_fields'),
                                    };
                                    const loc = document.getElementById('ncr_rework_location');
                                    const inHouse = document.getElementById('ncr_in_house_fields');
                                    function toggle() {
                                        Object.entries(parts).forEach(([key, el]) => {
                                            const on = sel.value === key;
                                            el.style.display = on ? '' : 'none';
                                            el.querySelectorAll('input, select, textarea').forEach(f => f.disabled = !on);
                                        });
                                        if (loc && inHouse && sel.value === 'rework') {
                                            const vendor = loc.value === 'vendor';
                                            inHouse.style.display = vendor ? 'none' : '';
                                            inHouse.querySelectorAll('select').forEach(f => f.disabled = vendor);
                                        }
                                    }
                                    sel.addEventListener('change', toggle);
                                    if (loc) loc.addEventListener('change', toggle);
                                    toggle();

                                    // AJAX reload Base Resource (Machines + Manual Batches) when Workstation changes
                                    const wcSel = document.getElementById('ncr_work_center_select');
                                    const resSel = document.getElementById('ncr_base_resource_select');
                                    async function loadBaseResources(wcId) {
                                        if (!wcId || !resSel) return;
                                        const url = resSel.dataset.urlTemplate.replace('__WC__', encodeURIComponent(wcId));
                                        try {
                                            const resp = await fetch(url, { headers: { 'Accept': 'application/json' } });
                                            if (!resp.ok) return;
                                            const data = await resp.json();
                                            resSel.innerHTML = '';
                                            const emptyOpt = new Option('— select base resource —', '');
                                            resSel.appendChild(emptyOpt);

                                            if (Array.isArray(data.machines) && data.machines.length) {
                                                const mg = document.createElement('optgroup');
                                                mg.label = 'Machines';
                                                data.machines.forEach(item => mg.appendChild(new Option(item.label, item.value)));
                                                resSel.appendChild(mg);
                                            }
                                            if (Array.isArray(data.manual_batches) && data.manual_batches.length) {
                                                const bg = document.createElement('optgroup');
                                                bg.label = 'Manual Batches';
                                                data.manual_batches.forEach(item => bg.appendChild(new Option(item.label, item.value)));
                                                resSel.appendChild(bg);
                                            }
                                            if (window.jQuery && window.jQuery(resSel).data('select2')) {
                                                window.jQuery(resSel).trigger('change');
                                            }
                                        } catch (e) {
                                            console.error('Failed to load base resources:', e);
                                        }
                                    }
                                    if (wcSel) {
                                        if (window.jQuery) {
                                            window.jQuery(wcSel).on('change', function () { loadBaseResources(this.value); });
                                        } else {
                                            wcSel.addEventListener('change', function () { loadBaseResources(this.value); });
                                        }
                                    }
                                });
                            </script>
                        @elseif($ncr->status === 'closed')
                            <div class="alert alert-light border py-2 px-3 mb-0 fs-13">Every unit is decided and the NCR is closed.</div>
                        @else
                            <div class="alert alert-info py-2 px-3 mb-0 fs-13">
                                Every unit of this NCR is decided.
                                @if($hasOpenRework)
                                    A rework order is still open — close the NCR after it is completed (or failed: its units come back here).
                                @endif
                            </div>
                        @endif

                        {{-- what was decided, part by part --}}
                        @if($ncr->decisions->isNotEmpty())
                            <div class="mt-3">
                                <span class="fw-semibold text-muted d-block fs-11 text-uppercase mb-2">Decisions</span>
                                <div class="table-responsive">
                                    <table class="table table-sm table-bordered fs-12 mb-0">
                                        <thead class="table-light">
                                            <tr><th>When</th><th>Decision</th><th class="text-end">Units</th><th>Details</th></tr>
                                        </thead>
                                        <tbody>
                                            @foreach($ncr->decisions as $d)
                                                <tr class="{{ $d->status === 'failed' ? 'text-muted' : '' }}">
                                                    <td class="text-nowrap">{{ optional($d->decided_at)->format('d M Y H:i') }}<div class="text-muted fs-11">{{ $d->decider?->name }}</div></td>
                                                    <td>
                                                        {{ $d->label() }}
                                                        @if($d->status === 'failed')
                                                            <span class="badge bg-soft-danger text-danger ms-1" title="The rework failed — its units came back to this NCR">rework failed</span>
                                                        @endif
                                                    </td>
                                                    <td class="text-end font-monospace">{{ $fmtQty($d->quantity) }}</td>
                                                    <td>
                                                        @if($d->reworkOrder)
                                                            <a href="{{ route('production.rework.show', $d->reworkOrder->id) }}" class="fw-bold text-primary">{{ $d->reworkOrder->rework_number }}</a>
                                                            <span class="text-muted">· {{ $d->reworkOrder->typeLabel() }} · {{ $d->reworkOrder->rework_location === 'vendor' ? 'back to the vendor' : 'in-house' }} · {{ str_replace('_', ' ', $d->reworkOrder->status) }}</span>
                                                        @elseif($d->decision === 'scrap')
                                                            {{ $d->reason }}
                                                        @elseif($d->deviation)
                                                            Waiver <span class="font-monospace">{{ $d->deviation->deviation_number }}</span> · {{ $d->deviation->plan?->name }}
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Verification E-Signature Closure (QC-failed NCRs only; manual NCRs are info-only and close via CAPA) --}}
                <div class="mt-4">
                    @if($ncr->source !== 'manual' && $ncr->status === 'disposition' && !$hasOpenRework)
                        <div class="border p-3 rounded bg-light border-success">
                            <h6 class="fw-bold text-success mb-3"><i class="feather-check-circle me-1"></i>Verification & Closure Sign-off</h6>
                            <form method="POST" action="{{ route('production.quality.ncrs.close', $ncr->id) }}">
                                @csrf
                                <div class="mb-3">
                                    <label class="form-label text-muted fs-12 fw-semibold">E-signature (your login password)<i class="feather-info text-muted ms-1" data-bs-toggle="tooltip" title="Your e-signature is your login password."></i></label>
                                    <input type="password" name="esignature" class="form-control form-control-sm" placeholder="Your login password" autocomplete="current-password" required>
                                </div>
                                <button type="submit" class="btn btn-success btn-sm w-100">Verify, Approve, and Close NCR</button>
                            </form>
                        </div>
                    @elseif($ncr->status === 'closed')
                        <div class="alert alert-success d-flex align-items-center mb-0 py-3">
                            <i class="feather-check-circle fs-20 me-3"></i>
                            <div>
                                <strong class="d-block mb-1">{{ $ncr->source === 'manual' ? 'Closed (via CAPA)' : 'Closed and Verified' }}</strong>
                                <span class="fs-12 text-success-800">Closed by User ID: {{ $ncr->closed_by }} at {{ $ncr->closed_at }}</span>
                                @if($ncr->esignature_closed)
                                    <br><span class="font-monospace text-muted fs-10">E-signature ref: {{ $ncr->esignature_closed }}</span>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection

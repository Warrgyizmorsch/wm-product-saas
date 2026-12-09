@extends('layouts.duralux')

@section('title', 'Joint Run ' . $run->run_reference . ' | SaaS ERP')
@section('page-title', 'Joint Production Run ' . $run->run_reference)
@section('breadcrumb', 'Production')

@section('content')
    @php
        $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ',');
        $open = $run->status !== 'completed';
        $unposted = $logs->whereNull('output_posted_at');
        $remaining = max(0, $planned - $charged);
        $badge = ['planned' => 'secondary', 'running' => 'warning', 'completed' => 'success'][$run->status] ?? 'secondary';
    @endphp
    @if(session('success'))<x-ui.toast :auto="true" type="success" title="{{ session('success') }}" />@endif
    @if(session('error'))<x-ui.toast :auto="true" type="error" title="{{ session('error') }}" />@endif
    @if($errors->any())<x-ui.toast :auto="true" type="error" title="{{ $errors->first() }}" />@endif

    <div class="erp-single-panel bg-white">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
            <div>
                <span class="badge bg-soft-{{ $badge }} text-{{ $badge }} me-2">{{ ucfirst($run->status) }}</span>
                <span class="fs-13 text-muted">Order {{ $order->order_number }} · joint BOM {{ $order->bom?->bom_number }} · input {{ $run->inputProduct?->name }}</span>
            </div>
            <div class="d-flex gap-2">
                <a href="{{ route('production.dcs.reconciliation', ['run' => $run->run_reference]) }}" class="btn btn-sm btn-light-brand"><i class="feather-activity me-1"></i>DCS to ERP</a>
                <a href="{{ route('production.joint.index') }}" class="btn btn-sm btn-light">All runs</a>
            </div>
        </div>

        <div class="row g-3 mb-4 fs-13">
            <div class="col-md-3"><div class="border rounded p-2"><div class="text-muted fs-11 text-uppercase fw-bold">Planned input</div><div class="fs-5 fw-bold">{{ $fmt($planned) }} MT</div></div></div>
            <div class="col-md-3"><div class="border rounded p-2"><div class="text-muted fs-11 text-uppercase fw-bold">Charged</div><div class="fs-5 fw-bold">{{ $fmt($charged) }} MT</div><div class="text-muted fs-11">{{ $fmt($remaining) }} MT left</div></div></div>
            <div class="col-md-3"><div class="border rounded p-2"><div class="text-muted fs-11 text-uppercase fw-bold">Made (valued)</div><div class="fs-5 fw-bold">{{ $fmt($order->quantity_produced) }} MT</div><div class="text-muted fs-11">water {{ $fmt($water) }} · loss {{ $fmt($loss) }}</div></div></div>
            <div class="col-md-3"><div class="border rounded p-2"><div class="text-muted fs-11 text-uppercase fw-bold">Abnormal loss</div><div class="fs-5 fw-bold">{{ $run->status === 'completed' ? $fmt($run->abnormal_loss_qty) . ' MT' : '-' }}</div><div class="text-muted fs-11">{{ $run->variance_status === 'none' ? 'no approval needed' : 'approval: ' . $run->variance_status }}</div></div></div>
        </div>

        {{-- 1. Charge a shift --}}
        @if($open)
            <div class="card mb-4"><div class="card-body">
                <h6 class="fw-bold mb-2">1. Charge a shift <span class="text-muted fs-12 fw-normal">(requests the material from the store and issues it from the tank)</span></h6>
                <form method="POST" action="{{ route('production.joint.charge', $order->id) }}" class="row g-2 align-items-end fs-13">
                    @csrf
                    <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Date</label><input type="date" name="shift_date" value="{{ old('shift_date', $nextShift['date']) }}" class="form-control form-control-sm" required></div>
                    <div class="col-md-2">
                        <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Shift</label>
                        <select name="shift_code" class="form-select form-select-sm" required>
                            @foreach($shifts as $s)<option value="{{ $s->code }}" @selected(old('shift_code', $nextShift['code']) === $s->code)>{{ $s->code }} ({{ substr($s->start_time, 0, 5) }}-{{ substr($s->end_time, 0, 5) }})</option>@endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">From tank</label>
                        <select name="tank_id" class="form-select form-select-sm" required>
                            @foreach($feedTanks as $t)<option value="{{ $t->id }}" @selected(old('tank_id') == $t->id)>{{ $t->code }} - {{ $fmt($t->on_hand) }} MT on hand</option>@endforeach
                        </select>
                        @if($feedTanks->isEmpty())<div class="text-danger fs-12">No tank holds the input product.</div>@endif
                    </div>
                    <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Quantity (MT)</label><input type="number" step="0.0001" min="0" name="quantity" value="{{ old('quantity', min(40, $remaining)) }}" class="form-control form-control-sm" required></div>
                    <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" @disabled($remaining <= 0)>Request and issue</button></div>
                </form>
            </div></div>
        @endif

        {{-- 2. Post the output of charged shifts --}}
        @foreach($unposted as $log)
            <div class="card mb-3 border-warning"><div class="card-body">
                <h6 class="fw-bold mb-2">2. Post output - shift {{ $log->shift_code }}, {{ $log->shift_date->format('d M Y') }}
                    <span class="text-muted fs-12 fw-normal">charge {{ $fmt($log->charge_qty) }} MT from {{ $log->tank?->code }} (lot {{ $log->lot_reference ?? '-' }}). Outputs + water + loss must equal the charge; more than the charge + 0.5% is blocked.</span></h6>
                <form method="POST" action="{{ route('production.joint.output', $log->id) }}" class="row g-2 align-items-end fs-13">
                    @csrf
                    @foreach($outputProducts as $p)
                        <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ $p->name }}</label><input type="number" step="0.0001" min="0" name="outputs[{{ $p->id }}]" class="form-control form-control-sm" required></div>
                    @endforeach
                    <div class="col-md-1"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Water</label><input type="number" step="0.0001" min="0" name="water" class="form-control form-control-sm" value="0"></div>
                    <div class="col-md-1"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Loss</label><input type="number" step="0.0001" min="0" name="loss" class="form-control form-control-sm" value="0"></div>
                    <div class="col-md-2"><button class="btn btn-sm btn-primary w-100">Post into tanks</button></div>
                </form>
            </div></div>
        @endforeach

        {{-- Shift log --}}
        <h6 class="fw-bold mt-4 mb-2">Shift log</h6>
        <div class="table-responsive mb-4">
            <table class="table table-hover align-middle fs-13 mb-0">
                <thead class="bg-light text-muted">
                    <tr>
                        <th>Date</th><th>Shift</th><th>Tank / lot</th><th class="text-end">Charge</th>
                        @foreach($outputProducts as $p)<th class="text-end">{{ $p->name }}</th>@endforeach
                        <th class="text-end">Water</th><th class="text-end">Loss</th><th>Output</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $log)
                        <tr>
                            <td>{{ $log->shift_date->format('d M Y') }}</td>
                            <td class="fw-bold">{{ $log->shift_code }}</td>
                            <td>{{ $log->tank?->code }} <span class="text-muted">/ {{ $log->lot_reference ?? '-' }}</span></td>
                            <td class="text-end">{{ $fmt($log->charge_qty) }}</td>
                            @foreach($outputProducts as $p)
                                <td class="text-end">{{ $log->output_posted_at ? $fmt($log->outputs->where('product_id', $p->id)->sum('quantity')) : '-' }}</td>
                            @endforeach
                            <td class="text-end">{{ $log->output_posted_at ? $fmt($log->water_qty) : '-' }}</td>
                            <td class="text-end">{{ $log->output_posted_at ? $fmt($log->loss_qty) : '-' }}</td>
                            <td>@if($log->output_posted_at)<span class="text-success">Posted {{ $log->output_posted_at->format('d M H:i') }}</span>@else<span class="text-warning">Waiting</span>@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ 7 + $outputProducts->count() }}" class="text-center text-muted py-3">No shift charged yet.</td></tr>
                    @endforelse
                </tbody>
                @if($logs->isNotEmpty())
                    <tfoot class="fw-bold bg-light">
                        <tr>
                            <td colspan="3">Total</td><td class="text-end">{{ $fmt($charged) }}</td>
                            @foreach($outputProducts as $p)<td class="text-end">{{ $fmt($logs->flatMap->outputs->where('product_id', $p->id)->sum('quantity')) }}</td>@endforeach
                            <td class="text-end">{{ $fmt($water) }}</td><td class="text-end">{{ $fmt($loss) }}</td><td></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        {{-- Actual against the standard yield --}}
        <h6 class="fw-bold mb-2">Actual against standard yield</h6>
        <div class="table-responsive mb-4">
            <table class="table align-middle fs-13 mb-0">
                <thead class="bg-light text-muted"><tr><th>Product</th><th class="text-end">Std yield %</th><th class="text-end">Std MT (of planned)</th><th class="text-end">Actual MT</th><th class="text-end">Actual %</th><th class="text-end">Variance MT</th></tr></thead>
                <tbody>
                    @foreach($rows as $r)
                        @if($r['product']?->type !== 'normal_loss')
                            <tr>
                                <td>{{ $r['product']?->name }}</td>
                                <td class="text-end">{{ $fmt($r['yield_percentage']) }}</td>
                                <td class="text-end">{{ $fmt($r['standard']) }}</td>
                                <td class="text-end">{{ $fmt($r['actual']) }}</td>
                                <td class="text-end">{{ $fmt($r['actual_percent']) }}</td>
                                <td class="text-end {{ $r['variance'] < 0 ? 'text-danger' : ($r['variance'] > 0 ? 'text-success' : '') }}">{{ $fmt($r['variance']) }}</td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>

        {{-- Lots and recall --}}
        <div class="row g-4 mb-4">
            <div class="col-lg-5">
                <h6 class="fw-bold mb-2">Input lots (genealogy)</h6>
                <table class="table align-middle fs-13 mb-0">
                    <thead class="bg-light text-muted"><tr><th>Lot</th><th>Tank</th><th class="text-end">MT</th><th class="text-end">Share %</th><th class="text-end">Pitch share MT</th></tr></thead>
                    <tbody>
                        @forelse($recall as $l)
                            <tr><td class="fw-bold">{{ $l['lot'] }}</td><td>{{ $l['tank'] }}</td><td class="text-end">{{ $fmt($l['qty']) }}</td><td class="text-end">{{ $fmt($l['percent']) }}</td><td class="text-end">{{ $fmt($l['pitch_qty']) }}</td></tr>
                        @empty
                            <tr><td colspan="5" class="text-muted text-center">No charge yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="text-muted fs-11 mt-1">A recall of one lot reaches its share of every output, pro rata to the input (pitch shown).</div>
            </div>
            <div class="col-lg-7">
                <h6 class="fw-bold mb-2">Batches</h6>
                <table class="table align-middle fs-13 mb-0">
                    <thead class="bg-light text-muted"><tr><th>Batch</th><th>Product</th><th class="text-end">Qty MT</th><th>Status</th><th>Made from</th></tr></thead>
                    <tbody>
                        @forelse($batches as $b)
                            <tr>
                                <td class="fw-bold">{{ $b->batch_number }}</td>
                                <td>{{ $b->product?->name }}</td>
                                <td class="text-end">{{ $fmt($b->actual_quantity) }}</td>
                                <td>{{ ucfirst(str_replace('_', ' ', $b->status)) }}</td>
                                <td class="fs-12">
                                    @foreach($b->parentGenealogies as $g){{ $g->parentBatch?->batch_number }} ({{ $fmt($g->quantity) }}) @endforeach
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-muted text-center">No batch yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Close and variance --}}
        @if($open)
            <div class="card mb-3"><div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div class="fs-13"><span class="fw-bold">3. Close the run</span> <span class="text-muted">every charged shift must be posted. Pitch batches are merged into PT301-COMP, the yield variance is worked out, the materials and the conversion cost of the hours run are booked, and the finished goods are received at cost (when there is an abnormal loss, after it is approved). Needs an approved weekly market price for every product.</span></div>
                <form method="POST" action="{{ route('production.joint.close', $order->id) }}" class="d-flex align-items-end gap-2" onsubmit="return confirm('Close run {{ $run->run_reference }}? The cost of the run is booked to the accounts.');">@csrf
                    <div>
                        <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Hours run</label>
                        <input type="number" step="0.0001" min="0" name="run_hours" value="{{ old('run_hours', $defaultHours) }}" class="form-control form-control-sm" style="width:110px" title="Charged shifts x shift length. Change it if the plant ran fewer hours.">
                    </div>
                    <button class="btn btn-sm btn-success" @disabled($logs->isEmpty() || $unposted->isNotEmpty())>Close run</button>
                </form>
            </div></div>
        @else
            <h6 class="fw-bold mb-2">Yield variance and abnormal loss</h6>
            @php $var = $run->variance ?? []; @endphp
            <table class="table align-middle fs-13 mb-3">
                <thead class="bg-light text-muted"><tr><th>Item</th><th class="text-end">Std yield %</th><th class="text-end">Standard MT (of charged)</th><th class="text-end">Actual MT</th><th class="text-end">Variance MT</th></tr></thead>
                <tbody>
                    @foreach($var['lines'] ?? [] as $l)
                        <tr>
                            <td>{{ $l['name'] }}</td><td class="text-end">{{ $fmt($l['yield_percentage']) }}</td><td class="text-end">{{ $fmt($l['standard']) }}</td><td class="text-end">{{ $fmt($l['actual']) }}</td>
                            <td class="text-end {{ $l['variance'] < 0 ? 'text-danger' : ($l['variance'] > 0 ? 'text-success' : '') }}">{{ $fmt($l['variance']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="border rounded p-3 fs-13 {{ $run->variance_status === 'pending' ? 'border-warning' : '' }}">
                <div class="mb-2"><span class="fw-bold">Abnormal loss:</span> {{ $fmt($run->abnormal_loss_qty) }} MT at {{ $fmt($var['unit_value'] ?? 0) }} per MT = <span class="fw-bold">{{ format_decimal($var['abnormal_loss_value'] ?? 0, 2, ',') }}</span>
                    <span class="text-muted">(normal loss is part of the product cost; only the loss above the standard is abnormal, valued at the average cost per MT of input. Approved: written off to Abnormal process loss. Rejected: it stays in the cost of the products.)</span></div>
                @if($run->variance_status === 'pending')
                    <form method="POST" action="{{ route('production.joint.variance', $order->id) }}" class="row g-2 align-items-end">
                        @csrf
                        <div class="col-md-6"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Reason (needed to reject)</label><input type="text" name="reason" class="form-control form-control-sm"></div>
                        <div class="col-auto"><button name="decision" value="approve" class="btn btn-sm btn-success">Approve</button></div>
                        <div class="col-auto"><button name="decision" value="reject" class="btn btn-sm btn-outline-danger">Reject</button></div>
                    </form>
                @elseif($run->variance_status !== 'none')
                    <div>Decision: <span class="fw-bold">{{ ucfirst($run->variance_status) }}</span> {{ $run->variance_decided_at?->format('d M Y H:i') }} @if($run->variance_reason)- {{ $run->variance_reason }}@endif</div>
                @else
                    <div class="text-success">Within standard, no approval needed.</div>
                @endif
            </div>
        @endif

        {{-- Cost of the run (PDF 7.2, 7.3, J4 to J6) --}}
        @if(!$open && $run->costing_status !== 'none')
            @php
                $money = fn ($v) => format_decimal($v, 2, ',');
                $bd = $run->conversion_breakdown ?? [];
            @endphp
            <h6 class="fw-bold mt-4 mb-2">Cost of the run</h6>
            <div class="row g-3 mb-3 fs-13">
                <div class="col-lg-5">
                    <table class="table align-middle fs-13 mb-0">
                        <tbody>
                            <tr><td>Materials issued (tar and chemicals) <span class="text-muted fs-11">J4</span></td><td class="text-end">{{ $money($run->material_cost) }}</td></tr>
                            @foreach(($bd['elements'] ?? []) as $name => $amount)
                                <tr><td class="ps-4 text-muted">{{ ucfirst($name) }}</td><td class="text-end text-muted">{{ $money($amount) }}</td></tr>
                            @endforeach
                            <tr><td>Conversion cost, {{ $fmt($run->run_hours) }} h at section {{ $bd['section'] ?? '-' }} <span class="text-muted fs-11">J5</span></td><td class="text-end">{{ $money($run->conversion_cost) }}</td></tr>
                            <tr class="fw-bold bg-light"><td>Total cost</td><td class="text-end">{{ $money($run->total_cost) }}</td></tr>
                            <tr><td>Average cost per MT of input ({{ $fmt($charged) }} MT)</td><td class="text-end">{{ format_decimal($run->avg_cost_per_mt, 2, ',') }}</td></tr>
                            <tr><td>Abnormal loss {{ $fmt($run->abnormal_loss_qty) }} MT</td><td class="text-end">{{ $money($run->abnormal_loss_value) }}</td></tr>
                            <tr class="fw-bold"><td>Cost carried by the products <span class="text-muted fs-11">J6</span></td><td class="text-end">{{ $run->costing_status === 'complete' ? $money($allocations->sum('allocated_cost')) : 'waiting for the loss decision' }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="col-lg-7">
                    @if($allocations->isNotEmpty())
                        <div class="fw-bold mb-1">Allocation posted: {{ $methods[$allocations->first()->method] ?? $allocations->first()->method }}</div>
                        <table class="table align-middle fs-13 mb-0">
                            <thead class="bg-light text-muted"><tr><th>Product</th><th class="text-end">MT</th><th class="text-end">Market price</th><th class="text-end">Sales value</th><th class="text-end">Allocated cost</th><th class="text-end">Cost / MT</th></tr></thead>
                            <tbody>
                                @foreach($allocations as $a)
                                    <tr><td>{{ $a->product?->name }}</td><td class="text-end">{{ $fmt($a->quantity) }}</td><td class="text-end">{{ $fmt($a->price) }}</td><td class="text-end">{{ $money($a->sales_value) }}</td><td class="text-end">{{ $money($a->allocated_cost) }}</td><td class="text-end">{{ format_decimal($a->cost_per_mt, 2, ',') }}</td></tr>
                                @endforeach
                            </tbody>
                            <tfoot class="fw-bold bg-light"><tr><td>Total</td><td class="text-end">{{ $fmt($allocations->sum('quantity')) }}</td><td></td><td class="text-end">{{ $money($allocations->sum('sales_value')) }}</td><td class="text-end">{{ $money($allocations->sum('allocated_cost')) }}</td><td></td></tr></tfoot>
                        </table>
                    @else
                        <div class="text-muted">The allocation is posted when the abnormal loss is decided. You can already see how it would come out below.</div>
                    @endif
                </div>
            </div>

            <h6 class="fw-bold mt-3 mb-2">Try another allocation method <span class="text-muted fs-12 fw-normal">(only calculated, nothing is posted)</span></h6>
            <form method="GET" action="{{ route('production.joint.show', $order->id) }}" class="row g-2 align-items-end fs-13 mb-2">
                <div class="col-md-4">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Method</label>
                    <select name="method" class="form-select form-select-sm">
                        @foreach($methods as $key => $label)<option value="{{ $key }}" @selected(request('method', 'sales_value') === $key)>{{ $label }}</option>@endforeach
                    </select>
                </div>
                @foreach($outputProducts as $p)
                    <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1" title="Only used by the net realisable value method: cost still to be spent per MT">{{ $p->name }} further cost/MT</label><input type="number" step="0.01" min="0" name="further[{{ $p->id }}]" value="{{ $previewFurther[$p->id] ?? 0 }}" class="form-control form-control-sm"></div>
                @endforeach
                <div class="col-auto"><button class="btn btn-sm btn-light-brand">Calculate</button></div>
            </form>
            @if($preview)
                <table class="table align-middle fs-13 mb-0">
                    <thead class="bg-light text-muted"><tr><th>Product</th><th class="text-end">MT</th><th class="text-end">Market price</th><th class="text-end">Sales value</th><th class="text-end">Allocated cost</th><th class="text-end">Cost / MT</th></tr></thead>
                    <tbody>
                        @foreach($preview['rows'] as $r)
                            <tr><td>{{ $r['name'] }}</td><td class="text-end">{{ $fmt($r['quantity']) }}</td><td class="text-end">{{ $fmt($r['price']) }}</td><td class="text-end">{{ $money($r['sales_value']) }}</td><td class="text-end">{{ $money($r['allocated_cost']) }}</td><td class="text-end">{{ format_decimal($r['cost_per_mt'], 2, ',') }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot class="fw-bold bg-light"><tr><td>{{ $methods[$preview['method']] }}</td><td class="text-end">{{ $fmt($preview['rows']->sum('quantity')) }}</td><td></td><td class="text-end">{{ $money($preview['rows']->sum('sales_value')) }}</td><td class="text-end">{{ $money($preview['rows']->sum('allocated_cost')) }}</td><td></td></tr></tfoot>
                </table>
            @endif
        @endif
    </div>
@endsection

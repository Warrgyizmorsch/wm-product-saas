{{--
    Joint product runs (tab 2 of MRP & Shortage Analysis).
    One header row per input material (e.g. crude tar) = one run. The arrow opens a drawer with the products that run
    makes together, their demand / stock / production, and the supply of the input material. (i) buttons open the detail.
--}}
@php
    $n = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ','), '0'), '.');
    $money = fn ($v) => number_format((float) $v, 2, '.', ',');
    $info = function (string $target, string $title = 'Click to see how this is worked out') {
        return '<button type="button" class="btn btn-link p-0 ms-1 text-primary align-baseline jp-info" data-bs-toggle="collapse" data-bs-target="#'
            . e($target) . '" aria-expanded="false" title="' . e($title) . '"><i class="feather-info fs-12"></i></button>';
    };
    $groups = $jointPlan['groups'];
    $bomMissing = $jointPlan['bom_missing'];
    $jsum = $jointPlan['summary'];
    $whId = $selectedWarehouseId ?: $defaultWarehouseId;
@endphp

<style>
    .jp-arrow { transition: transform .15s ease; display: inline-block; }
    .jp-toggle[aria-expanded="true"] .jp-arrow { transform: rotate(90deg); }
    .jp-info:hover { text-decoration: none; opacity: .75; }
    .jp-detail { background: #f8f9fb; border: 1px solid #e5e8ee; border-radius: 6px; padding: 10px 12px; margin-top: 6px; }
    .jp-formula li { margin-bottom: 2px; }
</style>

{{-- One empty GET form: the run-size boxes and the store filter point at it with the form="" attribute, so the Create PR forms never nest. --}}
<form id="jpRunForm" method="GET" action="{{ route('inventory.mrp-shortage.index') }}">
    <input type="hidden" name="tab" value="joint">
</form>

<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 pb-2 mb-3 border-bottom">
    <div>
        <span class="fs-10 text-muted text-uppercase fw-bold d-block">Joint product planning</span>
        <h5 class="fw-bold text-dark mb-0">One run, several products</h5>
        <span class="text-muted fs-11">
            Joint products whose BOMs use the same input material are planned together: the run is sized by the product that needs the most input.
            Scope: <strong>all pending Material Requirements ({{ $pendingMrs->count() }})</strong>.
        </span>
    </div>
    <div class="d-flex align-items-center gap-2">
        <label class="form-label fs-11 fw-bold text-muted text-uppercase mb-0 text-nowrap">{{ __('crm.filter_store') }}</label>
        <select class="form-select form-select-sm erp-premium-select bg-white shadow-sm" style="min-width: 220px;" name="warehouse_id" form="jpRunForm" onchange="this.form.submit()">
            <option value="">{{ __('crm.all_warehouses_consolidated') }}</option>
            @foreach($warehouses as $wh)
                <option value="{{ $wh->id }}" {{ $selectedWarehouseId == $wh->id ? 'selected' : '' }}>
                    {{ $wh->name }} {{ $wh->is_default ? '(' . __('crm.default_store') . ')' : '' }}
                </option>
            @endforeach
        </select>
    </div>
</div>

<div class="row g-2 mb-3">
    <div class="col-md-3">
        <div class="py-2 px-3 bg-light rounded border text-center">
            <span class="text-muted fs-10 text-uppercase fw-bold d-block">Joint products in demand</span>
            <h5 class="fw-bold text-dark mb-0">{{ $jsum['products_count'] }}</h5>
        </div>
    </div>
    <div class="col-md-3">
        <div class="py-2 px-3 bg-soft-info rounded border border-info-subtle text-center">
            <span class="text-muted fs-10 text-uppercase fw-bold d-block">Planned runs</span>
            <h5 class="fw-bold text-info mb-0">{{ $jsum['groups_count'] }}</h5>
        </div>
    </div>
    <div class="col-md-3">
        <div class="py-2 px-3 bg-soft-warning rounded border border-warning-subtle text-center">
            <span class="text-muted fs-10 text-uppercase fw-bold d-block">BOM missing</span>
            <h5 class="fw-bold text-warning mb-0">{{ $jsum['bom_missing_count'] }}</h5>
        </div>
    </div>
    <div class="col-md-3">
        <div class="py-2 px-3 bg-soft-success rounded border border-success-subtle text-center">
            <span class="text-muted fs-10 text-uppercase fw-bold d-block">{{ __('crm.est_pr_cost') }}</span>
            <h5 class="fw-bold text-success mb-0">{{ format_currency($jsum['estimated_pr_total_cost']) }}</h5>
        </div>
    </div>
</div>

@if(empty($groups) && empty($bomMissing))
    <div class="card border bg-light shadow-none p-4 rounded text-center my-3">
        <i class="feather-check-circle fs-28 text-muted mb-2 d-block"></i>
        <h6 class="fw-bold text-dark mb-1">No joint product demand</h6>
        <p class="mb-0 text-muted fs-11">No pending sales order line is for an item of type Joint Product, or all of it is already reserved or dispatched.</p>
    </div>
@endif

{{-- ───────────── Planned runs ───────────── --}}
@if(!empty($groups))
    <div class="table-responsive mb-3">
        <table class="table align-middle mb-0 fs-12">
            <thead class="bg-light text-uppercase fs-10 fw-bold text-muted border-bottom">
                <tr>
                    <th style="width: 3%"></th>
                    <th style="width: 23%">Input material (one run)</th>
                    <th class="text-center" style="width: 11%">Needed (highest product)</th>
                    <th class="text-center" style="width: 13%">Run size</th>
                    <th class="text-center" style="width: 9%">In stock</th>
                    <th class="text-center" style="width: 9%">Open POs</th>
                    <th class="text-center" style="width: 9%">Approved PRs</th>
                    <th class="text-center text-danger" style="width: 10%">Net to buy</th>
                    <th class="text-end" style="width: 13%"></th>
                </tr>
            </thead>
            @foreach($groups as $g)
                @php
                    $rm = $g['materials'][0];
                    $drawer = 'jp-drawer-' . $g['key'];
                    $names = collect($g['products'])->pluck('name')->implode(', ');
                    $bindingName = $g['binding_index'] !== null ? $g['products'][$g['binding_index']]['name'] : null;
                @endphp
                <tbody class="border-bottom">
                    <tr>
                        <td class="text-center">
                            <button type="button" class="btn btn-sm btn-light border jp-toggle" data-bs-toggle="collapse" data-bs-target="#{{ $drawer }}" aria-expanded="false" title="Click to show the products, stock and supply of this run">
                                <i class="feather-chevron-right jp-arrow"></i>
                            </button>
                        </td>
                        <td>
                            <div class="fw-bold text-dark">{{ $g['run_material']['name'] }}</div>
                            <div class="text-muted fs-10">SKU <span class="font-monospace">{{ $g['run_material']['sku'] }}</span> · makes: {{ $names }}</div>
                            @if($g['run_below_need'])
                                <div class="text-danger fs-10 fw-semibold"><i class="feather-alert-triangle me-1"></i>Run is below the need: {{ $n($g['need'] - $g['run']) }} {{ $g['run_material']['uom'] }} short</div>
                            @endif
                            @if($g['need'] <= 0)
                                <div class="text-success fs-10 fw-semibold"><i class="feather-check-circle me-1"></i>Demand already covered by stock or production</div>
                            @endif
                        </td>
                        <td class="text-center">
                            <span class="fw-bold font-monospace">{{ $n($g['need']) }}</span> <span class="text-muted fs-10">{{ $g['run_material']['uom'] }}</span>
                            @if($bindingName)
                                <div class="fs-10 text-primary" title="This product needs the most input, so it sets the run size"><i class="feather-flag me-1"></i>{{ $bindingName }}</div>
                            @endif
                            {!! $info($drawer, 'Click to open the drawer and see how the input needed and the net to buy are worked out') !!}
                        </td>
                        <td class="text-center" style="min-width: 150px;">
                            <div class="input-group input-group-sm justify-content-center flex-nowrap">
                                <input type="number" step="1" min="0" inputmode="numeric" name="run_size[{{ $g['key'] }}]" form="jpRunForm"
                                       value="{{ $g['run'] }}" class="form-control text-center fw-bold text-primary shadow-none" style="max-width: 90px;"
                                       title="Whole numbers only. Starts at the highest need rounded up; you may type a smaller or larger run.">
                                <button type="submit" form="jpRunForm" class="btn btn-light border" title="Recalculate with these run sizes"><i class="feather-refresh-cw"></i></button>
                            </div>
                            <div class="fs-10 text-muted mt-1">{{ $g['run_material']['uom'] }} · minimum {{ $n($g['min_run']) }}</div>
                        </td>
                        <td class="text-center font-monospace">{{ $n($rm['stock']['available']) }}</td>
                        <td class="text-center font-monospace">{{ $n($rm['po_open']) }}</td>
                        <td class="text-center font-monospace">
                            {{ $n($rm['pr_approved']) }}
                            @if($rm['pr_draft'] > 0)
                                <div class="fs-10 text-warning" title="Draft requisitions are shown but not subtracted">+{{ $n($rm['pr_draft']) }} draft</div>
                            @endif
                        </td>
                        <td class="text-center fw-bold font-monospace {{ $g['net_to_buy_run_material'] > 0 ? 'text-danger' : 'text-success' }}">
                            {{ $n($g['net_to_buy_run_material']) }}
                        </td>
                        <td class="text-end">
                            @php
                                $buy = array_values(array_filter($g['materials'], fn ($m) => $m['net_to_buy'] > 0));
                            @endphp
                            {{-- Opens the dialog (rendered after the table) where quantity, buffer, rejection and a note are entered. --}}
                            <button type="button" class="btn btn-success btn-sm fw-bold text-nowrap" {{ empty($buy) ? 'disabled' : '' }}
                                    @if(!empty($buy)) data-bs-toggle="modal" data-bs-target="#jpPrModal-{{ $g['key'] }}" @endif
                                    title="{{ empty($buy) ? 'Nothing to buy for this run' : 'Click to enter the quantity, buffer, rejection and a note, then create the purchase requisition' }}">
                                <i class="feather-shopping-cart me-1"></i>{{ __('crm.generate_pr') }}
                            </button>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="9" class="p-0 border-0">
                            <div class="collapse" id="{{ $drawer }}">
                                <div class="p-3 bg-white border-top">

                                    {{-- How it is worked out --}}
                                    <div id="{{ $drawer }}-formula">
                                        <div class="jp-detail mb-3">
                                            <div class="fw-bold fs-11 text-uppercase text-muted mb-1">How this run is worked out</div>
                                            <ol class="jp-formula fs-11 mb-2 ps-3">
                                                <li>Net demand of each product = pending sales order quantity − stock in hand − open production orders.</li>
                                                <li>
                                                    {{ $g['run_material']['name'] }} needed per product = net demand × {{ $g['run_material']['name'] }} per unit (BOM input ÷ BOM base quantity, scrap included):
                                                    <ul class="mb-1">
                                                        @foreach($g['products'] as $p)
                                                            <li class="{{ $p['is_binding'] ? 'fw-bold text-primary' : '' }}">
                                                                {{ $p['name'] }}: {{ $n($p['net']) }} {{ $p['uom'] }} × {{ $n($p['per_unit']) }} = <span class="font-monospace">{{ $n($p['need']) }}</span> {{ $g['run_material']['uom'] }}
                                                                @if($p['is_binding']) <i class="feather-flag ms-1"></i> highest @endif
                                                            </li>
                                                        @endforeach
                                                    </ul>
                                                </li>
                                                <li>One run makes all of them together, so the run must cover the <strong>highest</strong> need ({{ $n($g['need']) }}), not the total. Minimum run = {{ $n($g['need']) }} rounded up = <strong>{{ $n($g['min_run']) }}</strong>.</li>
                                                <li>Run size used: <strong>{{ $n($g['run']) }} {{ $g['run_material']['uom'] }}</strong> @if($g['run_typed']) (typed by you) @else (the minimum) @endif.</li>
                                                @foreach($g['materials'] as $m)
                                                    <li>
                                                        {{ $m['name'] }} to buy: required {{ $n($m['required']) }} − in stock {{ $n($m['stock']['available']) }} − open POs {{ $n($m['po_open']) }} − approved PRs {{ $n($m['pr_approved']) }}
                                                        = <strong class="{{ $m['net_to_buy'] > 0 ? 'text-danger' : 'text-success' }}">{{ $n($m['net_to_buy']) }} {{ $m['uom'] }}</strong>
                                                    </li>
                                                @endforeach
                                            </ol>
                                            <div class="fs-10 text-muted">Draft requisitions are shown but not subtracted. An approved requisition whose purchase order is already approved is not counted twice (the PO counts); a Draft PO does not hide its requisition.</div>
                                        </div>
                                    </div>

                                    {{-- Products of the run --}}
                                    <div class="fw-bold fs-11 text-uppercase text-muted mb-1">Products made by this run</div>
                                    <div class="table-responsive mb-3">
                                        <table class="table table-sm align-middle mb-0 fs-11">
                                            <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                                                <tr>
                                                    <th>Product</th>
                                                    <th class="text-center">Demand</th>
                                                    <th class="text-center">In stock</th>
                                                    <th class="text-center">Being produced</th>
                                                    <th class="text-center text-danger">Net to produce</th>
                                                    <th class="text-center">{{ $g['run_material']['name'] }} per unit</th>
                                                    <th class="text-center">{{ $g['run_material']['name'] }} needed</th>
                                                    <th class="text-center">Output at run</th>
                                                    <th class="text-center">Surplus</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($g['products'] as $p)
                                                    @php $pk = $drawer . '-p' . $p['product_id']; @endphp
                                                    <tr class="{{ $p['is_binding'] ? 'table-primary' : '' }}">
                                                        <td>
                                                            <div class="fw-bold text-dark">{{ $p['name'] }}</div>
                                                            <div class="text-muted fs-10">SKU <span class="font-monospace">{{ $p['sku'] }}</span> · BOM {{ $p['bom_number'] }}</div>
                                                        </td>
                                                        <td class="text-center font-monospace">{{ $n($p['demand']) }} {{ $p['uom'] }} {!! $info($pk . '-d', 'Click to see which sales orders this demand is for') !!}</td>
                                                        <td class="text-center font-monospace">{{ $n($p['from_stock']) }} {!! $info($pk . '-s', 'Click to see how the available quantity is made up and which sales order uses it') !!}</td>
                                                        <td class="text-center font-monospace">{{ $n($p['from_production']) }} {!! $info($pk . '-w', 'Click to see the open production orders making this product') !!}</td>
                                                        <td class="text-center fw-bold font-monospace {{ $p['net'] > 0 ? 'text-danger' : 'text-success' }}">{{ $n($p['net']) }}</td>
                                                        <td class="text-center font-monospace">
                                                            {{ $n($p['per_unit']) }}
                                                            @if($p['uom'] === $g['run_material']['uom'] && $p['yield_pct'] > 0)
                                                                <div class="fs-10 text-muted">yield {{ $n($p['yield_pct']) }}%</div>
                                                            @endif
                                                        </td>
                                                        <td class="text-center fw-bold font-monospace">
                                                            {{ $n($p['need']) }}
                                                            @if($p['is_binding']) <i class="feather-flag text-primary" title="Highest: sets the run size"></i> @endif
                                                        </td>
                                                        <td class="text-center font-monospace">{{ $n($p['output_at_run']) }} {{ $p['uom'] }}</td>
                                                        <td class="text-center font-monospace {{ $p['surplus'] < -0.00005 ? 'text-danger fw-bold' : 'text-success' }}">
                                                            @if($p['surplus'] < -0.00005)
                                                                short {{ $n(abs($p['surplus'])) }}
                                                            @else
                                                                +{{ $n($p['surplus']) }}
                                                            @endif
                                                        </td>
                                                    </tr>
                                                    <tr>
                                                        <td colspan="9" class="p-0 border-0">
                                                            {{-- demand by sales order --}}
                                                            <div class="collapse" id="{{ $pk }}-d">
                                                                <div class="jp-detail mb-2">
                                                                    <div class="fw-bold fs-10 text-uppercase text-muted mb-1">Demand by sales order (oldest first)</div>
                                                                    <table class="table table-sm mb-1 fs-11">
                                                                        <thead class="text-muted fs-10"><tr>
                                                                            <th>Sales order</th><th>Customer</th><th>Date</th>
                                                                            <th class="text-end">Ordered</th><th class="text-end">Reserved</th><th class="text-end">Dispatched / released</th>
                                                                            <th class="text-end">Pending</th><th class="text-end">From stock</th><th class="text-end">From production</th><th class="text-end">Net</th>
                                                                        </tr></thead>
                                                                        <tbody>
                                                                            @foreach($p['lines'] as $l)
                                                                                <tr>
                                                                                    <td class="fw-semibold">{{ $l['so_number'] ?? '—' }} <span class="text-muted fs-10">({{ $l['mr_number'] }})</span></td>
                                                                                    <td>{{ $l['customer'] ?? '—' }}</td>
                                                                                    <td>{{ $l['order_date'] ?? '—' }}</td>
                                                                                    <td class="text-end font-monospace">{{ $n($l['ordered']) }}</td>
                                                                                    <td class="text-end font-monospace">{{ $n($l['reserved']) }}</td>
                                                                                    <td class="text-end font-monospace">{{ $n($l['dispatched']) }}</td>
                                                                                    <td class="text-end font-monospace fw-bold">{{ $n($l['pending']) }}</td>
                                                                                    <td class="text-end font-monospace">{{ $n($l['from_stock']) }}</td>
                                                                                    <td class="text-end font-monospace">{{ $n($l['from_production']) }}</td>
                                                                                    <td class="text-end font-monospace fw-bold {{ $l['net'] > 0 ? 'text-danger' : 'text-success' }}">{{ $n($l['net']) }}</td>
                                                                                </tr>
                                                                            @endforeach
                                                                        </tbody>
                                                                    </table>
                                                                    <div class="fs-10 text-muted">Pending = ordered − dispatched or released − reserved (stock reserved for that order is already set aside). Stock, then open production orders, are given to the oldest order first.</div>
                                                                </div>
                                                            </div>
                                                            {{-- stock --}}
                                                            <div class="collapse" id="{{ $pk }}-s">
                                                                <div class="jp-detail mb-2">
                                                                    <div class="fw-bold fs-10 text-uppercase text-muted mb-1">Available stock of {{ $p['name'] }}</div>
                                                                    <div class="fs-11 mb-1">
                                                                        On hand <strong class="font-monospace">{{ $n($p['stock']['on_hand']) }}</strong> − reserved for sales orders
                                                                        <strong class="font-monospace">{{ $n($p['stock']['reserved']) }}</strong> = available
                                                                        <strong class="font-monospace">{{ $n($p['stock']['available']) }}</strong> {{ $p['uom'] }}
                                                                    </div>
                                                                    @foreach($p['stock']['breakdown'] as $wb)
                                                                        <div class="fs-11 text-muted">{{ $wb['warehouse_name'] }}: on hand {{ $n($wb['on_hand']) }}, reserved {{ $n($wb['reserved']) }}, available {{ $n($wb['available']) }}</div>
                                                                    @endforeach
                                                                    <div class="fs-11 mt-1">
                                                                        Used for:
                                                                        @php $usedAny = false; @endphp
                                                                        @foreach($p['lines'] as $l)
                                                                            @if($l['from_stock'] > 0)
                                                                                @php $usedAny = true; @endphp
                                                                                <span class="badge bg-soft-success text-success me-1">{{ $l['so_number'] ?? $l['mr_number'] }}: {{ $n($l['from_stock']) }}</span>
                                                                            @endif
                                                                        @endforeach
                                                                        @unless($usedAny) <span class="text-muted">no pending order takes from stock</span> @endunless
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            {{-- open production orders --}}
                                                            <div class="collapse" id="{{ $pk }}-w">
                                                                <div class="jp-detail mb-2">
                                                                    <div class="fw-bold fs-10 text-uppercase text-muted mb-1">Open production orders of {{ $p['name'] }}</div>
                                                                    @forelse($p['production_orders'] as $wo)
                                                                        <div class="fs-11">
                                                                            <span class="fw-semibold">{{ $wo['number'] }}</span> ({{ $wo['status'] }}): ordered {{ $n($wo['ordered']) }}, produced {{ $n($wo['produced']) }},
                                                                            <strong>open {{ $n($wo['open']) }}</strong> {{ $p['uom'] }}@if($wo['end_date']), due {{ $wo['end_date'] }}@endif @if($wo['so_number']), for {{ $wo['so_number'] }}@endif
                                                                        </div>
                                                                    @empty
                                                                        <div class="fs-11 text-muted">No released or running production order for this product.</div>
                                                                    @endforelse
                                                                </div>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>

                                    @if(!empty($g['short_products']))
                                        <div class="alert alert-warning fs-11 py-2 mb-3">
                                            <i class="feather-alert-triangle me-1"></i>
                                            At a run of {{ $n($g['run']) }} {{ $g['run_material']['uom'] }} these products are not fully covered:
                                            @foreach($g['short_products'] as $sp)
                                                <strong>{{ $sp['name'] }}</strong> (short {{ $n(abs($sp['surplus'])) }} {{ $sp['uom'] }})@if(!$loop->last), @endif
                                            @endforeach
                                        </div>
                                    @endif

                                    {{-- Supply of the input material(s) --}}
                                    <div class="fw-bold fs-11 text-uppercase text-muted mb-1">Supply of the input material</div>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0 fs-11">
                                            <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                                                <tr>
                                                    <th>Material</th>
                                                    <th class="text-center">Required for the run</th>
                                                    <th class="text-center">In stock</th>
                                                    <th class="text-center">Open purchase orders</th>
                                                    <th class="text-center">Approved PRs</th>
                                                    <th class="text-center">Draft PRs (not subtracted)</th>
                                                    <th class="text-center text-danger">Net to buy</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($g['materials'] as $m)
                                                    @php $mk = $drawer . '-m' . $m['material_id']; @endphp
                                                    <tr>
                                                        <td>
                                                            <div class="fw-bold text-dark">{{ $m['name'] }}</div>
                                                            <div class="text-muted fs-10">SKU <span class="font-monospace">{{ $m['sku'] }}</span>@if(!$m['is_run_material']) · scaled from the BOM @endif</div>
                                                        </td>
                                                        <td class="text-center font-monospace">{{ $n($m['required']) }} {{ $m['uom'] }}</td>
                                                        <td class="text-center font-monospace">{{ $n($m['stock']['available']) }} {!! $info($mk . '-s', 'Click to see how the stock is made up') !!}</td>
                                                        <td class="text-center font-monospace">{{ $n($m['po_open']) }} {!! $info($mk . '-po', 'Click to see which purchase orders are still to be received') !!}</td>
                                                        <td class="text-center font-monospace">{{ $n($m['pr_approved']) }} {!! $info($mk . '-pr', 'Click to see which requisitions') !!}</td>
                                                        <td class="text-center font-monospace text-warning">{{ $n($m['pr_draft']) }}</td>
                                                        <td class="text-center fw-bold font-monospace {{ $m['net_to_buy'] > 0 ? 'text-danger' : 'text-success' }}">{{ $n($m['net_to_buy']) }} {{ $m['uom'] }}</td>
                                                    </tr>
                                                    <tr>
                                                        <td colspan="7" class="p-0 border-0">
                                                            <div class="collapse" id="{{ $mk }}-s">
                                                                <div class="jp-detail mb-2">
                                                                    <div class="fs-11 mb-1">On hand <strong class="font-monospace">{{ $n($m['stock']['on_hand']) }}</strong> − reserved <strong class="font-monospace">{{ $n($m['stock']['reserved']) }}</strong> = available <strong class="font-monospace">{{ $n($m['stock']['available']) }}</strong> {{ $m['uom'] }}</div>
                                                                    @forelse($m['stock']['breakdown'] as $wb)
                                                                        <div class="fs-11 text-muted">{{ $wb['warehouse_name'] }}: on hand {{ $n($wb['on_hand']) }}, reserved {{ $n($wb['reserved']) }}, available {{ $n($wb['available']) }}</div>
                                                                    @empty
                                                                        <div class="fs-11 text-muted">No stock recorded in any store.</div>
                                                                    @endforelse
                                                                </div>
                                                            </div>
                                                            <div class="collapse" id="{{ $mk }}-po">
                                                                <div class="jp-detail mb-2">
                                                                    @forelse($m['purchase_orders'] as $po)
                                                                        <div class="fs-11">
                                                                            <span class="fw-semibold">{{ $po['number'] }}</span> ({{ $po['status'] }})@if($po['vendor']) · {{ $po['vendor'] }}@endif:
                                                                            ordered {{ $n($po['ordered']) }}, received {{ $n($po['received']) }}, <strong>still to come {{ $n($po['open']) }}</strong> {{ $m['uom'] }}@if($po['delivery_date']), delivery {{ \Illuminate\Support\Carbon::parse($po['delivery_date'])->toDateString() }}@endif
                                                                        </div>
                                                                    @empty
                                                                        <div class="fs-11 text-muted">No approved or issued purchase order is waiting to be received.</div>
                                                                    @endforelse
                                                                </div>
                                                            </div>
                                                            <div class="collapse" id="{{ $mk }}-pr">
                                                                <div class="jp-detail mb-2">
                                                                    @foreach($m['pr_approved_list'] as $pr)
                                                                        <div class="fs-11"><span class="fw-semibold">{{ $pr['number'] }}</span> ({{ $pr['status'] }}, {{ $pr['date'] }}): {{ $n($pr['quantity']) }} {{ $m['uom'] }} <span class="text-success">· subtracted</span></div>
                                                                    @endforeach
                                                                    @foreach($m['pr_draft_list'] as $pr)
                                                                        <div class="fs-11"><span class="fw-semibold">{{ $pr['number'] }}</span> ({{ $pr['status'] }}, {{ $pr['date'] }}): {{ $n($pr['quantity']) }} {{ $m['uom'] }} <span class="text-warning">· draft, not subtracted</span></div>
                                                                    @endforeach
                                                                    @if(empty($m['pr_approved_list']) && empty($m['pr_draft_list']))
                                                                        <div class="fs-11 text-muted">No requisition in the last 30 days that does not already have an approved purchase order.</div>
                                                                    @endif
                                                                </div>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>

                                </div>
                            </div>
                        </td>
                    </tr>
                </tbody>
            @endforeach
        </table>
    </div>

    {{-- Generate PR dialogs, one per run. Posts to the joint-tab action only; the normal tab's PR flow is not touched. --}}
    @foreach($groups as $g)
        @php
            $buy = array_values(array_filter($g['materials'], fn ($m) => $m['net_to_buy'] > 0));
            $names = collect($g['products'])->pluck('name')->implode(', ');
            $sysNote = 'Joint product run: ' . $n($g['run']) . ' ' . $g['run_material']['uom'] . ' of ' . $g['run_material']['name'] . ' for ' . $names . '.';
        @endphp
        @if(!empty($buy))
            <div class="modal fade" id="jpPrModal-{{ $g['key'] }}" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered">
                    <form method="POST" action="{{ route('inventory.mrp-shortage.generate-joint-pr') }}" class="modal-content">
                        @csrf
                        <input type="hidden" name="warehouse_id" value="{{ $whId }}">
                        <input type="hidden" name="system_note" value="{{ $sysNote }}">
                        <div class="modal-header py-2">
                            <h6 class="modal-title fw-bold"><i class="feather-shopping-cart me-2 text-success"></i>Create purchase requisition: {{ $g['run_material']['name'] }}</h6>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <div class="text-muted fs-11 mb-2">
                                Quantity required starts at the net to buy of this run. Round it up if you wish, and add a buffer or a rejection allowance if needed. Buffer and rejection are optional.
                                Total is the three added together, and it is the quantity of the requisition.
                            </div>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-3 fs-12 jp-pr-table">
                                    <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                                        <tr>
                                            <th>Item</th>
                                            <th class="text-center" style="width: 20%">Quantity required</th>
                                            <th class="text-center" style="width: 17%">Buffer</th>
                                            <th class="text-center" style="width: 17%">Rejection quantity</th>
                                            <th class="text-center" style="width: 18%">Total</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($buy as $bi => $m)
                                            <tr class="jp-pr-row">
                                                <td>
                                                    <input type="hidden" name="items[{{ $bi }}][product_id]" value="{{ $m['material_id'] }}">
                                                    <input type="hidden" name="items[{{ $bi }}][unit_cost]" value="{{ $m['unit_cost'] }}">
                                                    <div class="fw-bold text-dark">{{ $m['name'] }}</div>
                                                    <div class="text-muted fs-10">{{ $m['uom'] }} · net to buy {{ $n($m['net_to_buy']) }}</div>
                                                </td>
                                                <td><input type="number" step="0.0001" min="0" name="items[{{ $bi }}][required]" value="{{ rtrim(rtrim(number_format($m['net_to_buy'], 4, '.', ''), '0'), '.') }}" class="form-control form-control-sm text-center fw-bold jp-pr-in"></td>
                                                <td><input type="number" step="0.0001" min="0" name="items[{{ $bi }}][buffer]" value="0" class="form-control form-control-sm text-center jp-pr-in"></td>
                                                <td><input type="number" step="0.0001" min="0" name="items[{{ $bi }}][rejection]" value="0" class="form-control form-control-sm text-center jp-pr-in"></td>
                                                <td class="text-center"><span class="fw-bold font-monospace text-success jp-pr-total">{{ $n($m['net_to_buy']) }}</span> <span class="text-muted fs-10">{{ $m['uom'] }}</span></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <div class="mb-2">
                                <label class="form-label fs-10 fw-bold text-muted text-uppercase mb-1">System note (added automatically)</label>
                                <div class="bg-light border rounded p-2 fs-11 text-muted">{{ $sysNote }} <span class="fst-italic">The buffer and rejection split is added here when filled.</span></div>
                            </div>
                            <div>
                                <label class="form-label fs-10 fw-bold text-muted text-uppercase mb-1">Your note (optional)</label>
                                <textarea name="notes" rows="3" maxlength="1500" class="form-control form-control-sm" placeholder="Anything the purchase team should know"></textarea>
                            </div>
                        </div>
                        <div class="modal-footer py-2">
                            <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-success btn-sm fw-bold"><i class="feather-check me-1"></i>Create PR</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif
    @endforeach

    <script>
        // Total = Quantity required + Buffer + Rejection quantity (shown with up to 4 decimals, trailing zeros dropped).
        document.addEventListener('input', function (e) {
            if (!e.target.classList || !e.target.classList.contains('jp-pr-in')) return;
            var row = e.target.closest('.jp-pr-row');
            var sum = 0;
            row.querySelectorAll('.jp-pr-in').forEach(function (i) { sum += parseFloat(i.value) || 0; });
            row.querySelector('.jp-pr-total').textContent = parseFloat(sum.toFixed(4)).toString();
        });
    </script>
@endif

{{-- ───────────── BOM missing ───────────── --}}
@if(!empty($bomMissing))
    <div class="fw-bold fs-11 text-uppercase text-muted mb-1"><i class="feather-alert-triangle text-warning me-1"></i>BOM missing: these joint products cannot be planned yet</div>
    <div class="table-responsive mb-3">
        <table class="table table-sm align-middle mb-0 fs-11">
            <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                <tr>
                    <th>Product</th>
                    <th class="text-center">Demand</th>
                    <th class="text-center">In stock</th>
                    <th class="text-center">Being produced</th>
                    <th class="text-center">Net to produce</th>
                    <th>Sales orders</th>
                    <th>Why</th>
                </tr>
            </thead>
            <tbody>
                @foreach($bomMissing as $p)
                    <tr>
                        <td>
                            <div class="fw-bold text-dark">{{ $p['name'] }}</div>
                            <div class="text-muted fs-10">SKU <span class="font-monospace">{{ $p['sku'] }}</span></div>
                        </td>
                        <td class="text-center font-monospace">{{ $n($p['demand']) }} {{ $p['uom'] }}</td>
                        <td class="text-center font-monospace">{{ $n($p['from_stock']) }}</td>
                        <td class="text-center font-monospace">{{ $n($p['from_production']) }}</td>
                        <td class="text-center fw-bold font-monospace text-danger">{{ $n($p['net']) }}</td>
                        <td>
                            @foreach($p['lines'] as $l)
                                <span class="badge bg-soft-secondary text-secondary me-1" title="{{ $l['customer'] }}">{{ $l['so_number'] ?? $l['mr_number'] }}: {{ $n($l['pending']) }}</span>
                            @endforeach
                        </td>
                        <td class="text-warning fw-semibold">{{ $p['reason'] }} Create and approve a BOM (input material per unit) to plan it.</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

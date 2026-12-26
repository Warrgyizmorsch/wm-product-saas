@extends('layouts.duralux')

@section('title', 'New Scrap Disposal / Sale | Inventory | SaaS ERP')
@section('page-title', 'New Scrap Disposal / Sale')
@section('breadcrumb', 'Inventory / Scrap Inventory / New Disposal')

@section('content')
<div class="erp-single-panel bg-white text-dark">
    <form action="{{ route('inventory.scrap.disposals.store') }}" method="POST" id="scrapDisposalForm">
        @csrf

        <div class="d-flex align-items-start justify-content-between flex-wrap gap-3 mb-4 pb-3 border-bottom">
            <div>
                <h4 class="fw-bold text-dark mb-1" id="formTitle">New Sale of Scrap</h4>
                <small class="text-muted fs-12" id="formSubtitle">
                    Directly generates a tagged Draft Sales Invoice (<code>source_type = scrap_sale</code>) without needing a Sales Order.
                </small>
            </div>
            <div class="d-flex gap-2 align-items-center">
                <span class="badge bg-light text-dark border font-monospace fs-12">{{ $nextNumber }}</span>
                <a href="{{ route('inventory.scrap.index') }}" class="btn btn-sm btn-outline-secondary">Back to Scrap Pool</a>
            </div>
        </div>

        @if(session('error'))
            <div class="alert alert-danger border-0 mb-3">{{ session('error') }}</div>
        @endif
        @if($errors->any())
            <div class="alert alert-danger border-0 mb-3">
                <ul class="mb-0 ps-3 fs-12">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        <div id="clientErrorBox" class="alert alert-danger border-0 mb-3 d-none fs-12 fw-semibold"></div>

        <!-- 2-Mode Selector Bar -->
        <div class="bg-light border rounded p-3 mb-4 d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <div class="fs-11 text-uppercase fw-bold text-muted mb-2">Disposal Mode</div>
                <div class="d-flex flex-wrap gap-4">
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="mode" id="modeSold" value="sold" {{ old('mode', 'sold') === 'sold' ? 'checked' : '' }} onchange="setMode('sold')">
                        <label class="form-check-label fw-bold text-dark" for="modeSold">
                            <i class="feather-file-text text-success me-1"></i>Sale of Scrap (Draft Invoice)
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="mode" id="modeDisposed" value="disposed" {{ old('mode') === 'disposed' ? 'checked' : '' }} onchange="setMode('disposed')">
                        <label class="form-check-label fw-bold text-dark" for="modeDisposed">
                            <i class="feather-trash-2 text-danger me-1"></i>Disposal / Write-Off (Internal Memo)
                        </label>
                    </div>
                </div>
            </div>
            <span id="modeBadge" class="badge bg-soft-success text-success">Creates Draft Invoice</span>
        </div>

        <!-- Header Grid -->
        <div class="row g-4 mb-4 fs-13">
            <div class="col-md-6 border-end pe-md-4">
                <h6 class="fw-bold text-primary mb-3" id="leftHeading"><i class="feather-user me-1"></i>Buyer &amp; Reference</h6>

                <!-- Customer (SALE ONLY) -->
                <div class="mb-3 row align-items-center" id="customerRow">
                    <label class="col-sm-4 col-form-label fs-12 fw-semibold">Customer / Buyer <span class="text-danger">*</span></label>
                    <div class="col-sm-8">
                        <select name="customer_id" id="customerSelect" class="form-select form-select-sm" data-no-search data-no-ajax>
                            <option value="">— Select Customer —</option>
                            @foreach($customers as $c)
                                <option value="{{ $c->id }}" @selected(old('customer_id') == $c->id)>
                                    {{ $c->name }}{{ $c->gstin ? ' (GST: ' . $c->gstin . ')' : '' }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <!-- Reason (DISPOSED ONLY) -->
                <div class="mb-3 row align-items-center d-none" id="reasonRow">
                    <label class="col-sm-4 col-form-label fs-12 fw-semibold">Disposal Reason <span class="text-danger">*</span></label>
                    <div class="col-sm-8">
                        <select name="reason" id="reasonSelect" class="form-select form-select-sm" data-no-search data-no-ajax>
                            <option value="Rusted / Corroded">Rusted / Corroded</option>
                            <option value="Expired / Spoiled">Expired / Spoiled</option>
                            <option value="Production Defect (Non-reworkable)">Production Defect (Non-reworkable)</option>
                            <option value="Hazardous / Regulatory Write-off">Hazardous / Regulatory Write-off</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                </div>

                <div class="mb-3 row align-items-center">
                    <label class="col-sm-4 col-form-label fs-12 fw-semibold">Date <span class="text-danger">*</span></label>
                    <div class="col-sm-8">
                        <input type="date" name="disposal_date" class="form-control form-control-sm" value="{{ old('disposal_date', date('Y-m-d')) }}" required>
                    </div>
                </div>

                <div class="mb-3 row align-items-center" id="dueDateRow">
                    <label class="col-sm-4 col-form-label fs-12 fw-semibold">Due Date</label>
                    <div class="col-sm-8">
                        <input type="date" name="due_date" class="form-control form-control-sm" value="{{ old('due_date', date('Y-m-d', strtotime('+15 days'))) }}">
                    </div>
                </div>

                <div class="mb-3 row align-items-center d-none" id="witnessRow">
                    <label class="col-sm-4 col-form-label fs-12 fw-semibold">Witnessed By</label>
                    <div class="col-sm-8">
                        <input type="text" name="witnessed_by" class="form-control form-control-sm" value="{{ old('witnessed_by', auth()->user()?->name) }}" placeholder="Optional verifier name">
                    </div>
                </div>

                <div class="mb-3 row align-items-center">
                    <label class="col-sm-4 col-form-label fs-12 fw-semibold text-muted">Gate Pass # <span class="fw-normal">(opt.)</span></label>
                    <div class="col-sm-8">
                        <input type="text" name="gate_pass_no" class="form-control form-control-sm" value="{{ old('gate_pass_no') }}" placeholder="Optional gate pass reference">
                    </div>
                </div>

                <div class="mb-2 row align-items-center">
                    <label class="col-sm-4 col-form-label fs-12 fw-semibold text-muted">Vehicle # <span class="fw-normal">(opt.)</span></label>
                    <div class="col-sm-8">
                        <input type="text" name="vehicle_no" class="form-control form-control-sm" value="{{ old('vehicle_no') }}" placeholder="Optional vehicle number">
                    </div>
                </div>
            </div>

            <div class="col-md-6 ps-md-4">
                <h6 class="fw-bold text-primary mb-3" id="rightHeading"><i class="feather-sliders me-1"></i>Tax &amp; Invoice Options</h6>

                <div id="saleTaxSection">
                    <div class="mb-3 row align-items-center">
                        <label class="col-sm-4 col-form-label fs-12 fw-semibold">Tax Option</label>
                        <div class="col-sm-8">
                            <select name="tax_type" id="taxTypeSelect" class="form-select form-select-sm" data-no-search data-no-ajax onchange="renderAll()">
                                <option value="item_wise_tax" @selected(old('tax_type', 'item_wise_tax') === 'item_wise_tax')>GST Applicable (Item-wise)</option>
                                <option value="without_tax" @selected(old('tax_type') === 'without_tax')>Without Tax / Exempt</option>
                            </select>
                        </div>
                    </div>
                    <div class="mb-3 row align-items-center">
                        <label class="col-sm-4 col-form-label fs-12 fw-semibold">GST Type</label>
                        <div class="col-sm-8">
                            <select name="gst_type" id="gstTypeSelect" class="form-select form-select-sm" data-no-search data-no-ajax onchange="renderTotals()">
                                <option value="cgst_sgst" @selected(old('gst_type', 'cgst_sgst') === 'cgst_sgst')>Intra-State (CGST + SGST)</option>
                                <option value="igst" @selected(old('gst_type') === 'igst')>Inter-State (IGST)</option>
                            </select>
                        </div>
                    </div>
                    <div class="mb-3 row align-items-center">
                        <label class="col-sm-4 col-form-label fs-12 fw-semibold">Payment Terms</label>
                        <div class="col-sm-8">
                            <select name="payment_terms" class="form-select form-select-sm" data-no-search data-no-ajax>
                                <option value="">— Select Terms —</option>
                                @foreach($paymentTerms as $pt)
                                    <option value="{{ $pt->name }}" @selected(old('payment_terms') === $pt->name)>{{ $pt->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="alert alert-success border-0 py-2 px-3 fs-12 mb-0">
                        <i class="feather-check-circle me-1"></i>Creates a Draft Invoice tagged <code>source_type = scrap_sale</code>. PDF, Payments, E-Invoice &amp; E-Way Bill stay inside the existing Sales Invoice screen.
                    </div>
                </div>

                <div id="memoOnlySection" class="d-none">
                    <div class="alert alert-warning border-0 py-3 px-3 fs-12 mb-0">
                        <i class="feather-info me-1 fw-bold"></i>
                        <strong>Internal Write-Off Memo:</strong> No customer or Sales Invoice is created. Selected scrap batch quantities are deducted immediately at ₹0 recovery.
                    </div>
                </div>
            </div>
        </div>

        <!-- Product Lines Table (Option 2) -->
        <div class="mb-4">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                <div>
                    <h6 class="fw-bold text-dark mb-0">Scrap Line Items (Same product allowed on multiple rows for different rates)</h6>
                    <small class="text-muted fs-11">Live cross-row validation locks fully-used batches and caps partially-used batches in other rows.</small>
                </div>
                <button type="button" class="btn btn-sm btn-soft-primary fw-semibold" onclick="addLine()" @disabled($products->isEmpty())>
                    <i class="feather-plus me-1"></i>Add Product Row
                </button>
            </div>

            @if($products->isEmpty())
                <div class="alert alert-info border-0 fs-12">
                    No pending scrap batches available to dispose or sell right now.
                </div>
            @endif

            <div class="table-responsive border rounded">
                <table class="table table-hover align-middle mb-0 fs-12">
                    <thead class="table-light" id="linesThead"></thead>
                    <tbody id="linesTbody"></tbody>
                </table>
            </div>
        </div>

        <!-- Notes & Summary -->
        <div class="row g-4 align-items-start">
            <div class="col-md-7">
                <label class="form-label fs-12 fw-semibold">Remarks / Notes</label>
                <textarea name="notes" class="form-control form-control-sm" rows="3" placeholder="Optional internal remarks...">{{ old('notes') }}</textarea>
            </div>
            <div class="col-md-5">
                <div class="bg-light border rounded p-3 fs-12">
                    <div class="d-flex justify-content-between mb-1"><span>Total Quantity</span><span class="font-monospace fw-bold" id="sumQty">0</span></div>
                    <div class="d-flex justify-content-between mb-1"><span>Allocated Est. Scrap Cost</span><span class="font-monospace" id="sumCost">0.00</span></div>
                    <div class="d-flex justify-content-between mb-1" id="sumRecoveryRow"><span>Taxable Recovery (Subtotal)</span><span class="font-monospace" id="sumSubtotal">0.00</span></div>
                    <div class="d-flex justify-content-between mb-1 text-muted" id="sumCgstRow"><span>CGST</span><span class="font-monospace" id="sumCgst">0.00</span></div>
                    <div class="d-flex justify-content-between mb-1 text-muted" id="sumSgstRow"><span>SGST</span><span class="font-monospace" id="sumSgst">0.00</span></div>
                    <div class="d-flex justify-content-between mb-1 text-muted d-none" id="sumIgstRow"><span>IGST</span><span class="font-monospace" id="sumIgst">0.00</span></div>
                    <div class="d-flex justify-content-between border-top pt-2 mt-2 fw-bold fs-14">
                        <span id="sumTotalLabel">Invoice Total (incl. GST)</span>
                        <span class="font-monospace" id="sumGrand">0.00</span>
                    </div>
                    <div class="d-flex justify-content-between border-top border-secondary border-opacity-25 pt-2 mt-2 fw-bold">
                        <span id="sumLossLabel">Net Scrap Loss</span>
                        <span class="font-monospace text-danger" id="sumLoss">0.00</span>
                    </div>
                </div>
            </div>
        </div>

        <div id="hiddenPayload"></div>

        <div class="d-flex justify-content-end gap-2 mt-4 pt-3 border-top">
            <a href="{{ route('inventory.scrap.index') }}" class="btn btn-sm btn-light border">Cancel</a>
            <button type="submit" id="submitBtn" class="btn btn-sm btn-primary fw-bold px-4">Confirm &amp; Generate Draft Invoice</button>
        </div>
    </form>
</div>

<!-- Batch Allocator Modal -->
<div class="modal fade" id="allocModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-light">
                <div>
                    <h6 class="modal-title fw-bold mb-0" id="allocModalTitle">Allocate Scrap Batches</h6>
                    <small class="text-muted fs-11">Quantities already claimed in other rows are subtracted from Available Here.</small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 bg-light border rounded p-2 mb-3">
                    <div class="d-flex align-items-center gap-2">
                        <label class="fs-12 fw-semibold mb-0">Auto-FIFO Qty:</label>
                        <input type="number" id="fifoTargetInput" class="form-control form-control-sm font-monospace" style="width: 120px;" step="0.0001" min="0">
                        <button type="button" class="btn btn-sm btn-soft-primary" onclick="autoFillFifo()">Auto-Pick Oldest</button>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="pickAllFree()">Pick All Free</button>
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="clearModalPicks()">Clear</button>
                    </div>
                </div>

                <div class="table-responsive border rounded">
                    <table class="table table-hover align-middle mb-0 fs-12">
                        <thead class="table-light">
                            <tr>
                                <th class="text-center" style="width:42px;">Pick</th>
                                <th>Batch Code</th>
                                <th>Origin</th>
                                <th class="text-end">Remaining</th>
                                <th class="text-end">Other Rows</th>
                                <th class="text-end">Avail Here</th>
                                <th class="text-end" style="width:140px;">Pick Qty</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody id="allocModalTbody"></tbody>
                    </table>
                </div>
                <div id="allocModalErr" class="text-danger fs-12 fw-semibold mt-2"></div>
            </div>
            <div class="modal-footer bg-light justify-content-between">
                <div id="allocModalSummary" class="fs-12"></div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-sm btn-primary fw-semibold" onclick="applyAllocModal()">Apply Allocation</button>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
const SCRAP_PRODUCTS = @json($productsJson);
const SCRAP_BATCHES = @json($batchesJson);
const PRESELECT_BATCH_ID = @json($preselectedBatchId);

let mode = document.getElementById('modeDisposed').checked ? 'disposed' : 'sold';
let lines = [];
let uidCounter = 1;
let activeLineUid = null;
let tempModalAllocs = {};
let allocModalInst = null;

function fmtQty(n) {
    const v = Number(n || 0);
    if (Math.abs(v) < 0.00001) return '0';
    return Number.isInteger(+v.toFixed(4)) ? String(+v.toFixed(0)) : v.toFixed(4).replace(/0+$/, '').replace(/\.$/, '');
}
function fmtMoney(n) {
    return Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
function getProduct(id) { return SCRAP_PRODUCTS.find(p => Number(p.id) === Number(id)); }
function getBatch(id) { return SCRAP_BATCHES.find(b => Number(b.id) === Number(id)); }

function claimedByOtherRows(batchId, excludeUid) {
    let sum = 0;
    const holders = [];
    lines.forEach((l, idx) => {
        if (l.uid === excludeUid) return;
        const found = l.allocs.find(a => Number(a.scrap_stock_id) === Number(batchId));
        if (found && Number(found.quantity) > 0) {
            sum += Number(found.quantity);
            holders.push('Row #' + (idx + 1) + ': ' + fmtQty(found.quantity));
        }
    });
    return { sum: +sum.toFixed(4), holders };
}
function availForRow(batch, excludeUid) {
    return Math.max(0, +(Number(batch.remaining) - claimedByOtherRows(batch.id, excludeUid).sum).toFixed(4));
}

function setMode(m) {
    mode = m;
    const isSold = m === 'sold';
    document.getElementById('customerRow').classList.toggle('d-none', !isSold);
    document.getElementById('dueDateRow').classList.toggle('d-none', !isSold);
    document.getElementById('saleTaxSection').classList.toggle('d-none', !isSold);
    document.getElementById('reasonRow').classList.toggle('d-none', isSold);
    document.getElementById('witnessRow').classList.toggle('d-none', isSold);
    document.getElementById('memoOnlySection').classList.toggle('d-none', isSold);

    document.getElementById('formTitle').textContent = isSold ? 'New Sale of Scrap' : 'New Scrap Disposal / Write-Off';
    document.getElementById('formSubtitle').innerHTML = isSold
        ? 'Directly generates a tagged Draft Sales Invoice (<code>source_type = scrap_sale</code>) without needing a Sales Order.'
        : 'Internal write-off memo — no customer or Sales Invoice required.';
    document.getElementById('leftHeading').innerHTML = isSold
        ? '<i class="feather-user me-1"></i>Buyer &amp; Reference'
        : '<i class="feather-trash-2 me-1"></i>Disposal Reason &amp; Reference';
    document.getElementById('rightHeading').innerHTML = isSold
        ? '<i class="feather-sliders me-1"></i>Tax &amp; Invoice Options'
        : '<i class="feather-file-text me-1"></i>Internal Memo Handling';
    document.getElementById('submitBtn').textContent = isSold ? 'Confirm & Generate Draft Invoice' : 'Log Disposal Memo';
    document.getElementById('modeBadge').className = isSold ? 'badge bg-soft-success text-success' : 'badge bg-soft-danger text-danger';
    document.getElementById('modeBadge').textContent = isSold ? 'Creates Draft Invoice' : 'Internal Memo Only (No Customer)';

    renderAll();
}

function showTaxCols() {
    return mode === 'sold' && document.getElementById('taxTypeSelect').value === 'item_wise_tax';
}

function addLine(presetProductId = null, presetAllocs = []) {
    if (!SCRAP_PRODUCTS.length) return;
    const p = presetProductId ? getProduct(presetProductId) : SCRAP_PRODUCTS[0];
    if (!p) return;
    lines.push({
        uid: uidCounter++,
        product_id: p.id,
        unit_price: 0,
        tax_rate: p.gst_rate ?? 18,
        allocs: presetAllocs
    });
    renderAll();
}
function removeLine(uid) {
    lines = lines.filter(l => l.uid !== uid);
    renderAll();
}
function updateLine(uid, field, val) {
    const l = lines.find(x => x.uid === uid);
    if (!l) return;
    if (field === 'product_id') {
        const p = getProduct(val);
        l.product_id = Number(val);
        l.tax_rate = p ? (p.gst_rate ?? 18) : 0;
        l.allocs = [];
    } else {
        l[field] = Number(val || 0);
    }
    renderAll();
}

function renderLines() {
    const isSold = mode === 'sold';
    const taxOn = showTaxCols();
    document.getElementById('linesThead').innerHTML = `<tr>
        <th style="width:52px;">Row</th>
        <th style="min-width:220px;">Product <span class="text-danger">*</span></th>
        <th style="min-width:260px;">Allocated Scrap Batches</th>
        <th class="text-end" style="width:110px;">Total Qty</th>
        ${isSold ? `<th class="text-end" style="width:110px;">Rate</th>` : ''}
        ${taxOn ? `<th class="text-end" style="width:90px;">GST %</th>` : ''}
        <th class="text-end" style="width:110px;">Est. Cost</th>
        ${isSold ? `<th class="text-end" style="width:120px;">Line Total</th>` : ''}
        <th style="width:42px;"></th>
    </tr>`;

    const tbody = document.getElementById('linesTbody');
    if (!lines.length) {
        tbody.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4">Click <strong>Add Product Row</strong> to start allocating scrap batches.</td></tr>';
        return;
    }

    tbody.innerHTML = lines.map((l, idx) => {
        const prod = getProduct(l.product_id);
        const valid = l.allocs.filter(a => Number(a.quantity) > 0 && getBatch(a.scrap_stock_id));
        const totalQty = valid.reduce((s, a) => s + Number(a.quantity), 0);
        const lineCost = valid.reduce((s, a) => s + Number(a.quantity) * Number(getBatch(a.scrap_stock_id).unit_cost), 0);
        const sub = isSold ? totalQty * Number(l.unit_price || 0) : 0;
        const tax = taxOn ? sub * (Number(l.tax_rate || 0) / 100) : 0;
        const chips = valid.map(a => {
            const bt = getBatch(a.scrap_stock_id);
            const other = claimedByOtherRows(bt.id, l.uid).sum;
            const isPart = Number(a.quantity) < Number(bt.remaining) - 0.0001;
            const cls = other > 0 ? 'bg-soft-info text-info' : (isPart ? 'bg-soft-warning text-warning' : 'bg-soft-primary text-primary');
            return `<span class="badge ${cls} font-monospace me-1 mt-1">${bt.code}: ${fmtQty(a.quantity)}${other > 0 ? ' (split)' : (isPart ? '/' + fmtQty(bt.remaining) : '')}</span>`;
        }).join('');

        return `<tr>
            <td class="font-monospace fw-bold text-muted">#${idx + 1}</td>
            <td>
                <select class="form-select form-select-sm" data-no-search data-no-ajax onchange="updateLine(${l.uid}, 'product_id', this.value)">
                    ${SCRAP_PRODUCTS.map(p => `<option value="${p.id}" ${Number(p.id) === Number(l.product_id) ? 'selected' : ''}>${p.name} (${p.uom})</option>`).join('')}
                </select>
            </td>
            <td>
                <div class="d-flex justify-content-between align-items-center gap-2">
                    <span class="fs-11 fw-semibold ${valid.length ? 'text-dark' : 'text-danger'}">${valid.length ? valid.length + ' batch(es)' : 'Not allocated'}</span>
                    <button type="button" class="btn btn-xs btn-soft-primary" onclick="openAllocModal(${l.uid})">Allocate Batches</button>
                </div>
                <div>${chips}</div>
            </td>
            <td class="text-end font-monospace fw-bold">${fmtQty(totalQty)} <span class="text-muted fw-normal">${prod ? prod.uom : ''}</span></td>
            ${isSold ? `<td><input type="number" step="0.01" min="0" class="form-control form-control-sm text-end font-monospace" value="${l.unit_price}" oninput="updateLine(${l.uid}, 'unit_price', this.value)"></td>` : ''}
            ${taxOn ? `<td><input type="number" step="0.01" min="0" max="100" class="form-control form-control-sm text-end font-monospace" value="${l.tax_rate}" oninput="updateLine(${l.uid}, 'tax_rate', this.value)"></td>` : ''}
            <td class="text-end font-monospace text-muted">${fmtMoney(lineCost)}</td>
            ${isSold ? `<td class="text-end font-monospace fw-bold">${fmtMoney(sub + tax)}</td>` : ''}
            <td class="text-center"><button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="removeLine(${l.uid})"><i class="feather-trash-2"></i></button></td>
        </tr>`;
    }).join('');
}

function renderTotals() {
    const isSold = mode === 'sold';
    const taxOn = showTaxCols();
    let qty = 0, cost = 0, sub = 0, tax = 0;

    lines.forEach(l => {
        const lQty = l.allocs.reduce((s, a) => s + Number(a.quantity || 0), 0);
        const lCost = l.allocs.reduce((s, a) => {
            const bt = getBatch(a.scrap_stock_id);
            return s + Number(a.quantity || 0) * (bt ? Number(bt.unit_cost) : 0);
        }, 0);
        const lSub = isSold ? lQty * Number(l.unit_price || 0) : 0;
        const lTax = taxOn ? lSub * (Number(l.tax_rate || 0) / 100) : 0;
        qty += lQty; cost += lCost; sub += lSub; tax += lTax;
    });

    const gstType = document.getElementById('gstTypeSelect').value;
    document.getElementById('sumQty').textContent = fmtQty(qty);
    document.getElementById('sumCost').textContent = fmtMoney(cost);
    document.getElementById('sumRecoveryRow').classList.toggle('d-none', !isSold);
    document.getElementById('sumSubtotal').textContent = fmtMoney(sub);
    document.getElementById('sumCgstRow').classList.toggle('d-none', !(taxOn && gstType === 'cgst_sgst'));
    document.getElementById('sumSgstRow').classList.toggle('d-none', !(taxOn && gstType === 'cgst_sgst'));
    document.getElementById('sumIgstRow').classList.toggle('d-none', !(taxOn && gstType === 'igst'));
    document.getElementById('sumCgst').textContent = fmtMoney(tax / 2);
    document.getElementById('sumSgst').textContent = fmtMoney(tax - tax / 2);
    document.getElementById('sumIgst').textContent = fmtMoney(tax);
    document.getElementById('sumTotalLabel').textContent = isSold ? 'Invoice Total (incl. GST)' : 'Total Recovery';
    document.getElementById('sumGrand').textContent = fmtMoney(sub + tax);

    const netLoss = cost - sub;
    const lossEl = document.getElementById('sumLoss');
    if (netLoss >= 0) {
        document.getElementById('sumLossLabel').textContent = 'Net Scrap Loss (Cost − Recovery)';
        lossEl.className = 'font-monospace text-danger';
        lossEl.textContent = fmtMoney(netLoss);
    } else {
        document.getElementById('sumLossLabel').textContent = 'Net Scrap Gain (Recovery − Cost)';
        lossEl.className = 'font-monospace text-success';
        lossEl.textContent = '+' + fmtMoney(Math.abs(netLoss));
    }
}

function renderAll() {
    renderLines();
    renderTotals();
}

function openAllocModal(uid) {
    const idx = lines.findIndex(l => l.uid === uid);
    if (idx < 0) return;
    const line = lines[idx];
    activeLineUid = uid;
    tempModalAllocs = {};
    line.allocs.forEach(a => tempModalAllocs[a.scrap_stock_id] = Number(a.quantity));
    const prod = getProduct(line.product_id);
    document.getElementById('allocModalTitle').textContent = `Row #${idx + 1} — Allocate ${prod ? prod.name : 'Batches'}`;
    document.getElementById('fifoTargetInput').value = '';
    document.getElementById('allocModalErr').textContent = '';
    renderAllocModalBody();
    if (!allocModalInst) {
        allocModalInst = new bootstrap.Modal(document.getElementById('allocModal'));
    }
    allocModalInst.show();
}

function renderAllocModalBody() {
    const line = lines.find(l => l.uid === activeLineUid);
    if (!line) return;
    const pBatches = SCRAP_BATCHES.filter(b => Number(b.product_id) === Number(line.product_id) && Number(b.remaining) > 0);
    const tbody = document.getElementById('allocModalTbody');

    if (!pBatches.length) {
        tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">No pending batches for this product.</td></tr>';
    } else {
        tbody.innerHTML = pBatches.map(b => {
            const other = claimedByOtherRows(b.id, line.uid);
            const availHere = Math.max(0, +(Number(b.remaining) - other.sum).toFixed(4));
            const locked = availHere <= 0.00001;
            const q = Number(tempModalAllocs[b.id] || 0);
            const bad = q > availHere + 0.0001;

            let stHtml = '<span class="text-muted">Skip</span>';
            if (locked) stHtml = `<span class="badge bg-soft-danger text-danger">Locked (${other.holders.join(', ')})</span>`;
            else if (q > 0 && q >= availHere - 0.0001) stHtml = `<span class="badge bg-soft-success text-success">${other.sum > 0 ? 'Takes rest' : 'Full'}</span>`;
            else if (q > 0) stHtml = `<span class="badge bg-soft-warning text-warning">Partial (${fmtQty(availHere - q)} left)</span>`;
            else if (other.sum > 0) stHtml = `<span class="badge bg-soft-info text-info">${fmtQty(availHere)} left</span>`;

            return `<tr class="${locked ? 'opacity-50 bg-light' : ''}">
                <td class="text-center"><input type="checkbox" class="form-check-input" ${q > 0 ? 'checked' : ''} ${locked ? 'disabled' : ''} onchange="toggleModalPick(${b.id}, this.checked)"></td>
                <td class="font-monospace fw-bold">${b.code}</td>
                <td><span class="badge bg-light text-dark border">${b.origin}</span><div class="fs-11 text-muted">${b.ref}</div></td>
                <td class="text-end font-monospace">${fmtQty(b.remaining)} ${b.uom}</td>
                <td class="text-end font-monospace ${other.sum > 0 ? 'text-info fw-semibold' : 'text-muted'}">${other.sum > 0 ? fmtQty(other.sum) : '—'}</td>
                <td class="text-end font-monospace fw-bold ${locked ? 'text-danger' : ''}">${fmtQty(availHere)} ${b.uom}</td>
                <td><input type="number" step="0.0001" min="0" max="${availHere}" class="form-control form-control-sm text-end font-monospace ${bad ? 'is-invalid' : ''}" value="${q > 0 ? q : ''}" ${locked ? 'disabled' : ''} oninput="setModalPickQty(${b.id}, this.value)"></td>
                <td>${stHtml}</td>
            </tr>`;
        }).join('');
    }

    const cnt = Object.values(tempModalAllocs).filter(v => Number(v) > 0).length;
    const sum = Object.values(tempModalAllocs).reduce((s, v) => s + Number(v || 0), 0);
    document.getElementById('allocModalSummary').innerHTML = `<strong>${cnt}</strong> batch(es) selected &bull; Total: <strong class="font-monospace">${fmtQty(sum)}</strong>`;
}

function toggleModalPick(id, checked) {
    const b = getBatch(id);
    const maxHere = availForRow(b, activeLineUid);
    if (checked && maxHere > 0) tempModalAllocs[id] = maxHere;
    else delete tempModalAllocs[id];
    renderAllocModalBody();
}
function setModalPickQty(id, val) {
    const q = Number(val);
    if (q > 0) tempModalAllocs[id] = q;
    else delete tempModalAllocs[id];
    renderAllocModalBody();
}
function autoFillFifo() {
    const line = lines.find(l => l.uid === activeLineUid);
    if (!line) return;
    let need = Number(document.getElementById('fifoTargetInput').value || 0);
    tempModalAllocs = {};
    for (const b of SCRAP_BATCHES.filter(x => Number(x.product_id) === Number(line.product_id) && Number(x.remaining) > 0)) {
        if (need <= 0.00001) break;
        const maxHere = availForRow(b, activeLineUid);
        if (maxHere <= 0.00001) continue;
        const take = Math.min(maxHere, need);
        tempModalAllocs[b.id] = +take.toFixed(4);
        need -= take;
    }
    renderAllocModalBody();
}
function pickAllFree() {
    const line = lines.find(l => l.uid === activeLineUid);
    if (!line) return;
    tempModalAllocs = {};
    SCRAP_BATCHES.filter(b => Number(b.product_id) === Number(line.product_id) && Number(b.remaining) > 0).forEach(b => {
        const maxHere = availForRow(b, activeLineUid);
        if (maxHere > 0) tempModalAllocs[b.id] = maxHere;
    });
    renderAllocModalBody();
}
function clearModalPicks() {
    tempModalAllocs = {};
    renderAllocModalBody();
}
function applyAllocModal() {
    const line = lines.find(l => l.uid === activeLineUid);
    if (!line) return;
    for (const [id, q] of Object.entries(tempModalAllocs)) {
        const bt = getBatch(id);
        const maxHere = availForRow(bt, activeLineUid);
        if (bt && Number(q) > maxHere + 0.0001) {
            document.getElementById('allocModalErr').textContent = `${bt.code}: max available for this row is ${fmtQty(maxHere)} (rest already claimed in another row).`;
            return;
        }
    }
    line.allocs = Object.entries(tempModalAllocs)
        .filter(([, q]) => Number(q) > 0)
        .map(([id, q]) => ({ scrap_stock_id: Number(id), quantity: +Number(q).toFixed(4) }));
    allocModalInst.hide();
    renderAll();
}

document.getElementById('scrapDisposalForm').addEventListener('submit', function(e) {
    const errBox = document.getElementById('clientErrorBox');
    errBox.classList.add('d-none');

    if (mode === 'sold' && !document.getElementById('customerSelect').value) {
        e.preventDefault();
        errBox.textContent = 'Please select a Customer to generate a Draft Sales Invoice.';
        errBox.classList.remove('d-none');
        return;
    }
    if (!lines.length) {
        e.preventDefault();
        errBox.textContent = 'Please add at least one product row.';
        errBox.classList.remove('d-none');
        return;
    }
    const batchTotals = {};
    for (let i = 0; i < lines.length; i++) {
        if (!lines[i].allocs.length) {
            e.preventDefault();
            errBox.textContent = `Row #${i + 1}: allocate at least one scrap batch.`;
            errBox.classList.remove('d-none');
            return;
        }
        lines[i].allocs.forEach(a => {
            batchTotals[a.scrap_stock_id] = (batchTotals[a.scrap_stock_id] || 0) + Number(a.quantity);
        });
    }
    for (const [id, sum] of Object.entries(batchTotals)) {
        const bt = getBatch(id);
        if (bt && sum > Number(bt.remaining) + 0.0001) {
            e.preventDefault();
            errBox.textContent = `${bt.code}: combined qty (${fmtQty(sum)}) exceeds remaining (${fmtQty(bt.remaining)}).`;
            errBox.classList.remove('d-none');
            return;
        }
    }

    // Build hidden inputs
    const container = document.getElementById('hiddenPayload');
    container.innerHTML = '';
    const appendHidden = (name, value) => {
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = name;
        inp.value = value;
        container.appendChild(inp);
    };
    lines.forEach((l, i) => {
        appendHidden(`lines[${i}][product_id]`, l.product_id);
        appendHidden(`lines[${i}][unit_price]`, mode === 'sold' ? l.unit_price : 0);
        appendHidden(`lines[${i}][tax_rate]`, showTaxCols() ? l.tax_rate : 0);
        l.allocs.forEach((a, j) => {
            appendHidden(`lines[${i}][allocations][${j}][scrap_stock_id]`, a.scrap_stock_id);
            appendHidden(`lines[${i}][allocations][${j}][quantity]`, a.quantity);
        });
    });
});

// Initialize
setMode(mode);
if (PRESELECT_BATCH_ID) {
    const bt = getBatch(PRESELECT_BATCH_ID);
    if (bt) {
        addLine(bt.product_id, [{ scrap_stock_id: bt.id, quantity: bt.remaining }]);
    } else if (SCRAP_PRODUCTS.length) {
        addLine();
    }
} else if (SCRAP_PRODUCTS.length) {
    addLine();
}
</script>
@endpush
@endsection

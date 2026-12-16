{{-- Reusable MO Request (ProductionOrderRequest) Detail Modal --}}
<div class="modal fade" id="moRequestDetailModal" tabindex="-1" aria-labelledby="moRequestDetailModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-bottom py-3">
                <div class="d-flex align-items-center gap-2">
                    <span class="avatar-text avatar-sm bg-soft-primary text-primary rounded">
                        <i class="feather-cpu"></i>
                    </span>
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="moRequestDetailModalLabel">
                            MO Request <span id="moReqModalRef" class="font-monospace text-primary"></span>
                        </h5>
                        <small class="text-muted fs-12">Manufacturing Order Request raised from Material Requirement</small>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4 fs-13">
                <div id="moReqModalLoading" class="text-center py-4">
                    <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                    <span class="text-muted">Loading MO Request details...</span>
                </div>
                <div id="moReqModalError" class="alert alert-danger d-none mb-0"></div>
                <div id="moReqModalBody" class="d-none">
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <div class="p-3 bg-light rounded border h-100">
                                <div class="text-muted fs-11 text-uppercase fw-semibold mb-1">Status</div>
                                <span id="moReqModalStatus" class="badge bg-soft-warning text-warning text-uppercase"></span>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="p-3 bg-light rounded border h-100">
                                <div class="text-muted fs-11 text-uppercase fw-semibold mb-1">Requested Qty</div>
                                <div id="moReqModalQty" class="fs-16 fw-bold font-monospace text-dark"></div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="p-3 bg-light rounded border h-100">
                                <div class="text-muted fs-11 text-uppercase fw-semibold mb-1">Target Product</div>
                                <div id="moReqModalProduct" class="fw-semibold text-dark"></div>
                                <small id="moReqModalSku" class="text-muted font-monospace fs-11"></small>
                            </div>
                        </div>
                    </div>

                    <div class="table-responsive border rounded mb-3">
                        <table class="table table-sm mb-0 align-middle">
                            <tbody>
                                <tr>
                                    <th class="bg-light text-muted fs-12 ps-3 py-2" style="width: 32%;">Material Requirement (MR)</th>
                                    <td class="py-2 pe-3" id="moReqModalMr"></td>
                                </tr>
                                <tr>
                                    <th class="bg-light text-muted fs-12 ps-3 py-2">Sales Order</th>
                                    <td class="py-2 pe-3" id="moReqModalSo"></td>
                                </tr>
                                <tr>
                                    <th class="bg-light text-muted fs-12 ps-3 py-2">Customer</th>
                                    <td class="py-2 pe-3" id="moReqModalCustomer"></td>
                                </tr>
                                <tr>
                                    <th class="bg-light text-muted fs-12 ps-3 py-2">Linked Production Plan</th>
                                    <td class="py-2 pe-3" id="moReqModalPlan"></td>
                                </tr>
                                <tr>
                                    <th class="bg-light text-muted fs-12 ps-3 py-2">Linked Production Order</th>
                                    <td class="py-2 pe-3" id="moReqModalOrder"></td>
                                </tr>
                                <tr>
                                    <th class="bg-light text-muted fs-12 ps-3 py-2">Raised By / At</th>
                                    <td class="py-2 pe-3" id="moReqModalAudit"></td>
                                </tr>
                                <tr>
                                    <th class="bg-light text-muted fs-12 ps-3 py-2">Notes</th>
                                    <td class="py-2 pe-3 text-muted" id="moReqModalNotes"></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="modal-footer border-top py-2">
                <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Close</button>
                <a id="moReqModalCreateBtn" href="#" class="btn btn-sm btn-primary d-none">
                    <i class="feather-plus me-1"></i>Create Production Order
                </a>
            </div>
        </div>
    </div>
</div>

@once
    @push('scripts')
        <script>
            window.openMoRequestModal = function (requestId) {
                var modalEl = document.getElementById('moRequestDetailModal');
                if (!modalEl || !requestId) return;

                var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                var loadingEl = document.getElementById('moReqModalLoading');
                var errorEl = document.getElementById('moReqModalError');
                var bodyEl = document.getElementById('moReqModalBody');
                var createBtn = document.getElementById('moReqModalCreateBtn');

                document.getElementById('moReqModalRef').textContent = '';
                loadingEl.classList.remove('d-none');
                errorEl.classList.add('d-none');
                bodyEl.classList.add('d-none');
                createBtn.classList.add('d-none');
                modal.show();

                var url = @js(route('production.order-requests.modal', ['orderRequest' => '__ID__'])).replace('__ID__', requestId);

                fetch(url, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(function (res) {
                    if (!res.ok) throw new Error('Unable to load MO Request details (HTTP ' + res.status + ').');
                    return res.json();
                })
                .then(function (data) {
                    document.getElementById('moReqModalRef').textContent = data.ref || '';
                    var statusVal = (data.status || 'draft').toLowerCase();
                    var statusEl = document.getElementById('moReqModalStatus');
                    statusEl.textContent = statusVal.replace(/-/g, ' ').toUpperCase();
                    statusEl.className = 'badge text-uppercase ' + (
                        (statusVal === 'production-order-cancelled' || statusVal === 'cancelled' || statusVal === 'rejected')
                            ? 'bg-soft-danger text-danger'
                            : (statusVal === 'completed'
                                ? 'bg-soft-success text-success'
                                : (statusVal === 'production-order-created'
                                    ? 'bg-soft-primary text-primary'
                                    : 'bg-soft-warning text-warning'))
                    );
                    document.getElementById('moReqModalQty').textContent = Number(data.quantity_requested || 0).toLocaleString(undefined, { maximumFractionDigits: 4 });
                    document.getElementById('moReqModalProduct').textContent = data.product ? data.product.name : '—';
                    document.getElementById('moReqModalSku').textContent = data.product && data.product.sku ? ('SKU: ' + data.product.sku) : '';

                    var mrCell = document.getElementById('moReqModalMr');
                    mrCell.innerHTML = '';
                    if (data.material_requirement) {
                        var mrLink = document.createElement('a');
                        mrLink.href = data.material_requirement.url;
                        mrLink.className = 'fw-semibold font-monospace text-primary text-decoration-none';
                        mrLink.textContent = data.material_requirement.number;
                        mrCell.appendChild(mrLink);
                        if (data.material_requirement.item_status) {
                            var mrBadge = document.createElement('span');
                            mrBadge.className = 'badge bg-soft-secondary text-secondary ms-2 fs-11';
                            mrBadge.textContent = data.material_requirement.item_status;
                            mrCell.appendChild(mrBadge);
                        }
                    } else {
                        mrCell.textContent = '—';
                    }

                    var soCell = document.getElementById('moReqModalSo');
                    soCell.innerHTML = '';
                    if (data.sales_order) {
                        var soLink = document.createElement('a');
                        soLink.href = data.sales_order.url;
                        soLink.className = 'fw-semibold font-monospace text-primary text-decoration-none';
                        soLink.textContent = data.sales_order.number;
                        soCell.appendChild(soLink);
                    } else {
                        soCell.textContent = 'Direct Demand (No Sales Order)';
                    }

                    document.getElementById('moReqModalCustomer').textContent = (data.sales_order && data.sales_order.customer) ? data.sales_order.customer : '—';

                    var planCell = document.getElementById('moReqModalPlan');
                    planCell.innerHTML = '';
                    if (data.production_plan) {
                        var planLink = document.createElement('a');
                        planLink.href = data.production_plan.url;
                        planLink.className = 'fw-semibold font-monospace text-primary text-decoration-none';
                        planLink.textContent = data.production_plan.number;
                        planCell.appendChild(planLink);
                    } else {
                        planCell.textContent = 'Not linked to a plan';
                    }

                    var orderCell = document.getElementById('moReqModalOrder');
                    orderCell.innerHTML = '';
                    if (data.production_order) {
                        var ordLink = document.createElement('a');
                        ordLink.href = data.production_order.url;
                        ordLink.className = 'fw-semibold font-monospace text-primary text-decoration-none';
                        ordLink.textContent = data.production_order.number;
                        orderCell.appendChild(ordLink);
                        if (data.production_order.status) {
                            var ordBadge = document.createElement('span');
                            ordBadge.className = 'badge bg-soft-info text-info ms-2 fs-11 text-uppercase';
                            ordBadge.textContent = data.production_order.status;
                            orderCell.appendChild(ordBadge);
                        }
                    } else {
                        orderCell.innerHTML = '<span class="text-muted">Not yet converted to a Production Order</span>';
                    }

                    var auditParts = [];
                    if (data.created_by) auditParts.push(data.created_by);
                    if (data.created_at) auditParts.push(data.created_at);
                    document.getElementById('moReqModalAudit').textContent = auditParts.length ? auditParts.join(' • ') : '—';
                    document.getElementById('moReqModalNotes').textContent = data.notes || '—';

                    if (data.create_order_url) {
                        createBtn.href = data.create_order_url;
                        createBtn.classList.remove('d-none');
                    }

                    loadingEl.classList.add('d-none');
                    bodyEl.classList.remove('d-none');
                })
                .catch(function (err) {
                    loadingEl.classList.add('d-none');
                    errorEl.textContent = err.message || 'Failed to load MO Request details.';
                    errorEl.classList.remove('d-none');
                });
            };
        </script>
    @endpush
@endonce

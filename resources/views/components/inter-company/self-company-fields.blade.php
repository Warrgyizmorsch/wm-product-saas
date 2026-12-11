@props([
    'model' => null,
    'companies' => null,
    'status' => null,
    'uid' => 'party',
    'nameField' => 'name',
    'companyNameField' => 'company_name',
    'gstinField' => 'gstin',
    'emailField' => 'email',
    'phoneField' => 'phone',
    'addressField' => null,
    'shippingAddressField' => null,
    'streetField' => null,
])

@php
    $tenantId = (int) ($model?->tenant_id ?? tenant_id() ?? auth()->user()?->tenant_id ?? 1);
    $tenantCompanies = $companies ?? app(\App\Services\InterCompany\InterCompanyService::class)->tenantCompanies($tenantId);
    $activeCompanyId = company_id() ?? current_company_id();
    $isChecked = (bool) old('is_self_company', $model?->is_self_company ?? false);
    $selectedCompanyId = old('self_company_id', $model?->self_company_id ?? null);
    $resolvedStatus = $status ?? ($model ? $model->resolveSelfCompanyStatus() : null);
    if ($isChecked && ! $selectedCompanyId && ($resolvedStatus['company'] ?? null)) {
        $selectedCompanyId = $resolvedStatus['company']->id;
    }
@endphp

<div class="js-self-company-root border rounded-3 p-3 bg-light-subtle mb-3"
     data-check-url="{{ route('crm.self-companies.check') }}"
     data-name-field="{{ $nameField }}"
     data-company-name-field="{{ $companyNameField }}"
     data-gstin-field="{{ $gstinField }}"
     data-email-field="{{ $emailField }}"
     data-phone-field="{{ $phoneField }}"
     data-address-field="{{ $addressField }}"
     data-shipping-address-field="{{ $shippingAddressField }}"
     data-street-field="{{ $streetField }}">

    <input type="hidden" name="is_self_company" value="0">

    <div class="form-check form-switch mb-0">
        <input class="form-check-input js-self-company-toggle"
               type="checkbox"
               role="switch"
               id="is_self_company_{{ $uid }}"
               name="is_self_company"
               value="1"
               @checked($isChecked)>
        <label class="form-check-label fw-semibold text-dark" for="is_self_company_{{ $uid }}">
            Self Company (Internal Tenant Company)
        </label>
        <div class="text-muted fs-11 mt-0.5">
            Tick if this party is one of your own companies under this tenant. Orders will be checked against the database and auto-replicated.
        </div>
    </div>

    <div class="js-self-company-panel mt-3 {{ $isChecked ? '' : 'd-none' }}">
        <label class="form-label fw-semibold text-dark fs-12 mb-1" for="self_company_id_{{ $uid }}">
            Select Tenant Company (Optional)
        </label>
        <select name="self_company_id"
                id="self_company_id_{{ $uid }}"
                class="form-select form-select-sm js-self-company-select">
            <option value="">-- Match automatically by Company Name / GSTIN --</option>
            @foreach($tenantCompanies as $co)
                @php $isCurrent = $activeCompanyId !== null && (int) $activeCompanyId === (int) $co->id; @endphp
                {{-- A company cannot be its own sister: hide the current one (unless a saved record already points at it). --}}
                @continue($isCurrent && (string) $selectedCompanyId !== (string) $co->id)
                <option value="{{ $co->id }}"
                        data-company-name="{{ $co->company_name }}"
                        data-legal-name="{{ $co->legal_name }}"
                        data-gstin="{{ $co->gst_number }}"
                        data-email="{{ $co->email }}"
                        data-phone="{{ preg_replace('/[^0-9]/', '', (string) ($co->phone ?? '')) }}"
                        data-address="{{ $co->address }}"
                        @selected((string) $selectedCompanyId === (string) $co->id)>
                    {{ $co->company_name }}{{ $co->gst_number ? ' (' . $co->gst_number . ')' : '' }}{{ $isCurrent ? ' [Current]' : '' }}
                </option>
            @endforeach
        </select>

        <div class="js-self-company-feedback mt-2">
            @if($isChecked && $resolvedStatus)
                @if($resolvedStatus['found'])
                    <div class="alert alert-info py-2 px-3 mb-0 fs-12 d-flex align-items-center gap-2">
                        <i class="feather-check-circle text-info flex-shrink-0"></i>
                        <span>Matched internal company: <strong>{{ $resolvedStatus['target_name'] }}</strong></span>
                    </div>
                @else
                    <div class="alert alert-warning py-2 px-3 mb-0 fs-12 d-flex align-items-center gap-2">
                        <i class="feather-alert-triangle text-warning flex-shrink-0"></i>
                        <span>{{ $resolvedStatus['warning'] }}</span>
                    </div>
                @endif
            @endif
        </div>
    </div>
</div>

@once
    @push('scripts')
    <script>
        (function () {
            if (window.__selfCompanyHandlerBound) return;
            window.__selfCompanyHandlerBound = true;

            function getFormContainer(root) {
                return root.closest('form, .quick-create-form') || document;
            }

            function findField(container, fieldName) {
                if (!fieldName) return null;
                return container.querySelector('[name="' + fieldName + '"]');
            }

            function renderFeedback(root, data) {
                var box = root.querySelector('.js-self-company-feedback');
                if (!box) return;
                if (!data || !data.is_self_company) {
                    box.innerHTML = '';
                    return;
                }
                if (data.found && data.company) {
                    box.innerHTML =
                        '<div class="alert alert-info py-2 px-3 mb-0 fs-12 d-flex align-items-center gap-2">' +
                        '<i class="feather-check-circle text-info flex-shrink-0"></i>' +
                        '<span>Matched internal company: <strong>' + escapeHtml(data.company.company_name) + '</strong></span>' +
                        '</div>';
                } else {
                    box.innerHTML =
                        '<div class="alert alert-warning py-2 px-3 mb-0 fs-12 d-flex align-items-center gap-2">' +
                        '<i class="feather-alert-triangle text-warning flex-shrink-0"></i>' +
                        '<span>' + escapeHtml(data.warning || 'Company not found in database.') + '</span>' +
                        '</div>';
                }
            }

            function escapeHtml(str) {
                return String(str || '')
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#039;');
            }

            var timers = new WeakMap();

            function triggerCheck(root) {
                var toggle = root.querySelector('.js-self-company-toggle');
                var panel = root.querySelector('.js-self-company-panel');
                if (!toggle || !panel) return;

                if (!toggle.checked) {
                    panel.classList.add('d-none');
                    renderFeedback(root, { is_self_company: false });
                    return;
                }

                panel.classList.remove('d-none');

                var existingTimer = timers.get(root);
                if (existingTimer) clearTimeout(existingTimer);

                timers.set(root, setTimeout(function () {
                    var container = getFormContainer(root);
                    var select = root.querySelector('.js-self-company-select');
                    var nameEl = findField(container, root.dataset.nameField);
                    var compEl = findField(container, root.dataset.companyNameField);
                    var gstEl = findField(container, root.dataset.gstinField);
                    var emailEl = findField(container, root.dataset.emailField);

                    var params = new URLSearchParams({
                        is_self_company: '1',
                        self_company_id: select ? (select.value || '') : '',
                        name: nameEl ? (nameEl.value || '') : '',
                        company_name: compEl ? (compEl.value || '') : '',
                        gstin: gstEl ? (gstEl.value || '') : '',
                        email: emailEl ? (emailEl.value || '') : ''
                    });

                    fetch(root.dataset.checkUrl + '?' + params.toString(), {
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                    })
                    .then(function (r) { return r.json(); })
                    .then(function (json) { renderFeedback(root, json); })
                    .catch(function () {});
                }, 200));
            }

            function maybeFill(el, value) {
                if (!el || !value) return;
                if (!el.value.trim() || el.dataset.selfCompanyAutofilled === '1') {
                    el.value = value;
                    el.dataset.selfCompanyAutofilled = '1';
                }
            }

            document.addEventListener('change', function (e) {
                var toggle = e.target.closest('.js-self-company-toggle');
                if (toggle) {
                    var root = toggle.closest('.js-self-company-root');
                    if (root) triggerCheck(root);
                    return;
                }

                var select = e.target.closest('.js-self-company-select');
                if (select) {
                    var root = select.closest('.js-self-company-root');
                    if (!root) return;
                    var opt = select.options[select.selectedIndex];
                    if (opt && opt.value) {
                        var container = getFormContainer(root);
                        maybeFill(findField(container, root.dataset.nameField), opt.dataset.companyName);
                        maybeFill(findField(container, root.dataset.companyNameField), opt.dataset.legalName || opt.dataset.companyName);
                        maybeFill(findField(container, root.dataset.gstinField), opt.dataset.gstin);
                        maybeFill(findField(container, root.dataset.emailField), opt.dataset.email);
                        maybeFill(findField(container, root.dataset.phoneField), opt.dataset.phone);
                        maybeFill(findField(container, root.dataset.addressField), opt.dataset.address);
                        maybeFill(findField(container, root.dataset.shippingAddressField), opt.dataset.address);
                        maybeFill(findField(container, root.dataset.streetField), opt.dataset.address);
                    }
                    triggerCheck(root);
                    return;
                }

                var form = e.target.closest('form, .quick-create-form');
                if (form) {
                    form.querySelectorAll('.js-self-company-root').forEach(function (root) {
                        var toggleEl = root.querySelector('.js-self-company-toggle');
                        if (toggleEl && toggleEl.checked) {
                            triggerCheck(root);
                        }
                    });
                }
            });

            document.addEventListener('input', function (e) {
                if (e.target.dataset && e.target.dataset.selfCompanyAutofilled === '1') {
                    delete e.target.dataset.selfCompanyAutofilled;
                }
                var form = e.target.closest('form, .quick-create-form');
                if (!form) return;
                var watchNames = ['name', 'company_name', 'gstin', 'email'];
                if (!watchNames.includes(e.target.name)) return;
                form.querySelectorAll('.js-self-company-root').forEach(function (root) {
                    var toggleEl = root.querySelector('.js-self-company-toggle');
                    if (toggleEl && toggleEl.checked) {
                        triggerCheck(root);
                    }
                });
            });
        })();
    </script>
    @endpush
@endonce

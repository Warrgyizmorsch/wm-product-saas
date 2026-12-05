<div class="row">
    <!-- List Table Card -->
    <div class="col-12">
    <div>
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 pb-2 border-bottom">
            <h5 class="fw-bold mb-0 text-dark" style="font-size: 16px;">{{ __('hrms.org.legal_entities') }}</h5>
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <!-- Search Form -->
                    <form method="GET" action="{{ route('hrms.org.index') }}" class="d-flex align-items-center bg-light border rounded px-3 py-1 m-0" style="min-width: 240px; height: 36px !important; box-sizing: border-box !important;">
                        <input type="hidden" name="tab" value="legal-entities">
                        <input type="hidden" name="co_status" value="{{ $filters['co_status'] }}">
                        <input type="hidden" name="co_sort" value="{{ $filters['co_sort'] }}">
                        <i class="feather-search text-muted me-2" style="font-size: 14px;"></i>
                        <input type="text" name="co_search" class="w-100 border-0 bg-transparent p-0 fs-13" placeholder="{{ __('hrms.org.search_co') }}" value="{{ $filters['co_search'] }}" style="box-shadow: none; height: 100%; outline: none;">
                    </form>

                    <!-- Sort Dropdown -->
                    <x-ui.sort-dropdown label="{{ __('hrms.common.sort') }}">
                        <a class="dropdown-item d-flex justify-content-between align-items-center py-2 {{ $filters['co_sort'] === 'name_asc' ? 'active' : '' }}" href="{{ request()->fullUrlWithQuery(['tab' => 'legal-entities', 'co_sort' => 'name_asc']) }}">
                            <span>{{ __('hrms.common.sort_name_asc') }}</span>
                            @if($filters['co_sort'] === 'name_asc') <i class="feather-check ms-3"></i> @endif
                        </a>
                        <a class="dropdown-item d-flex justify-content-between align-items-center py-2 {{ $filters['co_sort'] === 'name_desc' ? 'active' : '' }}" href="{{ request()->fullUrlWithQuery(['tab' => 'legal-entities', 'co_sort' => 'name_desc']) }}">
                            <span>{{ __('hrms.common.sort_name_desc') }}</span>
                            @if($filters['co_sort'] === 'name_desc') <i class="feather-check ms-3"></i> @endif
                        </a>
                        <a class="dropdown-item d-flex justify-content-between align-items-center py-2 {{ $filters['co_sort'] === 'legal_asc' ? 'active' : '' }}" href="{{ request()->fullUrlWithQuery(['tab' => 'legal-entities', 'co_sort' => 'legal_asc']) }}">
                            <span>{{ __('hrms.org.sort_legal_asc') }}</span>
                            @if($filters['co_sort'] === 'legal_asc') <i class="feather-check ms-3"></i> @endif
                        </a>
                        <a class="dropdown-item d-flex justify-content-between align-items-center py-2 {{ $filters['co_sort'] === 'legal_desc' ? 'active' : '' }}" href="{{ request()->fullUrlWithQuery(['tab' => 'legal-entities', 'co_sort' => 'legal_desc']) }}">
                            <span>{{ __('hrms.org.sort_legal_desc') }}</span>
                            @if($filters['co_sort'] === 'legal_desc') <i class="feather-check ms-3"></i> @endif
                        </a>
                    </x-ui.sort-dropdown>

                    <!-- Filter Dropdown -->
                    <x-ui.filter label="{{ __('hrms.common.filter') }}">
                        <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders text-primary me-1"></i> {{ __('hrms.common.filter_options') }}</h6>
                        <form method="GET" action="{{ route('hrms.org.index') }}">
                            <input type="hidden" name="tab" value="legal-entities">
                            <input type="hidden" name="co_search" value="{{ $filters['co_search'] }}">
                            <input type="hidden" name="co_sort" value="{{ $filters['co_sort'] }}">
                            
                            <div class="mb-3">
                                <label class="form-label fw-bold fs-11 text-muted text-uppercase mb-1">{{ __('hrms.org.tbl_status') }}</label>
                                <select name="co_status" class="form-select" style="border-radius: 6px; border: 1px solid #cbd5e1; font-size: 13px;">
                                    <option value="">{{ __('hrms.common.all_statuses') }}</option>
                                    <option value="1" @selected($filters['co_status'] === '1')>{{ __('hrms.employees.frm_status_active') }}</option>
                                    <option value="0" @selected($filters['co_status'] === '0')>{{ __('hrms.employees.frm_status_inactive') }}</option>
                                </select>
                            </div>
                            
                            <div class="d-flex gap-2 justify-content-end mt-4">
                                <x-ui.button href="{{ route('hrms.org.index', ['tab' => 'legal-entities']) }}" variant="light" size="sm" class="text-uppercase fw-bold py-2 px-3">{{ __('hrms.common.reset') }}</x-ui.button>
                                <x-ui.button type="submit" variant="primary" size="sm" class="text-uppercase fw-bold py-2 px-3">{{ __('hrms.common.apply') }}</x-ui.button>
                            </div>
                        </form>
                    </x-ui.filter>
                </div>
            </div>
        </div>

            <div class="table-responsive">
                <table class="table table-hover mb-0 align-middle" style="table-layout: fixed; width: 100%;">
                    <thead class="table-light">
                        <tr>
                            <th style="width: 45px;">{{ __('hrms.org.tbl_hash') }}</th>
                            <th style="width: 60px;">{{ __('hrms.org.tbl_logo') }}</th>
                            <th style="width: 25%;">{{ __('hrms.org.tbl_co_name') }}</th>
                            <th style="width: 25%;">{{ __('hrms.org.tbl_legal_name') }}</th>
                            <th style="width: 25%;">{{ __('hrms.org.tbl_email') }}</th>
                            <th style="width: 95px; white-space: nowrap;">{{ __('hrms.org.tbl_status') }}</th>
                            <th style="width: 110px; white-space: nowrap;" class="text-end">{{ __('hrms.org.tbl_actions') }}</th>
                        </tr>
                    </thead>
                    <tbody id="companiesTableBody">
                        @foreach($companies as $company)
                        <tr>
                            <td>{{ $companies->firstItem() + $loop->index }}</td>
                            <td>
                                <div class="avatar-image avatar-md rounded bg-light p-1 border border-light overflow-hidden" style="width: 40px; height: 40px; min-width: 40px; min-height: 40px;">
                                    @if($company->logo)
                                        <img class="img-fluid h-100 w-100 object-fit-cover" src="{{ asset('storage/' . $company->logo) }}" alt="">
                                    @else
                                        <div class="avatar-text avatar-md bg-soft-primary text-primary h-100 w-100 d-flex align-items-center justify-content-center fw-bold fs-12">
                                            @php
                                                $companyNameParts = preg_split('/\s+/', trim($company->company_name ?? 'CO'));
                                                $companyInitials = count($companyNameParts) > 1
                                                    ? strtoupper(substr($companyNameParts[0], 0, 1) . substr($companyNameParts[1], 0, 1))
                                                     : strtoupper(substr($companyNameParts[0] ?? 'CO', 0, 1));
                                            @endphp
                                            {{ $companyInitials }}
                                        </div>
                                    @endif
                                </div>
                            </td>
                            <td style="word-break: break-word; overflow-wrap: anywhere; white-space: normal;"><span class="fw-bold text-dark">{{ $company->company_name }}</span></td>
                            <td style="word-break: break-word; overflow-wrap: anywhere; white-space: normal;">{{ $company->legal_name }}</td>
                            <td style="word-break: break-word; overflow-wrap: anywhere; white-space: normal;">{{ $company->email ?? 'N/A' }}</td>
                            <td>
                                @if($company->status)
                                    <x-ui.badge variant="success" soft>{{ __('hrms.employees.frm_status_active') }}</x-ui.badge>
                                @else
                                    <x-ui.badge variant="danger" soft>{{ __('hrms.employees.frm_status_inactive') }}</x-ui.badge>
                                @endif
                            </td>
                            <td class="text-end">
                                <form action="{{ route('hrms.company.destroy', $company->id) }}" method="POST" class="d-inline" onsubmit="return confirmFormSubmit(event, '{{ __('hrms.org.confirm_delete_co') }}', { title: '{{ __('hrms.org.delete_co') }}', variant: 'danger', confirmButtonText: '{{ __('hrms.common.delete') }}' });">
                                    @csrf
                                    @method('DELETE')
                                    <div class="hstack gap-2 justify-content-end align-items-center">
                                         <a href="javascript:void(0)" class="action-dropdown-btn btn-view-company" data-bs-toggle="modal" data-bs-target="#viewCompanyModal" data-company="{{ json_encode($company) }}" title="{{ __('hrms.common.view') ?? 'View' }}">
                                             <i class="feather feather-eye"></i>
                                         </a>
                                         <x-ui.action-dropdown>
                                             <li>
                                                 <a class="dropdown-item btn-edit-company" href="javascript:void(0)" data-bs-toggle="modal" data-bs-target="#editCompanyModal" data-company="{{ base64_encode($company->toJson()) }}">
                                                     <i class="feather-edit me-2 text-muted fs-12"></i>{{ __('hrms.common.edit') }}
                                                 </a>
                                             </li>
                                             <li>
                                                 <button type="submit" class="dropdown-item text-danger">
                                                     <i class="feather-trash-2 me-2 text-danger fs-12"></i>{{ __('hrms.common.delete') }}
                                                 </button>
                                             </li>
                                         </x-ui.action-dropdown>
                                    </div>
                                </form>
                            </td>
                        </tr>
                        @endforeach
                        @if($companies->isEmpty())
                        <tr>
                            <td colspan="9" class="text-center py-5 text-muted">
                                {{ __('hrms.org.empty_co') }}
                            </td>
                        </tr>
                        @endif
                    </tbody>
                </table>
            </div>

            <div id="companiesPaginationWrapper">
                @php
                    $currentPage = $companies->currentPage();
                    $totalPages = $companies->lastPage();
                    $totalResults = $companies->total();
                    $perPage = $companies->perPage();
                @endphp
                <x-ui.pagination 
                    class="px-4 py-3 border-top"
                    :current-page="$currentPage"
                    :total-pages="$totalPages"
                    :total-results="$totalResults"
                    :per-page="$perPage"
                    tab="legal-entities"
                />
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
    (function() {
        function getInitials(name, fallback) {
            const words = String(name || fallback || '').trim().split(/\s+/).filter(Boolean);

            if (words.length >= 2) {
                return (words[0][0] + words[1][0]).toUpperCase();
            }

            return (words[0] || fallback || '').substring(0, 1).toUpperCase();
        }

        // Edit/Add Mode Image Upload preview scripts
        $(document).on("click", ".edit-upload-button", function() {
            let fileUploadInput = document.querySelector(".edit-file-upload");
            if (fileUploadInput) fileUploadInput.click();
        });
        $(document).on("click", ".add-upload-button", function() {
            let fileUploadInput = document.querySelector(".add-file-upload");
            if (fileUploadInput) fileUploadInput.click();
        });

        $(document).on("change", ".edit-file-upload", function() {
            if (this.files && this.files[0]) {
                var reader = new FileReader();
                reader.onload = function(e) {
                    let previewImg = document.getElementById("edit_logo_preview");
                    if (previewImg) previewImg.src = e.target.result;
                };
                reader.readAsDataURL(this.files[0]);
            }
        });
        $(document).on("change", ".add-file-upload", function() {
            if (this.files && this.files[0]) {
                var reader = new FileReader();
                reader.onload = function(e) {
                    let previewImg = document.getElementById("add_logo_preview");
                    if (previewImg) previewImg.src = e.target.result;
                };
                reader.readAsDataURL(this.files[0]);
            }
        });

        // Delegated View Trigger
        $(document).on('click', '.btn-view-company', function() {
            let company = JSON.parse(this.dataset.company);
            
            let nameEl = document.getElementById('modal_view_company_name');
            if (nameEl) nameEl.innerText = company.company_name;
            
            let legalEl = document.getElementById('modal_view_legal_name');
            if (legalEl) legalEl.innerText = company.legal_name || 'N/A';
            
            let gstEl = document.getElementById('modal_view_gst');
            if (gstEl) gstEl.innerText = company.gst_number || 'N/A';
            
            let panEl = document.getElementById('modal_view_pan');
            if (panEl) panEl.innerText = company.pan_number || 'N/A';
            
            let cinEl = document.getElementById('modal_view_cin');
            if (cinEl) cinEl.innerText = company.cin_number || 'N/A';
            
            let regEl = document.getElementById('modal_view_reg');
            if (regEl) regEl.innerText = company.registration_number || 'N/A';
            
            let emailEl = document.getElementById('modal_view_email');
            if (emailEl) emailEl.innerText = company.email || 'N/A';
            
            let phoneEl = document.getElementById('modal_view_phone');
            if (phoneEl) phoneEl.innerText = company.phone || 'N/A';

            let webEl = document.getElementById('modal_view_website');
            if (webEl) {
                if (company.website) {
                    let url = company.website.trim();
                    let href = (url.startsWith('http://') || url.startsWith('https://')) ? url : 'https://' + url;
                    webEl.innerHTML = `<a href="${href}" target="_blank" rel="noopener noreferrer" class="text-primary text-decoration-none">${url} <i class="feather-external-link fs-11 ms-1"></i></a>`;
                } else {
                    webEl.innerText = 'N/A';
                }
            }

            let statusEl = document.getElementById('modal_view_status');
            let statusBadgeEl = document.getElementById('modal_view_status_badge');
            let isActive = (company.status === true || company.status === 1 || company.status === '1');
            let statusHtml = isActive 
                ? '<span class="badge bg-soft-success text-success">{{ __("hrms.employees.frm_status_active") }}</span>'
                : '<span class="badge bg-soft-danger text-danger">{{ __("hrms.employees.frm_status_inactive") }}</span>';
            if (statusEl) statusEl.innerHTML = statusHtml;
            if (statusBadgeEl) statusBadgeEl.innerHTML = statusHtml;
            
            let currEl = document.getElementById('modal_view_currency');
            if (currEl) currEl.innerText = company.currency || 'N/A';
            
            let tzEl = document.getElementById('modal_view_timezone');
            if (tzEl) tzEl.innerText = company.timezone || 'N/A';
            
            let countryEl = document.getElementById('modal_view_country');
            if (countryEl) countryEl.innerText = company.country || 'N/A';
            
            let stateEl = document.getElementById('modal_view_state');
            if (stateEl) stateEl.innerText = company.state || 'N/A';
            
            let cityEl = document.getElementById('modal_view_city');
            if (cityEl) cityEl.innerText = company.city || 'N/A';
            
            let zipEl = document.getElementById('modal_view_zip');
            if (zipEl) zipEl.innerText = company.postal_code || 'N/A';
            
            let addrEl = document.getElementById('modal_view_address');
            if (addrEl) addrEl.innerText = company.address || 'N/A';
            
            let logoContainer = document.getElementById('modal_view_logo_container');
            if (logoContainer) {
                if (company.logo) {
                    logoContainer.innerHTML = `<img class="img-fluid h-100 w-100 object-fit-cover" src="/storage/${company.logo}" alt="">`;
                } else {
                    let initials = getInitials(company.company_name, 'CO');
                    logoContainer.innerHTML = `<div class="avatar-text avatar-lg bg-soft-primary text-primary h-100 w-100 d-flex align-items-center justify-content-center fw-bold fs-16">${initials}</div>`;
                }
            }
        });

        // Delegated Edit Trigger
        $(document).on('click', '.btn-edit-company', function() {
            let company = JSON.parse(atob(this.dataset.company));
            
            let nameEl = document.getElementById('edit_company_name');
            if (nameEl) nameEl.value = company.company_name || '';
            
            let legalEl = document.getElementById('edit_legal_name');
            if (legalEl) legalEl.value = company.legal_name || '';
            
            let gstEl = document.getElementById('edit_gst_number');
            if (gstEl) gstEl.value = company.gst_number || '';
            
            let panEl = document.getElementById('edit_pan_number');
            if (panEl) panEl.value = company.pan_number || '';
            
            let cinEl = document.getElementById('edit_cin_number');
            if (cinEl) cinEl.value = company.cin_number || '';
            
            let regEl = document.getElementById('edit_registration_number');
            if (regEl) regEl.value = company.registration_number || '';
            
            let emailEl = document.getElementById('edit_email');
            if (emailEl) emailEl.value = company.email || '';
            
            let phoneEl = document.getElementById('edit_phone');
            if (phoneEl) phoneEl.value = company.phone || '';
            
            let webEl = document.getElementById('edit_website');
            if (webEl) webEl.value = company.website || '';
            
            let currEl = document.getElementById('edit_currency');
            if (currEl) {
                currEl.dataset.originalCurrency = (company.currency || '').toUpperCase();
                currEl.value = company.currency || '';
                $(currEl).trigger('change');
            }
            
            let tzEl = document.getElementById('edit_timezone');
            if (tzEl) {
                tzEl.value = company.timezone || '';
                $(tzEl).trigger('change');
            }
            
            let countryEl = document.getElementById('edit_country');
            if (countryEl) {
                countryEl.value = company.country || '';
                $(countryEl).trigger('change');
            }
            
            let stateEl = document.getElementById('edit_state');
            if (stateEl) {
                stateEl.value = company.state || '';
                $(stateEl).trigger('change');
            }
            
            let cityEl = document.getElementById('edit_city');
            if (cityEl) {
                cityEl.value = company.city || '';
                $(cityEl).trigger('change');
            }
            
            let zipEl = document.getElementById('edit_postal_code');
            if (zipEl) zipEl.value = company.postal_code || '';
            
            let addrEl = document.getElementById('edit_address');
            if (addrEl) addrEl.value = company.address || '';
            
            let statusSelect = document.getElementById('edit_status');
            if (statusSelect) {
                statusSelect.value = (company.status === true || company.status === 1 || company.status === '1') ? '1' : '0';
                $(statusSelect).trigger('change');
            }
            
            let previewImg = document.getElementById('edit_logo_preview');
            if (previewImg) {
                previewImg.src = company.logo ? '/storage/' + company.logo : '/assets/images/avatar/1.png';
            }
            
            let form = document.getElementById('company_edit_form');
            if (form) {
                form.action = '/hrms/org/company/update/' + company.id;
            }

            let companyIdInput = document.getElementById('edit_company_id');
            if (companyIdInput) {
                companyIdInput.value = company.id || '';
            }
        });
    })();
</script>
@endpush

<!-- View Company Modal -->
<div class="modal fade" id="viewCompanyModal" tabindex="-1" aria-labelledby="viewCompanyModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-soft-primary text-primary py-3">
                <h5 class="modal-title fw-bold" id="viewCompanyModalLabel"><i class="feather-info me-2"></i>{{ __('hrms.org.legal_entity_details') }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="d-flex align-items-center gap-3 border-bottom pb-3 mb-4">
                    <div id="modal_view_logo_container" class="avatar-image avatar-xl rounded-3 border border-2 border-white shadow-sm overflow-hidden" style="width: 64px; height: 64px;">
                        <!-- Dynamically generated -->
                    </div>
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <h4 class="mb-1 fw-bold text-dark" id="modal_view_company_name"></h4>
                            <span id="modal_view_status_badge"></span>
                        </div>
                        <span class="fs-12 text-muted" id="modal_view_legal_name"></span>
                    </div>
                </div>
                
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="p-3 border rounded-3 bg-light-soft h-100" style="background-color: #f8fafc;">
                            <span class="fs-11 fw-semibold text-muted text-uppercase d-block mb-2 text-primary">{{ __('hrms.org.registration_info') }}</span>
                            <div class="mb-2"><strong class="fs-12 text-muted">{{ __('hrms.org.gst') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_gst"></span></div>
                            <div class="mb-2"><strong class="fs-12 text-muted">{{ __('hrms.org.pan') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_pan"></span></div>
                            <div class="mb-2"><strong class="fs-12 text-muted">{{ __('hrms.org.cin') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_cin"></span></div>
                            <div class="mb-0"><strong class="fs-12 text-muted">{{ __('hrms.org.reg_no') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_reg"></span></div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="p-3 border rounded-3 bg-light-soft h-100" style="background-color: #f8fafc;">
                            <span class="fs-11 fw-semibold text-muted text-uppercase d-block mb-2 text-primary">{{ __('hrms.org.contact_locale') }}</span>
                            <div class="mb-2"><strong class="fs-12 text-muted">{{ __('hrms.org.email') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_email"></span></div>
                            <div class="mb-2"><strong class="fs-12 text-muted">{{ __('hrms.org.phone') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_phone"></span></div>
                            <div class="mb-2"><strong class="fs-12 text-muted">{{ __('hrms.org.website') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_website"></span></div>
                            <div class="mb-2"><strong class="fs-12 text-muted">{{ __('hrms.org.status') }}:</strong> <span id="modal_view_status"></span></div>
                            <div class="mb-2"><strong class="fs-12 text-muted">{{ __('hrms.org.currency') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_currency"></span></div>
                            <div class="mb-0"><strong class="fs-12 text-muted">{{ __('hrms.org.timezone') }}:</strong> <span class="fs-13 text-dark fw-bold text-truncate d-inline-block align-bottom" style="max-width: 200px;" id="modal_view_timezone"></span></div>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="p-3 border rounded-3 bg-light-soft" style="background-color: #f8fafc;">
                            <span class="fs-11 fw-semibold text-muted text-uppercase d-block mb-2 text-primary">{{ __('hrms.org.location_details') }}</span>
                            <div class="row g-2">
                                <div class="col-sm-3"><strong class="fs-12 text-muted">{{ __('hrms.org.country') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_country"></span></div>
                                <div class="col-sm-3"><strong class="fs-12 text-muted">{{ __('hrms.org.state') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_state"></span></div>
                                <div class="col-sm-3"><strong class="fs-12 text-muted">{{ __('hrms.org.city') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_city"></span></div>
                                <div class="col-sm-3"><strong class="fs-12 text-muted">{{ __('hrms.org.zip_code') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_zip"></span></div>
                                <div class="col-12 mt-2 pt-2 border-top"><strong class="fs-12 text-muted">{{ __('hrms.org.full_address') }}:</strong> <span class="fs-13 text-dark fw-bold" id="modal_view_address"></span></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <x-ui.button variant="secondary" data-bs-dismiss="modal">{{ __('hrms.common.close') }}</x-ui.button>
            </div>
        </div>
    </div>
</div>

<!-- Add Company Modal -->
<div class="modal fade" id="addCompanyModal" tabindex="-1" aria-labelledby="addCompanyModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="addCompanyModalLabel"><i class="feather-plus me-2 text-primary"></i>{{ __('hrms.org.add_legal_entity') }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="{{ route('hrms.company.store') }}" method="POST" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="form_mode" value="add_company">
                <div class="modal-body p-4 hrms-entity-form">
                    @include('modules.hrms.org-structure.company-form-fields', ['mode' => 'add'])
                </div>
                <div class="modal-footer bg-light py-2">
                    <x-ui.button variant="secondary" data-bs-dismiss="modal">{{ __('hrms.common.close') }}</x-ui.button>
                    <x-ui.button type="submit" variant="primary">{{ __('hrms.org.save_entity') }}</x-ui.button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Company Modal -->
<div class="modal fade" id="editCompanyModal" tabindex="-1" aria-labelledby="editCompanyModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="editCompanyModalLabel"><i class="feather-edit me-2 text-primary"></i>{{ __('hrms.org.edit_legal_entity') }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="company_edit_form" method="POST" action="{{ old('form_mode') === 'edit_company' && old('edit_company_id') ? route('hrms.company.update', ['company' => old('edit_company_id')]) : '' }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="form_mode" value="edit_company">
                <input type="hidden" name="edit_company_id" id="edit_company_id" value="{{ old('edit_company_id') }}">
                <div class="modal-body p-4 hrms-entity-form">
                    @include('modules.hrms.org-structure.company-form-fields', ['mode' => 'edit'])
                </div>
                <div class="modal-footer bg-light py-2">
                    <x-ui.button variant="secondary" data-bs-dismiss="modal">{{ __('hrms.common.close') }}</x-ui.button>
                    <x-ui.button type="submit" variant="primary">{{ __('hrms.org.update_entity') }}</x-ui.button>
                </div>
            </form>
        </div>
    </div>
</div>

@push('scripts')
<script>
    (function () {
        function syncCompanyCurrencyWarning(selectEl) {
            if (!selectEl) return;
            var prefix = selectEl.id === 'edit_currency' ? 'edit' : 'add';
            var warningEl = document.getElementById(prefix + '_currency_rate_warning');
            var form = selectEl.closest('form');
            var submitBtn = form ? form.querySelector('button[type="submit"]') : null;
            var selectedOpt = selectEl.options[selectEl.selectedIndex];
            var selectedCode = (selectEl.value || '').toUpperCase();
            var hasRate = !selectedCode || (selectedOpt ? selectedOpt.getAttribute('data-has-rate') === '1' : true);
            var origCode = (selectEl.dataset.originalCurrency || '').toUpperCase();
            var isUnchangedEdit = prefix === 'edit' && origCode !== '' && selectedCode === origCode;

            if (warningEl) {
                warningEl.classList.toggle('d-none', hasRate);
            }
            if (submitBtn) {
                submitBtn.disabled = !hasRate && !isUnchangedEdit;
            }
        }

        if (typeof jQuery !== 'undefined') {
            jQuery(document).on('change', '#add_currency, #edit_currency', function () {
                syncCompanyCurrencyWarning(this);
            });
            jQuery('#addCompanyModal').on('shown.bs.modal', function () {
                syncCompanyCurrencyWarning(document.getElementById('add_currency'));
            });
        }
        document.addEventListener('DOMContentLoaded', function () {
            syncCompanyCurrencyWarning(document.getElementById('add_currency'));
        });
    })();
</script>
@endpush

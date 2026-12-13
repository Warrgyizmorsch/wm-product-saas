@extends('layouts.duralux')

@section('title', __('hrms.employees.my_profile') . ' | SaaS ERP')
@section('page-title', __('hrms.employees.my_profile'))
@section('breadcrumb', __('hrms.employees.account') . ' / ' . __('hrms.employees.my_profile'))

@php
    $rawTab = request('tab', request('active_tab', session('active_tab')));
    $activeTabName = $rawTab ? str_replace(['#', '-pane', 'tab-'], '', $rawTab) : 'overview';
@endphp

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button href="{{ route('account.settings') }}" variant="secondary" icon="feather-settings">
            {{ __('hrms.employees.account_settings') }}
        </x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel bg-white p-4 rounded shadow-sm">

        <!-- Notification Banners -->
        @if (session('success'))
            <x-ui.toast :auto="true" type="success" :title="session('success')" />
            <x-ui.alert variant="success" icon="feather-check-circle" class="mb-4" dismissible>
                {{ session('success') }}
            </x-ui.alert>
        @endif

        @if ($errors->any())
            <x-ui.toast :auto="true" type="error" :title="$errors->first()" />
            <x-ui.alert variant="danger" icon="feather-alert-triangle" class="mb-4" dismissible>
                <ul class="mb-0 ps-3">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-ui.alert>
        @endif

        <!-- Profile Details Header Grid -->
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4 pb-3 border-bottom">
            <div class="d-flex align-items-center gap-3">
                <div class="profile-avatar-container flex-shrink-0" style="width: 72px; height: 72px;">
                    @if($employee && $employee->photo)
                        <img src="{{ asset('storage/' . $employee->photo) }}" alt="{{ $employee->display_name }}" class="rounded-circle shadow-sm" style="width: 72px; height: 72px; min-width: 72px; min-height: 72px; max-width: 72px; max-height: 72px; object-fit: cover; border: 3px solid #e2e8f0; display: block;" onerror="this.onerror=null; this.src='/assets/images/avatar/default.png';">
                    @else
                        <img src="{{ $user->avatar_url }}" alt="{{ $user->name }}" class="rounded-circle shadow-sm" style="width: 72px; height: 72px; min-width: 72px; min-height: 72px; max-width: 72px; max-height: 72px; object-fit: cover; border: 3px solid #e2e8f0; display: block;" onerror="this.onerror=null; this.src='/assets/images/avatar/default.png';">
                    @endif
                </div>
                <div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                        <h4 class="fw-bold text-dark mb-0">{{ $employee ? $employee->display_name : $user->name }}</h4>
                        <x-ui.badge soft variant="success">{{ __('hrms.common.active') }}</x-ui.badge>
                        <x-ui.badge soft variant="primary">{{ __($user->primaryRole?->name ?? ucfirst($user->role ?: 'User')) }}</x-ui.badge>
                        @if ($tenant)
                            <x-ui.badge soft variant="info">
                                <i class="feather-briefcase me-1"></i>{{ $tenant->name }}
                            </x-ui.badge>
                        @endif
                    </div>
                    <p class="text-muted fs-13 mb-0">
                        @if($employee)
                            @if($employee->employee_id)
                                <span><i class="feather-tag me-1"></i><code class="fs-13 fw-bold">{{ $employee->employee_id }}</code></span>
                                <span class="ms-2">&bull; </span>
                            @endif
                            @if($employee->job_title)
                                <span><i class="feather-briefcase me-1"></i>{{ $employee->job_title }}</span>
                                <span class="ms-2">&bull; </span>
                            @endif
                        @endif
                        <span><i class="feather-mail me-1"></i>{{ $employee && $employee->office_email ? $employee->office_email : $user->email }}</span>
                        @if ($employee && $employee->personal_mobile_number)
                            <span class="ms-2">&bull; <i class="feather-phone me-1"></i>{{ $employee->personal_mobile_number }}</span>
                        @elseif ($user->effective_phone)
                            <span class="ms-2">&bull; <i class="feather-phone me-1"></i>{{ $user->effective_phone }}</span>
                        @endif
                        @if ($employee && $employee->department)
                            <span class="ms-2">&bull; <i class="feather-layers me-1"></i>{{ $employee->department->name }}</span>
                        @elseif ($user->department)
                            <span class="ms-2">&bull; <i class="feather-layers me-1"></i>{{ $user->department->name }}</span>
                        @endif
                        <span class="ms-2">&bull; <i class="feather-hash me-1"></i>{{ __('hrms.employees.lbl_user_id') }}: #{{ $user->id }}</span>
                    </p>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <x-ui.button type="button" variant="light-brand" icon="feather-edit" data-bs-toggle="modal" data-bs-target="#editProfileModal">
                    {{ __('hrms.employees.edit_profile') }}
                </x-ui.button>
            </div>
        </div>

        <!-- TAB NAVIGATION -->
        <x-ui.horizontal-tabs id="profileTabs" :tabs="[
                ['id' => 'tab-overview', 'label' => __('hrms.employees.tab_overview'), 'active' => ($activeTabName === 'overview'), 'icon' => 'feather-user'],
                ['id' => 'tab-security', 'label' => __('hrms.employees.tab_security'), 'active' => ($activeTabName === 'security'), 'icon' => 'feather-lock'],
                ['id' => 'tab-activity', 'label' => __('hrms.employees.tab_activity'), 'active' => ($activeTabName === 'activity'), 'icon' => 'feather-activity']
            ]" :syncUrl="true" />

            <!-- TAB CONTENT CONTAINER -->
            <div class="tab-content mt-5">

                <!-- 1. OVERVIEW TAB -->
                <div class="tab-pane fade {{ $activeTabName === 'overview' ? 'show active' : '' }}" id="tab-overview" role="tabpanel" aria-labelledby="tab-overview-tab">
                    <x-ui.odoo-form-ui type="sheet">
                        <div class="row g-4 mb-4">
                            <!-- Left Column: Personal & Account Details -->
                            <div class="col-md-6 border-end">
                                <h6 class="fw-bold text-dark mb-3">
                                    <i class="feather-user text-primary me-2"></i>{{ __('hrms.employees.personal_account_details') }}
                                </h6>
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.full_name')" name="view_name" :value="$user->name" :readonly="true" />
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.email_address')" name="view_email" :value="$user->email" :readonly="true" />
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.phone_mobile')" name="view_phone" :value="$user->effective_phone ?: __('hrms.common.not_set')" :readonly="true" />
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.assigned_role')" name="view_role" :value="$user->primaryRole?->name ?? ucfirst($user->role ?: 'User')" :readonly="true" />
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.system_user_id')" name="view_id" :value="'#' . $user->id" :readonly="true" />
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.registered_on')" name="view_registered" :value="$user->created_at ? $user->created_at->format('M d, Y h:i A') : __('hrms.common.na')" :readonly="true" />
                            </div>

                            <!-- Right Column: Organization Context -->
                            <div class="col-md-6">
                                <h6 class="fw-bold text-dark mb-3">
                                    <i class="feather-briefcase text-primary me-2"></i>{{ __('hrms.employees.org_context') }}
                                </h6>
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.tenant_workspace')" name="view_tenant" :value="$tenant?->name ?? 'Default Tenant'" :readonly="true" />
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.tenant_identifier')" name="view_slug" :value="$tenant?->slug ?? 'default'" :readonly="true" />
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.company')" name="view_company" :value="($employee?->company?->company_name ?? $user->company?->company_name) ?? __('hrms.employees.default_company')" :readonly="true" />
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.branch')" name="view_branch" :value="($employee?->branch?->branch_name ?? $user->branch?->branch_name) ?? __('hrms.employees.default_branch')" :readonly="true" />
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.tbl_department')" name="view_department" :value="($employee?->department?->name ?? $user->department?->name) ?? __('hrms.employees.not_assigned')" :readonly="true" />
                                <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.subscription_plan')" name="view_plan" :value="ucfirst($tenant?->plan ?? 'Enterprise')" :readonly="true" />
                            </div>
                        </div>

                        <!-- Bottom Section: Regional & System Preferences -->
                        <div class="border-top pt-4 mt-3">
                            <h6 class="fw-bold text-dark mb-3">
                                <i class="feather-globe text-primary me-2"></i>{{ __('hrms.employees.regional_system_preferences') }}
                            </h6>
                            <div class="row g-4">
                                <div class="col-md-6 border-end">
                                    <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.system_timezone')" name="view_timezone" :value="$tenant?->timezone ?? config('app.timezone', 'UTC')" :readonly="true" />
                                    <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.system_language')" name="view_locale" :value="strtoupper($tenant?->locale ?? config('app.locale', 'en'))" :readonly="true" />
                                </div>
                                <div class="col-md-6">
                                    <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.default_currency')" name="view_currency" :value="$tenant?->settings['currency'] ?? 'INR (₹)'" :readonly="true" />
                                    <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.financial_year')" name="view_fy" :value="$tenant?->settings['financial_year'] ?? '2026-2027'" :readonly="true" />
                                </div>
                            </div>
                        </div>
                    </x-ui.odoo-form-ui>
                </div>

                <!-- 2. SECURITY & PASSWORD TAB -->
                <div class="tab-pane fade {{ $activeTabName === 'security' ? 'show active' : '' }}" id="tab-security" role="tabpanel" aria-labelledby="tab-security-tab">
                    <div class="row g-4">
                        <div class="col-lg-7">
                            <x-ui.odoo-form-ui type="sheet">
                                <h5 class="fw-bold text-dark mb-4 pb-2 border-bottom">
                                    <i class="feather-key text-primary me-2"></i>{{ __('hrms.security.change_password') }}
                                </h5>

                                <form action="{{ route('profile.password.update') }}" method="POST">
                                    @csrf
                                    @method('PUT')

                                    <x-ui.odoo-form-ui type="input" inputType="password" :label="__('hrms.security.current_password')" name="current_password" id="current_password_alt" :placeholder="__('hrms.security.enter_current_password')" :required="true" :error-text="$errors->first('current_password')" />

                                    <x-ui.odoo-form-ui type="input" inputType="password" :label="__('hrms.security.new_password')" name="password" id="password_alt" :placeholder="__('hrms.security.minimum_8_chars')" :required="true" :helperText="__('hrms.security.password_min_length')" :error-text="$errors->first('password')" />

                                    <x-ui.odoo-form-ui type="input" inputType="password" :label="__('hrms.security.confirm_password')" name="password_confirmation" id="password_confirmation_alt" :placeholder="__('hrms.security.repeat_new_password')" :required="true" />

                                    <div class="d-flex justify-content-end mt-4">
                                        <x-ui.button type="submit" variant="primary" icon="feather-save">
                                            {{ __('hrms.security.update_password') }}
                                        </x-ui.button>
                                    </div>
                                </form>
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="col-lg-5">
                            <div class="bg-light p-4 rounded border">
                                <h6 class="fw-bold text-dark mb-3">
                                    <i class="feather-shield text-primary me-2"></i>{{ __('hrms.security.session_security_info') }}
                                </h6>
                                <div class="d-flex align-items-start gap-3 mb-4">
                                    <div class="p-2 rounded-circle bg-soft-success text-success">
                                        <i class="feather-monitor fs-20"></i>
                                    </div>
                                    <div>
                                        <div class="fw-bold text-dark fs-14">{{ __('hrms.security.current_session') }}</div>
                                        <div class="text-muted fs-12">{{ __('hrms.security.ip_label') }}: {{ request()->ip() }}</div>
                                        <div class="text-muted fs-11 mt-1 text-truncate" style="max-width: 260px;" title="{{ request()->userAgent() }}">
                                            {{ request()->userAgent() }}
                                        </div>
                                    </div>
                                </div>
                                <div class="alert alert-soft-primary border-0 fs-12 mb-0">
                                    <div class="fw-bold mb-1"><i class="feather-info me-1"></i>{{ __('hrms.security.password_guidelines') }}</div>
                                    <ul class="mb-0 ps-3">
                                        <li>{{ __('hrms.security.guideline_min_chars') }}</li>
                                        <li>{{ __('hrms.security.guideline_mix_chars') }}</li>
                                        <li>{{ __('hrms.security.guideline_reuse') }}</li>
                                    </ul>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 3. ACTIVITY & SESSIONS TAB -->
                <div class="tab-pane fade {{ $activeTabName === 'activity' ? 'show active' : '' }}" id="tab-activity" role="tabpanel" aria-labelledby="tab-activity-tab">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold text-dark mb-0">{{ __('hrms.security.recent_activity') }}</h5>
                    </div>

                    @if ($recentActivity->isNotEmpty())
                        <div class="table-responsive">
                            <x-ui.odoo-form-ui type="table">
                                <thead>
                                    <tr>
                                        <th style="width: 30%">{{ __('hrms.security.action') }}</th>
                                        <th style="width: 40%">{{ __('hrms.security.target_scope') }}</th>
                                        <th style="width: 30%">{{ __('hrms.security.timestamp') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($recentActivity as $log)
                                        <tr>
                                            <td>
                                                <x-ui.badge soft variant="primary" class="fw-bold">
                                                    {{ __(ucwords(str_replace(['.', '_'], ' ', $log->action))) }}
                                                </x-ui.badge>
                                            </td>
                                            <td class="fs-13 text-muted">
                                                {{ class_basename($log->subject_type ?: 'System') }}
                                                @if ($log->subject_id)
                                                    #{{ $log->subject_id }}
                                                @endif
                                            </td>
                                            <td class="fs-12 text-muted">
                                                {{ $log->created_at ? $log->created_at->format('d M, Y h:i A') : __('hrms.common.na') }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </x-ui.odoo-form-ui>
                        </div>
                    @else
                        <div class="p-4 text-center border rounded bg-light text-muted fs-13">
                            <i class="feather-info me-2 text-primary"></i>{{ __('hrms.security.no_recent_activity') }}
                        </div>
                    @endif
                </div>

            </div>

            <!-- Edit Profile Modal -->
            <x-ui.modal id="editProfileModal" :title="__('hrms.employees.edit_profile')" :centered="true">
                <form action="{{ route('profile.update') }}" method="POST" enctype="multipart/form-data" id="editProfileForm">
                    @csrf
                    @method('PUT')

                    <x-ui.odoo-form-ui type="sheet">
                        <x-ui.odoo-form-ui type="input" :label="__('hrms.employees.full_name')" name="name" id="edit_name" :value="old('name', $user->name)" :required="true" :error-text="$errors->first('name')" />

                        <x-ui.odoo-form-ui type="input" inputType="email" :label="__('hrms.employees.email_address')" name="email" id="edit_email" :value="old('email', $user->email)" :required="true" :error-text="$errors->first('email')" />

                        <x-ui.odoo-form-ui type="input" inputType="tel" :label="__('hrms.employees.phone_mobile')" name="phone" id="edit_phone" :value="old('phone', $user->effective_phone)" placeholder="+91 9876543210" :error-text="$errors->first('phone')" />

                        <x-ui.odoo-form-ui type="file" :label="__('hrms.employees.profile_photo')" name="avatar" id="edit_avatar" :placeholder="__('hrms.employees.photo_placeholder')" :error-text="$errors->first('avatar')" />
                    </x-ui.odoo-form-ui>
                </form>

                <x-slot name="footer">
                    <x-ui.button type="button" variant="secondary" data-bs-dismiss="modal">
                        {{ __('hrms.common.cancel') }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" icon="feather-save" onclick="document.getElementById('editProfileForm').submit();">
                        {{ __('hrms.common.save_changes') }}
                    </x-ui.button>
                </x-slot>
            </x-ui.modal>

    </div>
@endsection

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            $('.modal').each(function() {
                $(this).appendTo('body');
            });

            const urlParams = new URLSearchParams(window.location.search);
            const activeTab = urlParams.get('tab');
            if (activeTab) {
                const tabEl = document.querySelector(`#tab-${activeTab}-tab`) || document.querySelector(`#${activeTab}-tab`);
                if (tabEl) {
                    const tab = new bootstrap.Tab(tabEl);
                    tab.show();
                }
            }
        });
    </script>
@endpush

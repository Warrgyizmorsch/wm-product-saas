<?php

namespace App\Domains\Platform\Controllers;

use App\Domains\Platform\Models\Plan;
use App\Domains\Platform\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TenantController extends Controller
{
    public function __construct(
        private readonly TenantService $tenants,
    ) {
    }

    public function index(): View
    {
        $this->authorize('viewAny', Tenant::class);

        return view('modules.platform.tenants.index', [
            'tenants' => $this->tenants->all(),
            'summary' => $this->tenants->summary(),
            'planOptions' => $this->planOptions(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Tenant::class);

        return view('modules.platform.tenants.create', [
            'tenant' => new Tenant(),
            'planOptions' => $this->planOptions(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Tenant::class);

        $tenant = $this->tenants->create($this->validated($request));

        $user = $request->user();
        $canSwitchTenant = $user !== null && (
            $user->tenant_id === null
            || app(\App\Services\Access\AccessService::class)->hasRole($user, 'super_admin')
            || app(\App\Services\Access\AccessService::class)->holdsPlatformAdminRole($user)
            || (int) $user->tenant_id === (int) $tenant->id
        );

        if ($canSwitchTenant && $tenant->hasModule('hrms')) {
            $request->session()->put('tenant_slug', $tenant->slug);
            $request->session()->forget(['company_id', 'branch_id']);

            return redirect()
                ->route('hrms.org.index', ['tab' => 'legal-entities'])
                ->with('success', 'Tenant '.$tenant->name.' created successfully. Organization structure and legal entity initialized.');
        }

        return redirect()
            ->route('platform.tenants.index')
            ->with('success', 'Tenant '.$tenant->name.' created successfully.');
    }

    public function edit(Tenant $tenant): View
    {
        $this->authorize('view', $tenant);

        return view('modules.platform.tenants.edit', [
            'tenant' => $tenant,
            'planOptions' => $this->planOptions(),
        ]);
    }

    public function update(Request $request, Tenant $tenant): RedirectResponse
    {
        $this->authorize('update', $tenant);

        $this->tenants->update($tenant, $this->validated($request, $tenant));

        return redirect()
            ->route('platform.tenants.index')
            ->with('success', 'Tenant '.$tenant->name.' updated successfully.');
    }

    public function status(Request $request, Tenant $tenant): RedirectResponse
    {
        $this->authorize('updateStatus', $tenant);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([Tenant::STATUS_ACTIVE, Tenant::STATUS_SUSPENDED])],
        ]);

        // The console runs with no current tenant, but a super admin whose account
        // belongs to a tenant would lock themselves out of their own workspace.
        if ($validated['status'] === Tenant::STATUS_SUSPENDED && (int) $request->user()->tenant_id === $tenant->id) {
            return redirect()
                ->route('platform.tenants.index')
                ->with('error', "You can't suspend {$tenant->name}: your own account belongs to it.");
        }

        $this->tenants->updateStatus($tenant, $validated['status']);

        return redirect()
            ->route('platform.tenants.index')
            ->with('success', 'Tenant '.$tenant->name.' marked '.$validated['status'].'.');
    }

    private function planOptions(): \Illuminate\Support\Collection
    {
        return Plan::query()->where('is_active', true)->orderBy('sort_order')->get();
    }

    private function validated(Request $request, ?Tenant $tenant = null): array
    {
        $tenantId = $tenant?->id;

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => [
                'nullable',
                'string',
                'max:255',
                'alpha_dash',
                Rule::unique('tenants', 'slug')->ignore($tenantId),
            ],
            'domain' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('tenants', 'domain')->ignore($tenantId),
            ],
            'billing_email' => ['nullable', 'email', 'max:255'],
            'status' => ['required', 'string', Rule::in(array_keys(Tenant::statuses()))],
            'plan' => ['required', 'string', Rule::in(array_keys(Tenant::plans()))],
            'plan_id' => ['nullable', 'integer', Rule::exists('plans', 'id')],
            'subscription_status' => ['required', 'string', Rule::in(array_keys(Tenant::subscriptionStatuses()))],
            'max_users' => ['nullable', 'integer', 'min:1'],
            'max_storage_mb' => ['nullable', 'integer', 'min:1'],
            'trial_ends_at' => ['nullable', 'date'],
            'plan_started_at' => ['nullable', 'date'],
            'plan_expires_at' => ['nullable', 'date', 'after_or_equal:plan_started_at'],
            'timezone' => ['required', 'string', 'max:100'],
            'locale' => ['required', 'string', 'max:10'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'logo_full' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,svg', 'max:2048'],
            'logo_abbr' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,svg', 'max:2048'],
            'branch' => ['nullable', 'string', 'max:255'],
            'currency' => [
                'nullable',
                'string',
                'max:10',
                function (string $attribute, mixed $value, \Closure $fail) use ($tenant, $tenantId): void {
                    $code = strtoupper(trim((string) $value));
                    if ($code === '') {
                        return;
                    }
                    $existingCode = strtoupper((string) ($tenant?->settings['currency'] ?? ''));
                    if ($tenant !== null && $code === $existingCode) {
                        return;
                    }
                    if (! currency_has_rate($code, $tenantId)) {
                        $fail(__('ui.currency_rate_missing_validation', ['code' => $code]));
                    }
                },
            ],
            'financial_year' => ['nullable', 'string', 'max:50'],
            'owner_name' => [$tenant ? 'nullable' : 'required_with:owner_email', 'nullable', 'string', 'max:255'],
            'owner_email' => [$tenant ? 'nullable' : 'required_with:owner_name', 'nullable', 'email', 'max:255'],
            'owner_password' => [$tenant ? 'nullable' : 'required_with:owner_email', 'nullable', 'string', 'min:8', 'confirmed'],
        ]);
    }
}

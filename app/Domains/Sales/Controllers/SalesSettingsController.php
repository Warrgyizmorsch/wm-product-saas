<?php

namespace App\Domains\Sales\Controllers;

use App\Http\Controllers\Controller;
use App\Services\Access\AccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SalesSettingsController extends Controller
{
    private function authorizeSettingsManage(Request $request): void
    {
        $user = $request->user() ?? auth()->user();
        $access = app(AccessService::class);

        if (
            !$user || (
                !$user->is_super_admin
                && !$user->hasRole('super_admin')
                && !$user->can('platform.settings.manage')
                && !$access->allows($user, 'platform.settings.manage', ['tenant_id' => $user->tenant_id])
            )
        ) {
            abort(403, 'Unauthorized. Managing sales settings requires platform.settings.manage permission.');
        }
    }

    public function index(Request $request): View
    {
        $this->authorizeSettingsManage($request);

        $tenant = tenant();
        $settings = is_array($tenant?->settings) ? $tenant->settings : [];
        $invoicingPolicy = $settings['invoicing_policy'] ?? 'both';

        return view('modules.sales.settings.index', [
            'tenant' => $tenant,
            'settings' => $settings,
            'invoicingPolicy' => $invoicingPolicy,
        ]);
    }

    public function updateInvoicingPolicy(Request $request): RedirectResponse
    {
        $this->authorizeSettingsManage($request);

        $validated = $request->validate([
            'invoicing_policy' => ['required', 'string', 'in:sales_order,dispatch_order,both'],
        ]);

        $tenant = tenant();
        if (!$tenant) {
            return redirect()->back()->with('error', 'Tenant context not found.');
        }

        $currentSettings = is_array($tenant->settings) ? $tenant->settings : [];
        $currentSettings['invoicing_policy'] = $validated['invoicing_policy'];

        $tenant->update(['settings' => $currentSettings]);

        return redirect()->route('sales.settings.index')
            ->with('success', 'Sales Invoicing Policy settings updated successfully.');
    }
}

<?php

namespace App\Domains\Sales\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Access\AccessService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;

class SalesSettingsApiController extends Controller
{
    private function hasSettingsManagePermission(Request $request): bool
    {
        $user = $request->user();
        if (!$user) {
            return false;
        }

        $access = app(AccessService::class);

        return (bool) (
            $user->is_super_admin
            || $user->hasRole('super_admin')
            || $user->can('platform.settings.manage')
            || $access->allows($user, 'platform.settings.manage', ['tenant_id' => $user->tenant_id])
        );
    }

    /**
     * GET /api/sales/settings
     * Get tenant Sales & Invoicing policy settings.
     */
    public function index(Request $request): JsonResponse
    {
        if (!$this->hasSettingsManagePermission($request)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Managing sales settings requires platform.settings.manage permission.',
            ], 403);
        }
        $tenant = tenant();
        $settings = is_array($tenant?->settings) ? $tenant->settings : [];

        return response()->json([
            'success' => true,
            'data'    => [
                'invoicing_policy' => $settings['invoicing_policy'] ?? 'both',
                'raw_settings'     => $settings,
            ],
        ]);
    }

    /**
     * POST /api/sales/settings
     * Update tenant Sales invoicing policy.
     */
    public function update(Request $request): JsonResponse
    {
        if (!$this->hasSettingsManagePermission($request)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Managing sales settings requires platform.settings.manage permission.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'invoicing_policy' => ['required', 'string', 'in:sales_order,dispatch_order,both'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $tenant = tenant();
        if (!$tenant) {
            return response()->json(['success' => false, 'message' => 'Tenant context not found.'], 404);
        }

        $currentSettings = is_array($tenant->settings) ? $tenant->settings : [];
        $currentSettings['invoicing_policy'] = $request->input('invoicing_policy');

        $tenant->update(['settings' => $currentSettings]);

        return response()->json([
            'success' => true,
            'message' => 'Sales Invoicing Policy updated successfully.',
            'data'    => [
                'invoicing_policy' => $currentSettings['invoicing_policy'],
            ],
        ]);
    }
}

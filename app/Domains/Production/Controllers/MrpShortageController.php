<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Production\Services\JointProductPlanningService;
use App\Domains\Production\Services\MrpShortageService;
use App\Domains\Sales\Models\MaterialRequirement;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class MrpShortageController extends Controller
{
    public function __construct(
        private readonly MrpShortageService $mrpShortageService,
        private readonly JointProductPlanningService $jointPlanning,
    ) {}

    private function checkPermission(string|array $permissions): void
    {
        $user = auth()->user();
        if (!$user) {
            abort(401);
        }
        if ($user->is_super_admin ?? false) {
            return;
        }

        $access = app(\App\Services\Access\AccessService::class);
        $perms = (array) $permissions;
        foreach ($perms as $perm) {
            if ($user->can($perm) || $access->allows($user, $perm, ['tenant_id' => $user->tenant_id])) {
                return;
            }
        }

        abort(403, 'Unauthorized action.');
    }

    /**
     * Display MRP Multi-Level BOM Explosion & Net Shortage Planning screen.
     */
    public function index(Request $request): View
    {
        $this->checkPermission(['inventory.warehouses.manage', 'inventory.material_requirements.view', 'production.plans.view']);

        $tenantId = require_tenant_id();

        // Load Products & Warehouses for manual selection
        $products = Product::where('tenant_id', $tenantId)
            ->sellable()
            ->orderBy('name')
            ->get();

        $warehouses = Warehouse::where('tenant_id', $tenantId)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        $defaultWarehouseId = $warehouses->firstWhere('is_default', true)?->id ?? $warehouses->first()?->id;

        // Load Pending Material Requirements (MRs)
        $pendingMrs = $this->mrpShortageService->getPendingMaterialRequirements($tenantId);

        // Warehouse filter: null = All Warehouses (consolidated across all stores)
        $selectedWarehouseId = $request->has('warehouse_id') && $request->input('warehouse_id') !== ''
            ? (int) $request->input('warehouse_id')
            : null;

        // Automatically gather demand from ALL pending Material Requisitions (MRs).
        // Joint products are planned on their own tab (one run per input material), never as separate demands here.
        $demandInputs = [];
        foreach ($pendingMrs as $mr) {
            foreach ($mr->items as $item) {
                if (!$item->product_id) continue;
                if (JointProductPlanningService::isJoint($item->product)) continue;
                $orderedQty = (float) ($item->quantity_ordered > 0 ? $item->quantity_ordered : $item->quantity);
                $demandInputs[] = [
                    'product_id' => $item->product_id,
                    'quantity' => $orderedQty,
                    'warehouse_id' => $selectedWarehouseId,
                    'source_ref' => "MR #{$mr->requirement_number}",
                ];
            }
        }

        // Run multi-level BOM explosion and shortage calculation
        $calculationResult = null;
        $currentPage = (int) $request->input('page', 1);
        $perPage = 10;
        $totalResults = 0;
        $totalPages = 1;

        if (!empty($demandInputs)) {
            $calculationResult = $this->mrpShortageService->calculateShortages(
                $demandInputs,
                $tenantId,
                $selectedWarehouseId
            );

            $allConsolidated = $calculationResult['consolidated'] ?? [];
            $totalResults = count($allConsolidated);
            $totalPages = (int) ceil($totalResults / $perPage);
            if ($totalPages < 1) $totalPages = 1;

            $offset = ($currentPage - 1) * $perPage;
            $calculationResult['consolidated'] = array_slice($allConsolidated, $offset, $perPage);
        }

        // Joint-product tab: one planned run per input material, built from the same pending Material Requirements.
        $tab = $request->input('tab') === 'joint' ? 'joint' : 'normal';
        $runSizes = (array) $request->input('run_size', []);
        $jointPlan = $this->jointPlanning->plan($tenantId, $pendingMrs, $selectedWarehouseId, $runSizes);

        return view('modules.production.mrp-shortage.index', compact(
            'products',
            'warehouses',
            'defaultWarehouseId',
            'pendingMrs',
            'selectedWarehouseId',
            'calculationResult',
            'currentPage',
            'totalPages',
            'totalResults',
            'perPage',
            'tab',
            'jointPlan'
        ));
    }

    /**
     * Form submit action to trigger MRP explosion calculation.
     */
    public function calculate(Request $request): RedirectResponse
    {
        $this->checkPermission(['inventory.warehouses.manage', 'inventory.material_requirements.view', 'production.plans.view']);

        $params = $request->only([
            'mode',
            'mr_ids',
            'product_id',
            'quantity',
            'warehouse_id'
        ]);

        return redirect()->route('inventory.mrp-shortage.index', array_filter($params));
    }

    /**
     * Action to generate consolidated Purchase Requisition (PR) for selected short items.
     */
    public function generatePr(Request $request): RedirectResponse
    {
        $this->checkPermission(['purchase.requisitions.create', 'inventory.warehouses.manage']);

        $tenantId = require_tenant_id();
        $userId = auth()->id() ?: 1;

        // Fetch default warehouse for tenant if warehouse_id is empty (e.g. All Warehouses selected)
        $defaultWh = Warehouse::where('tenant_id', $tenantId)->where('is_default', 1)->first();
        $defaultWarehouseId = $defaultWh ? $defaultWh->id : Warehouse::where('tenant_id', $tenantId)->value('id');

        $inputWhId = $request->input('warehouse_id');
        $warehouseId = !empty($inputWhId) ? (int) $inputWhId : $defaultWarehouseId;

        $request->merge([
            'warehouse_id' => $warehouseId,
        ]);

        $request->validate([
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'items' => 'required|array',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'nullable|numeric|min:0',
            'items.*.shortage_qty' => 'nullable|numeric|min:0',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        try {
            $itemsToProcure = [];
            $rawItems = $request->input('items', []);
            
            // Priority: Selected Filter Warehouse > Default Store
            $warehouseId = $request->input('warehouse_id');
            if (empty($warehouseId)) {
                $defaultWh = \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->where('is_default', 1)->first();
                $warehouseId = $defaultWh ? $defaultWh->id : \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->value('id');
            }

            foreach ($rawItems as $key => $itemData) {
                // Must be explicitly selected by checkbox
                if (empty($itemData['selected'])) {
                    continue;
                }

                $productId = (int) $itemData['product_id'];
                $inputQty = isset($itemData['quantity']) && $itemData['quantity'] !== '' ? (float) $itemData['quantity'] : null;
                $shortageQty = isset($itemData['shortage_qty']) ? (float) $itemData['shortage_qty'] : 0.0;

                // Priority: Use typed quantity if provided, otherwise fallback to net shortage quantity
                $finalQty = $inputQty !== null ? $inputQty : $shortageQty;

                if ($finalQty <= 0) {
                    continue;
                }

                $itemsToProcure[] = [
                    'product_id' => $productId,
                    'quantity' => $finalQty,
                    'unit_cost' => (float) ($itemData['unit_cost'] ?? 0.0),
                    'warehouse_id' => $warehouseId,
                ];
            }

            if (empty($itemsToProcure)) {
                return back()->with('error', 'Please select at least one item with a quantity > 0 to generate Purchase Requisition.');
            }

            $pr = $this->mrpShortageService->generateConsolidatedPr(
                $itemsToProcure,
                $tenantId,
                $userId,
                $request->input('notes')
            );

            return redirect()->route('purchase.requisitions.show', $pr->id)
                ->with('success', "Purchase Requisition {$pr->requisition_number} successfully created with " . count($itemsToProcure) . " shortage item(s)!");
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to generate Purchase Requisition: ' . $e->getMessage());
        }
    }

    /**
     * Separator stored inside the PR's single notes text. Everything before it is the system note, everything after it is
     * the user's own note. The PR pages split on it (modules/purchase/requisitions/_notes_body.blade.php), no extra column.
     */
    public const PR_USER_NOTE_MARKER = '[[user-note]]';

    /**
     * Generate PR from the "Joint product runs" tab. Same PR as generatePr(), but each line carries
     * Quantity required + Buffer + Rejection quantity = Total (the PR line quantity), and the user may add a note.
     * The old generate-pr action is left exactly as it was.
     */
    public function generateJointPr(Request $request): RedirectResponse
    {
        $this->checkPermission(['purchase.requisitions.create', 'inventory.warehouses.manage']);

        $tenantId = require_tenant_id();
        $userId = auth()->id() ?: 1;

        $defaultWh = Warehouse::where('tenant_id', $tenantId)->where('is_default', 1)->first();
        $defaultWarehouseId = $defaultWh ? $defaultWh->id : Warehouse::where('tenant_id', $tenantId)->value('id');
        $request->merge(['warehouse_id' => !empty($request->input('warehouse_id')) ? (int) $request->input('warehouse_id') : $defaultWarehouseId]);

        $request->validate([
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.required' => 'nullable|numeric|min:0',
            'items.*.buffer' => 'nullable|numeric|min:0',
            'items.*.rejection' => 'nullable|numeric|min:0',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'system_note' => 'nullable|string|max:2000',
            'notes' => 'nullable|string|max:2000',
        ]);

        $fmt = fn (float $v) => rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        $clean = fn (?string $t) => trim(str_replace(self::PR_USER_NOTE_MARKER, '', (string) $t));

        $itemsToProcure = [];
        $breakdown = [];
        foreach ($request->input('items', []) as $row) {
            $required = (float) ($row['required'] ?? 0);
            $buffer = (float) ($row['buffer'] ?? 0);
            $rejection = (float) ($row['rejection'] ?? 0);
            $total = $required + $buffer + $rejection;
            if ($total <= 0) {
                continue;
            }

            $productId = (int) $row['product_id'];
            $itemsToProcure[] = [
                'product_id' => $productId,
                'quantity' => $total,
                'unit_cost' => (float) ($row['unit_cost'] ?? 0),
                'warehouse_id' => (int) $request->input('warehouse_id'),
            ];

            // Only say something about the split when buffer or rejection was actually filled.
            if ($buffer > 0 || $rejection > 0) {
                $name = Product::where('tenant_id', $tenantId)->where('id', $productId)->value('name') ?? ('Item ' . $productId);
                $breakdown[] = "{$name}: required {$fmt($required)} + buffer {$fmt($buffer)} + rejection {$fmt($rejection)} = total {$fmt($total)}.";
            }
        }

        if (empty($itemsToProcure)) {
            return back()->with('error', 'Please enter a quantity above 0 to generate the Purchase Requisition.');
        }

        $systemNote = implode("\n", array_filter(array_merge([$clean($request->input('system_note'))], $breakdown)));
        $userNote = $clean($request->input('notes'));
        $notes = $userNote !== '' ? $systemNote . "\n" . self::PR_USER_NOTE_MARKER . "\n" . $userNote : $systemNote;

        try {
            $pr = $this->mrpShortageService->generateConsolidatedPr($itemsToProcure, $tenantId, $userId, $notes);

            return redirect()->route('purchase.requisitions.show', $pr->id)
                ->with('success', "Purchase Requisition {$pr->requisition_number} successfully created with " . count($itemsToProcure) . ' item(s)!');
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to generate Purchase Requisition: ' . $e->getMessage());
        }
    }
}

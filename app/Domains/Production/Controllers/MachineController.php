<?php

namespace App\Domains\Production\Controllers;

use App\Domains\HRMS\Models\Asset;
use App\Domains\HRMS\Models\Branch;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Production\DTO\MachineDTO;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Repositories\MachineRepositoryInterface;
use App\Domains\Production\Requests\StoreMachineRequest;
use App\Domains\Production\Requests\UpdateMachineRequest;
use App\Domains\Production\Services\MachineService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

class MachineController extends Controller
{
    public function __construct(
        private readonly MachineRepositoryInterface $repository,
        private readonly MachineService $service
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Machine::class);

        $tenantId = require_tenant_id();
        $filters = $request->only(['status', 'search', 'branch_id']);
        $machines = $this->repository->paginateAll($filters, 15)->withQueryString();
        $machines->load(['defaultWarehouse', 'company', 'branch']);
        $statuses = config('production.machine_statuses', []);
        $branches = Branch::where('tenant_id', $tenantId)->with('company:id,company_name')->orderBy('company_id')->orderBy('name')->get();
        $unregisteredMachineryAssets = $this->unregisteredMachineryAssetsQuery($tenantId)->get();

        return view('modules.production.machines.index', compact('machines', 'filters', 'statuses', 'branches', 'unregisteredMachineryAssets'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Machine::class);

        $tenantId = require_tenant_id();
        $statuses = config('production.machine_statuses', []);
        $warehouses = Warehouse::where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get(['id', 'company_id', 'branch_id', 'name', 'is_default']);
        $branches = Branch::where('tenant_id', $tenantId)->with('company:id,company_name')->orderBy('company_id')->orderBy('name')->get();

        $linkedAsset = null;
        $assetId = $request->query('asset_id');
        if ($assetId) {
            $linkedAsset = $this->unregisteredMachineryAssetsQuery($tenantId)->find((int) $assetId);
        }

        return view('modules.production.machines.create', compact('statuses', 'warehouses', 'branches', 'linkedAsset'));
    }

    public function store(StoreMachineRequest $request): RedirectResponse
    {
        Gate::authorize('create', Machine::class);

        try {
            $tenantId = require_tenant_id();
            $dto = MachineDTO::fromArray($this->moneyToBase($request->validated()));
            $assetId = $request->validated('asset_id') ? (int) $request->validated('asset_id') : null;
            $plant = $this->service->create($dto, $tenantId, $assetId);

            return redirect()
                ->route('production.plants.index')
                ->with('success', "Plant '{$plant->name}' created successfully.");
        } catch (\Exception $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }

    public function show(int $id): View
    {
        $machine = $this->repository->find($id);
        abort_if(!$machine, 404, 'Plant not found.');

        Gate::authorize('view', $machine);

        $machine->loadMissing(['defaultWarehouse', 'company', 'branch', 'asset.category']);
        $recentLogs = $machine->dailyLogs()
            ->with(['shift', 'entries.product'])
            ->orderByDesc('log_date')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return view('modules.production.machines.show', compact('machine', 'recentLogs'));
    }

    public function edit(int $id): View
    {
        $machine = $this->repository->find($id);
        abort_if(!$machine, 404, 'Plant not found.');

        Gate::authorize('update', $machine);

        $tenantId = require_tenant_id();
        $machine->loadMissing(['asset.category', 'defaultWarehouse', 'company', 'branch']);
        $statuses = config('production.machine_statuses', []);
        $warehouses = Warehouse::where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get(['id', 'company_id', 'branch_id', 'name', 'is_default']);
        $branches = Branch::where('tenant_id', $tenantId)->with('company:id,company_name')->orderBy('company_id')->orderBy('name')->get();
        $linkableAssets = $machine->isLinkedToAsset()
            ? collect()
            : $this->unregisteredMachineryAssetsQuery($tenantId)->get();

        return view('modules.production.machines.edit', compact('machine', 'statuses', 'warehouses', 'branches', 'linkableAssets'));
    }

    public function update(UpdateMachineRequest $request, int $id): RedirectResponse
    {
        $machine = $this->repository->find($id);
        abort_if(!$machine, 404, 'Plant not found.');

        Gate::authorize('update', $machine);

        try {
            $dto = MachineDTO::fromArray($this->moneyToBase($request->validated()));
            $updatedPlant = $this->service->update($id, $dto);

            return redirect()
                ->route('production.plants.index')
                ->with('success', "Plant '{$updatedPlant->name}' updated successfully.");
        } catch (\Exception $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }

    public function destroy(int $id): RedirectResponse
    {
        $machine = $this->repository->find($id);
        abort_if(!$machine, 404, 'Plant not found.');

        Gate::authorize('delete', $machine);

        try {
            $this->service->delete($id);

            return redirect()
                ->route('production.plants.index')
                ->with('success', 'Plant deleted successfully.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function linkAsset(Request $request, int $id): RedirectResponse
    {
        $machine = $this->repository->find($id);
        abort_if(!$machine, 404, 'Plant not found.');

        Gate::authorize('update', $machine);

        $validated = $request->validate([
            'asset_id' => 'required|integer|exists:assets,id',
        ]);

        try {
            $this->service->linkAsset($id, (int) $validated['asset_id'], require_tenant_id());

            return redirect()->back()->with('success', 'Fixed asset linked to this plant.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function unlinkAsset(int $id): RedirectResponse
    {
        $machine = $this->repository->find($id);
        abort_if(!$machine, 404, 'Plant not found.');

        Gate::authorize('update', $machine);

        try {
            $this->service->unlinkAsset($id, require_tenant_id());

            return redirect()->back()->with('success', 'Fixed asset unlinked from this plant.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function bulkAction(Request $request): RedirectResponse
    {
        $action = $request->input('action');
        $ids = $request->input('ids');

        if (empty($ids) || !is_array($ids)) {
            return redirect()->back()->with('error', 'No plants selected.');
        }

        $tenantId = require_tenant_id();
        $machines = Machine::whereIn('id', $ids)->where('tenant_id', $tenantId)->get();

        $successCount = 0;
        $failedCount = 0;

        foreach ($machines as $machine) {
            try {
                if ($action === 'delete') {
                    if (!auth()->user()->can('delete', $machine)) {
                        $failedCount++;
                        continue;
                    }
                    $this->service->delete($machine->id);
                    $successCount++;
                } elseif (in_array($action, ['activate', 'deactivate', 'maintenance'], true)) {
                    if (!auth()->user()->can('update', $machine)) {
                        $failedCount++;
                        continue;
                    }
                    $statusMap = [
                        'activate' => Machine::STATUS_ACTIVE,
                        'deactivate' => Machine::STATUS_INACTIVE,
                        'maintenance' => Machine::STATUS_UNDER_MAINTENANCE,
                    ];
                    $machine->update(['status' => $statusMap[$action]]);
                    $successCount++;
                } else {
                    return redirect()->back()->with('error', 'Invalid action');
                }
            } catch (\Exception $e) {
                $failedCount++;
            }
        }

        $verb = match ($action) {
            'delete' => 'deleted',
            'activate' => 'activated',
            'deactivate' => 'deactivated',
            'maintenance' => 'marked under maintenance for',
            default => 'processed',
        };

        $message = "Successfully {$verb} {$successCount} " . Str::plural('plant', $successCount) . '.';
        if ($failedCount > 0) {
            $message .= " Failed on {$failedCount} " . Str::plural('plant', $failedCount) . ' due to constraints or permissions.';
        }

        return redirect()->back()->with($failedCount > 0 ? 'warning' : 'success', $message);
    }

    private function unregisteredMachineryAssetsQuery(int $tenantId)
    {
        return Asset::where('tenant_id', $tenantId)
            ->whereHas('category', fn ($q) => $q->where('is_production_machinery', true))
            ->whereDoesntHave('productionMachine')
            ->with('category')
            ->orderBy('asset_code');
    }

    private function moneyToBase(array $data): array
    {
        foreach (['energy_rate_per_unit', 'operating_cost_per_hour'] as $field) {
            if (isset($data[$field]) && $data[$field] !== '') {
                $data[$field] = round(convert_to_base((float) $data[$field]), 4);
            }
        }

        return $data;
    }
}

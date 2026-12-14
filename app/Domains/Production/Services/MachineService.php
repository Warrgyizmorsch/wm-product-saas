<?php

namespace App\Domains\Production\Services;

use App\Domains\HRMS\Models\Asset;
use App\Domains\HRMS\Models\Branch;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Production\DTO\MachineDTO;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Repositories\MachineRepositoryInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class MachineService
{
    public function __construct(
        private readonly MachineRepositoryInterface $repository
    ) {}

    public function create(MachineDTO $dto, int $tenantId, ?int $assetId = null): Machine
    {
        if ($this->repository->findByCode($dto->code, $tenantId)) {
            throw new InvalidArgumentException(
                "A plant with code '{$dto->code}' already exists."
            );
        }

        return DB::transaction(function () use ($dto, $tenantId, $assetId) {
            $data = array_merge($dto->toArray(), [
                'tenant_id' => $tenantId,
            ]);

            if (empty($data['branch_id']) && !empty($data['default_warehouse_id'])) {
                $warehouse = Warehouse::withoutGlobalScopes()->find($data['default_warehouse_id']);
                if ($warehouse) {
                    $data['branch_id'] = $warehouse->branch_id;
                    $data['company_id'] = $data['company_id'] ?? $warehouse->company_id;
                }
            }

            if (!empty($data['branch_id']) && empty($data['company_id'])) {
                $data['company_id'] = Branch::withoutGlobalScopes()->where('id', $data['branch_id'])->value('company_id');
            }

            $data['company_id'] = $data['company_id'] ?? company_id();
            $data['branch_id'] = $data['branch_id'] ?? branch_id();

            if ($assetId !== null) {
                $data['asset_id'] = $this->validateAssetForLinking($assetId, $tenantId);
            }

            return $this->repository->create($data);
        });
    }

    public function linkAsset(int $machineId, int $assetId, int $tenantId): Machine
    {
        $machine = $this->repository->find($machineId);
        if (!$machine || $machine->tenant_id !== $tenantId) {
            throw new InvalidArgumentException('Plant not found.');
        }

        $this->validateAssetForLinking($assetId, $tenantId, $machineId);

        return $this->repository->update($machineId, ['asset_id' => $assetId]);
    }

    public function unlinkAsset(int $machineId, int $tenantId): Machine
    {
        $machine = $this->repository->find($machineId);
        if (!$machine || $machine->tenant_id !== $tenantId) {
            throw new InvalidArgumentException('Plant not found.');
        }

        return $this->repository->update($machineId, ['asset_id' => null]);
    }

    private function validateAssetForLinking(int $assetId, int $tenantId, ?int $excludeMachineId = null): int
    {
        $asset = Asset::find($assetId);
        if (!$asset || $asset->tenant_id !== $tenantId) {
            throw new InvalidArgumentException('Invalid asset selected.');
        }

        $alreadyLinked = Machine::where('asset_id', $assetId)
            ->when($excludeMachineId !== null, fn ($q) => $q->where('id', '!=', $excludeMachineId))
            ->exists();

        if ($alreadyLinked) {
            throw new InvalidArgumentException('This asset is already linked to another plant.');
        }

        return $assetId;
    }

    public function update(int $id, MachineDTO $dto): Machine
    {
        $machine = $this->repository->find($id);

        if (!$machine) {
            throw new InvalidArgumentException('Plant not found.');
        }

        $existing = $this->repository->findByCode($dto->code, $machine->tenant_id, $id);
        if ($existing) {
            throw new InvalidArgumentException(
                "A plant with code '{$dto->code}' already exists."
            );
        }

        $payload = $dto->toArray();
        if (!empty($payload['branch_id']) && empty($payload['company_id'])) {
            $payload['company_id'] = Branch::withoutGlobalScopes()->where('id', $payload['branch_id'])->value('company_id');
        }

        return $this->repository->update($id, $payload);
    }

    public function delete(int $id): bool
    {
        $machine = $this->repository->find($id);

        if (!$machine) {
            throw new InvalidArgumentException('Plant not found.');
        }

        if ($machine->dailyLogs()->exists()) {
            throw new InvalidArgumentException(
                'Cannot delete a plant that has daily production logs. Set it to Inactive instead.'
            );
        }

        return $this->repository->delete($id);
    }
}

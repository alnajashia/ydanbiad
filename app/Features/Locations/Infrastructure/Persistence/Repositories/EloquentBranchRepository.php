<?php

namespace App\Features\Locations\Infrastructure\Persistence\Repositories;

use App\Features\Customers\Domain\BranchShipmentPermissions;
use App\Features\Customers\Domain\Enums\BranchStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Locations\Domain\Entities\BranchEntity;
use App\Features\Locations\Domain\Repositories\BranchRepositoryInterface;
use App\Features\Locations\Infrastructure\Persistence\Mappers\BranchMapper;
use App\Features\Locations\Infrastructure\Persistence\Support\BranchManagerSynchronizer;
use App\Shared\Domain\Pagination\PaginatedResult;

class EloquentBranchRepository implements BranchRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): BranchEntity
    {
        $model = Branch::create($data);

        if (array_key_exists('manager_employee_id', $data)) {
            BranchManagerSynchronizer::syncFromBranch($model);
            $model->refresh();
        }

        return BranchMapper::toEntity($model);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $branchId, array $data): BranchEntity
    {
        $model = Branch::query()->findOrFail($branchId);

        // A partial shipment-permission matrix merges over the
        // branch's current scopes; omitted actions stay as they are.
        if (isset($data['shipment_permissions']) && is_array($data['shipment_permissions'])) {
            $data['shipment_permissions'] = BranchShipmentPermissions::normalize(
                array_merge($model->normalizedShipmentPermissions(), $data['shipment_permissions']),
            );
        }

        $model->update($data);
        $model->refresh();

        if (array_key_exists('manager_employee_id', $data)) {
            BranchManagerSynchronizer::syncFromBranch($model);
            $model->refresh();
        }

        return BranchMapper::toEntity($model);
    }

    public function delete(int $branchId): bool
    {
        $model = Branch::query()->find($branchId);

        if ($model === null) {
            return false;
        }

        return (bool) $model->delete();
    }

    public function findById(int $id): ?BranchEntity
    {
        $model = Branch::query()->find($id);

        return $model !== null ? BranchMapper::toEntity($model) : null;
    }

    /**
     * @return PaginatedResult<int, BranchEntity>
     */
    public function paginate(int $perPage = 15, ?int $cityId = null, ?BranchStatus $status = null): PaginatedResult
    {
        $query = Branch::query()->latest();

        if ($cityId !== null) {
            $query->where('city_id', $cityId);
        }

        if ($status !== null) {
            $query->where('status', $status->value);
        }

        $paginator = $query->paginate($perPage);

        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (Branch $model): BranchEntity => BranchMapper::toEntity($model),
            ),
        );

        return new PaginatedResult(
            items: $paginator->items(),
            total: $paginator->total(),
            perPage: $paginator->perPage(),
            currentPage: $paginator->currentPage(),
        );
    }

    public function countEmployees(int $branchId): int
    {
        return Employee::query()->where('branch_id', $branchId)->count();
    }

    public function countShipments(int $branchId): int
    {
        return Shipment::query()
            ->where('sender_branch_id', $branchId)
            ->orWhere('receiver_branch_id', $branchId)
            ->count();
    }
}

<?php

namespace App\Features\Locations\Domain\Repositories;

use App\Features\Customers\Domain\Enums\BranchStatus;
use App\Features\Locations\Domain\Entities\BranchEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

interface BranchRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): BranchEntity;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $branchId, array $data): BranchEntity;

    public function delete(int $branchId): bool;

    public function findById(int $id): ?BranchEntity;

    /**
     * @return PaginatedResult<int, BranchEntity>
     */
    public function paginate(int $perPage = 15, ?int $cityId = null, ?BranchStatus $status = null): PaginatedResult;

    public function countEmployees(int $branchId): int;

    public function countShipments(int $branchId): int;
}

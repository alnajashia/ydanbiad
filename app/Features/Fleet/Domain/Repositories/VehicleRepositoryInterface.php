<?php

namespace App\Features\Fleet\Domain\Repositories;

use App\Features\Fleet\Domain\Entities\VehicleEntity;
use App\Features\Fleet\Domain\Enums\VehicleStatus;
use App\Shared\Domain\Pagination\PaginatedResult;

interface VehicleRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): VehicleEntity;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $vehicleId, array $data): VehicleEntity;

    public function delete(int $vehicleId): bool;

    public function findById(int $id): ?VehicleEntity;

    /**
     * @return PaginatedResult<int, VehicleEntity>
     */
    public function paginate(int $perPage = 15, ?int $userId = null, ?VehicleStatus $status = null): PaginatedResult;

    /**
     * @return list<VehicleEntity>
     */
    public function listByUserId(int $userId): array;
}

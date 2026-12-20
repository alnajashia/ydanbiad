<?php

namespace App\Features\Locations\Domain\Repositories;

use App\Features\Locations\Domain\Entities\DistrictEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

interface DistrictRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): DistrictEntity;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $districtId, array $data): DistrictEntity;

    public function delete(int $districtId): bool;

    public function findById(int $id): ?DistrictEntity;

    /**
     * @return PaginatedResult<int, DistrictEntity>
     */
    public function paginate(int $perPage = 15, ?int $cityId = null): PaginatedResult;
}

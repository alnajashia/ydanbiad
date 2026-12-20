<?php

namespace App\Features\Locations\Domain\Repositories;

use App\Features\Locations\Domain\Entities\CityEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

interface CityRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): CityEntity;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $cityId, array $data): CityEntity;

    public function delete(int $cityId): bool;

    public function findById(int $id): ?CityEntity;

    /**
     * @return PaginatedResult<int, CityEntity>
     */
    public function paginate(int $perPage = 15): PaginatedResult;

    public function countDistricts(int $cityId): int;

    public function countBranches(int $cityId): int;
}

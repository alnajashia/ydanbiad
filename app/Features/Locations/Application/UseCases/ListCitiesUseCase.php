<?php

namespace App\Features\Locations\Application\UseCases;

use App\Features\Locations\Domain\Entities\CityEntity;
use App\Features\Locations\Domain\Repositories\CityRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class ListCitiesUseCase
{
    public function __construct(
        private readonly CityRepositoryInterface $cities,
    ) {}

    /**
     * @return PaginatedResult<int, CityEntity>
     */
    public function execute(int $perPage = 15): PaginatedResult
    {
        return $this->cities->paginate($perPage);
    }
}

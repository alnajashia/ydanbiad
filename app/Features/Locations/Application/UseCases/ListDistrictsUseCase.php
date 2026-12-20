<?php

namespace App\Features\Locations\Application\UseCases;

use App\Features\Locations\Domain\Entities\DistrictEntity;
use App\Features\Locations\Domain\Repositories\DistrictRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class ListDistrictsUseCase
{
    public function __construct(
        private readonly DistrictRepositoryInterface $districts,
    ) {}

    /**
     * @return PaginatedResult<int, DistrictEntity>
     */
    public function execute(int $perPage = 15, ?int $cityId = null): PaginatedResult
    {
        return $this->districts->paginate($perPage, $cityId);
    }
}

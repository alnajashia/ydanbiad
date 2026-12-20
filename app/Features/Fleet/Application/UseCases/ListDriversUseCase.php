<?php

namespace App\Features\Fleet\Application\UseCases;

use App\Features\Fleet\Domain\Entities\DriverSummaryEntity;
use App\Features\Fleet\Domain\Repositories\DriverRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class ListDriversUseCase
{
    public function __construct(
        private readonly DriverRepositoryInterface $drivers,
    ) {}

    /**
     * @return PaginatedResult<int, DriverSummaryEntity>
     */
    public function execute(int $perPage = 15): PaginatedResult
    {
        return $this->drivers->paginateDrivers($perPage);
    }
}

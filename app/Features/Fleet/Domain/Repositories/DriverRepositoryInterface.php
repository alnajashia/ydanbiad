<?php

namespace App\Features\Fleet\Domain\Repositories;

use App\Features\Fleet\Domain\Entities\DriverSummaryEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

interface DriverRepositoryInterface
{
    /**
     * Paginate users holding the driver role, each with their vehicles.
     *
     * @return PaginatedResult<int, DriverSummaryEntity>
     */
    public function paginateDrivers(int $perPage = 15): PaginatedResult;
}

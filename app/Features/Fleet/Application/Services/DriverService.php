<?php

namespace App\Features\Fleet\Application\Services;

use App\Features\Fleet\Application\UseCases\ListDriversUseCase;
use App\Features\Fleet\Domain\Entities\DriverSummaryEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

class DriverService
{
    public function __construct(
        private readonly ListDriversUseCase $listDrivers,
    ) {}

    /**
     * @return PaginatedResult<int, DriverSummaryEntity>
     */
    public function paginate(int $perPage = 15): PaginatedResult
    {
        return $this->listDrivers->execute($perPage);
    }
}

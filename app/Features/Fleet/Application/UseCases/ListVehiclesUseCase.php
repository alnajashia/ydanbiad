<?php

namespace App\Features\Fleet\Application\UseCases;

use App\Features\Fleet\Domain\Entities\VehicleEntity;
use App\Features\Fleet\Domain\Enums\VehicleStatus;
use App\Features\Fleet\Domain\Repositories\VehicleRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class ListVehiclesUseCase
{
    public function __construct(
        private readonly VehicleRepositoryInterface $vehicles,
    ) {}

    /**
     * @return PaginatedResult<int, VehicleEntity>
     */
    public function execute(int $perPage = 15, ?int $userId = null, ?VehicleStatus $status = null): PaginatedResult
    {
        return $this->vehicles->paginate($perPage, $userId, $status);
    }
}

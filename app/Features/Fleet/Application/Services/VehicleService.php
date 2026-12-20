<?php

namespace App\Features\Fleet\Application\Services;

use App\Features\Fleet\Application\DTOs\CreateVehicleDTO;
use App\Features\Fleet\Application\DTOs\UpdateVehicleDTO;
use App\Features\Fleet\Application\UseCases\CreateVehicleUseCase;
use App\Features\Fleet\Application\UseCases\DeleteVehicleUseCase;
use App\Features\Fleet\Application\UseCases\GetVehicleUseCase;
use App\Features\Fleet\Application\UseCases\ListVehiclesUseCase;
use App\Features\Fleet\Application\UseCases\UpdateVehicleUseCase;
use App\Features\Fleet\Domain\Entities\VehicleEntity;
use App\Features\Fleet\Domain\Enums\VehicleStatus;
use App\Shared\Domain\Pagination\PaginatedResult;

class VehicleService
{
    public function __construct(
        private readonly ListVehiclesUseCase $listVehicles,
        private readonly GetVehicleUseCase $getVehicle,
        private readonly CreateVehicleUseCase $createVehicle,
        private readonly UpdateVehicleUseCase $updateVehicle,
        private readonly DeleteVehicleUseCase $deleteVehicle,
    ) {}

    /**
     * @return PaginatedResult<int, VehicleEntity>
     */
    public function paginate(int $perPage = 15, ?int $userId = null, ?VehicleStatus $status = null): PaginatedResult
    {
        return $this->listVehicles->execute($perPage, $userId, $status);
    }

    public function find(int $id): ?VehicleEntity
    {
        return $this->getVehicle->execute($id);
    }

    /**
     * @return list<VehicleEntity>
     */
    public function listForDriver(int $userId): array
    {
        return $this->getVehicle->byUserId($userId);
    }

    public function create(CreateVehicleDTO $dto): VehicleEntity
    {
        return $this->createVehicle->execute($dto);
    }

    public function update(int $vehicleId, UpdateVehicleDTO $dto): VehicleEntity
    {
        return $this->updateVehicle->execute($vehicleId, $dto);
    }

    public function delete(int $vehicleId): bool
    {
        return $this->deleteVehicle->execute($vehicleId);
    }
}

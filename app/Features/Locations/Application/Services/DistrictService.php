<?php

namespace App\Features\Locations\Application\Services;

use App\Features\Locations\Application\DTOs\CreateDistrictDTO;
use App\Features\Locations\Application\DTOs\UpdateDistrictDTO;
use App\Features\Locations\Application\UseCases\CreateDistrictUseCase;
use App\Features\Locations\Application\UseCases\DeleteDistrictUseCase;
use App\Features\Locations\Application\UseCases\GetDistrictUseCase;
use App\Features\Locations\Application\UseCases\ListDistrictsUseCase;
use App\Features\Locations\Application\UseCases\UpdateDistrictUseCase;
use App\Features\Locations\Domain\Entities\DistrictEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

class DistrictService
{
    public function __construct(
        private readonly ListDistrictsUseCase $listDistricts,
        private readonly GetDistrictUseCase $getDistrict,
        private readonly CreateDistrictUseCase $createDistrict,
        private readonly UpdateDistrictUseCase $updateDistrict,
        private readonly DeleteDistrictUseCase $deleteDistrict,
    ) {}

    /**
     * @return PaginatedResult<int, DistrictEntity>
     */
    public function paginate(int $perPage = 15, ?int $cityId = null): PaginatedResult
    {
        return $this->listDistricts->execute($perPage, $cityId);
    }

    public function find(int $id): ?DistrictEntity
    {
        return $this->getDistrict->execute($id);
    }

    public function create(CreateDistrictDTO $dto): DistrictEntity
    {
        return $this->createDistrict->execute($dto);
    }

    public function update(int $districtId, UpdateDistrictDTO $dto): DistrictEntity
    {
        return $this->updateDistrict->execute($districtId, $dto);
    }

    public function delete(int $districtId): bool
    {
        return $this->deleteDistrict->execute($districtId);
    }
}

<?php

namespace App\Features\Locations\Application\Services;

use App\Features\Locations\Application\DTOs\CreateCityDTO;
use App\Features\Locations\Application\DTOs\UpdateCityDTO;
use App\Features\Locations\Application\UseCases\CreateCityUseCase;
use App\Features\Locations\Application\UseCases\DeleteCityUseCase;
use App\Features\Locations\Application\UseCases\GetCityUseCase;
use App\Features\Locations\Application\UseCases\ListCitiesUseCase;
use App\Features\Locations\Application\UseCases\UpdateCityUseCase;
use App\Features\Locations\Domain\Entities\CityEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

class CityService
{
    public function __construct(
        private readonly ListCitiesUseCase $listCities,
        private readonly GetCityUseCase $getCity,
        private readonly CreateCityUseCase $createCity,
        private readonly UpdateCityUseCase $updateCity,
        private readonly DeleteCityUseCase $deleteCity,
    ) {}

    /**
     * @return PaginatedResult<int, CityEntity>
     */
    public function paginate(int $perPage = 15): PaginatedResult
    {
        return $this->listCities->execute($perPage);
    }

    public function find(int $id): ?CityEntity
    {
        return $this->getCity->execute($id);
    }

    public function create(CreateCityDTO $dto): CityEntity
    {
        return $this->createCity->execute($dto);
    }

    public function update(int $cityId, UpdateCityDTO $dto): CityEntity
    {
        return $this->updateCity->execute($cityId, $dto);
    }

    public function delete(int $cityId): bool
    {
        return $this->deleteCity->execute($cityId);
    }
}

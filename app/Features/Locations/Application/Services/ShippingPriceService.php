<?php

namespace App\Features\Locations\Application\Services;

use App\Features\Locations\Application\DTOs\CreateShippingPriceDTO;
use App\Features\Locations\Application\DTOs\UpdateShippingPriceDTO;
use App\Features\Locations\Application\UseCases\CreateShippingPriceUseCase;
use App\Features\Locations\Application\UseCases\DeleteShippingPriceUseCase;
use App\Features\Locations\Application\UseCases\GetShippingPriceUseCase;
use App\Features\Locations\Application\UseCases\ListShippingPricesUseCase;
use App\Features\Locations\Application\UseCases\UpdateShippingPriceUseCase;
use App\Features\Locations\Domain\Entities\ShippingPriceEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

class ShippingPriceService
{
    public function __construct(
        private readonly ListShippingPricesUseCase $listShippingPrices,
        private readonly GetShippingPriceUseCase $getShippingPrice,
        private readonly CreateShippingPriceUseCase $createShippingPrice,
        private readonly UpdateShippingPriceUseCase $updateShippingPrice,
        private readonly DeleteShippingPriceUseCase $deleteShippingPrice,
    ) {}

    /**
     * @return PaginatedResult<int, ShippingPriceEntity>
     */
    public function paginate(int $perPage = 15, ?int $sourceCityId = null, ?int $destinationCityId = null): PaginatedResult
    {
        return $this->listShippingPrices->execute($perPage, $sourceCityId, $destinationCityId);
    }

    public function find(int $id): ?ShippingPriceEntity
    {
        return $this->getShippingPrice->execute($id);
    }

    public function create(CreateShippingPriceDTO $dto): ShippingPriceEntity
    {
        return $this->createShippingPrice->execute($dto);
    }

    public function update(int $priceId, UpdateShippingPriceDTO $dto): ShippingPriceEntity
    {
        return $this->updateShippingPrice->execute($priceId, $dto);
    }

    public function delete(int $priceId): bool
    {
        return $this->deleteShippingPrice->execute($priceId);
    }
}

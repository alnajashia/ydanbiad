<?php

namespace App\Features\Locations\Application\UseCases;

use App\Features\Locations\Domain\Entities\ShippingPriceEntity;
use App\Features\Locations\Domain\Repositories\ShippingPriceRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class ListShippingPricesUseCase
{
    public function __construct(
        private readonly ShippingPriceRepositoryInterface $shippingPrices,
    ) {}

    /**
     * @return PaginatedResult<int, ShippingPriceEntity>
     */
    public function execute(int $perPage = 15, ?int $sourceCityId = null, ?int $destinationCityId = null): PaginatedResult
    {
        return $this->shippingPrices->paginate($perPage, $sourceCityId, $destinationCityId);
    }
}

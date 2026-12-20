<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Customers\Domain\Entities\CustomerEntity;
use App\Features\Customers\Domain\Repositories\CustomerRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class ListCustomersUseCase
{
    public function __construct(
        private readonly CustomerRepositoryInterface $customers,
    ) {}

    /**
     * @return PaginatedResult<int, CustomerEntity>
     */
    public function execute(int $perPage = 15): PaginatedResult
    {
        return $this->customers->paginate($perPage);
    }
}

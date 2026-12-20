<?php

namespace App\Features\Customers\Application\Services;

use App\Features\Customers\Application\DTOs\CreateCustomerDTO;
use App\Features\Customers\Application\DTOs\UpdateCustomerDTO;
use App\Features\Customers\Application\UseCases\CreateCustomerUseCase;
use App\Features\Customers\Application\UseCases\DeleteCustomerUseCase;
use App\Features\Customers\Application\UseCases\GetCustomerUseCase;
use App\Features\Customers\Application\UseCases\ListCustomersUseCase;
use App\Features\Customers\Application\UseCases\UpdateCustomerUseCase;
use App\Features\Customers\Domain\Entities\CustomerEntity;
use App\Features\Customers\Domain\Repositories\CustomerRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class CustomerService
{
    public function __construct(
        private readonly ListCustomersUseCase $listCustomers,
        private readonly GetCustomerUseCase $getCustomer,
        private readonly CreateCustomerUseCase $createCustomer,
        private readonly UpdateCustomerUseCase $updateCustomer,
        private readonly DeleteCustomerUseCase $deleteCustomer,
        private readonly CustomerRepositoryInterface $customers,
    ) {}

    /**
     * @return PaginatedResult<int, CustomerEntity>
     */
    public function paginate(int $perPage = 15): PaginatedResult
    {
        return $this->listCustomers->execute($perPage);
    }

    public function find(int $id): ?CustomerEntity
    {
        return $this->getCustomer->execute($id);
    }

    public function findByUserId(int $userId): ?CustomerEntity
    {
        return $this->getCustomer->byUserId($userId);
    }

    public function findOrCreateForUser(int $userId): CustomerEntity
    {
        return $this->customers->findOrCreateForUser($userId);
    }

    public function create(CreateCustomerDTO $dto): CustomerEntity
    {
        return $this->createCustomer->execute($dto);
    }

    public function update(int $customerId, UpdateCustomerDTO $dto): CustomerEntity
    {
        return $this->updateCustomer->execute($customerId, $dto);
    }

    public function delete(int $customerId): bool
    {
        return $this->deleteCustomer->execute($customerId);
    }
}

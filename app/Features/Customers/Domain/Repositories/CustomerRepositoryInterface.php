<?php

namespace App\Features\Customers\Domain\Repositories;

use App\Features\Customers\Domain\Entities\CustomerEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

interface CustomerRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): CustomerEntity;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $customerId, array $data): CustomerEntity;

    public function delete(int $customerId): bool;

    public function findById(int $id): ?CustomerEntity;

    public function findByUserId(int $userId): ?CustomerEntity;

    public function findOrCreateForUser(int $userId): CustomerEntity;

    /**
     * @return PaginatedResult<int, CustomerEntity>
     */
    public function paginate(int $perPage = 15): PaginatedResult;
}

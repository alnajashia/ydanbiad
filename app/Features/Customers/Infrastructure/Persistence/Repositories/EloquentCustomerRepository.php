<?php

namespace App\Features\Customers\Infrastructure\Persistence\Repositories;

use App\Features\Customers\Domain\Entities\CustomerEntity;
use App\Features\Customers\Domain\Repositories\CustomerRepositoryInterface;
use App\Features\Customers\Infrastructure\Persistence\Mappers\CustomerMapper;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Shared\Domain\Pagination\PaginatedResult;

class EloquentCustomerRepository implements CustomerRepositoryInterface
{
    /**
     * Relations the mapper reads (linked user identity + city/district
     * codes); eager-loaded everywhere so lists never degrade to N+1.
     *
     * @var list<string>
     */
    private const RELATIONS = ['user:id,full_name,phone', 'cityRef:id,code', 'districtRef:id,code'];

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): CustomerEntity
    {
        $model = Customer::create($data)->load(self::RELATIONS);

        return CustomerMapper::toEntity($model);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $customerId, array $data): CustomerEntity
    {
        $model = Customer::query()->findOrFail($customerId);
        $model->update($data);
        $model->refresh()->load(self::RELATIONS);

        return CustomerMapper::toEntity($model);
    }

    public function delete(int $customerId): bool
    {
        $model = Customer::query()->find($customerId);

        if ($model === null) {
            return false;
        }

        return (bool) $model->delete();
    }

    public function findById(int $id): ?CustomerEntity
    {
        $model = Customer::query()->with(self::RELATIONS)->find($id);

        return $model !== null ? CustomerMapper::toEntity($model) : null;
    }

    public function findByUserId(int $userId): ?CustomerEntity
    {
        $model = Customer::query()->with(self::RELATIONS)->where('user_id', $userId)->first();

        return $model !== null ? CustomerMapper::toEntity($model) : null;
    }

    public function findOrCreateForUser(int $userId): CustomerEntity
    {
        $model = Customer::query()->firstOrCreate(['user_id' => $userId])->load(self::RELATIONS);

        return CustomerMapper::toEntity($model);
    }

    /**
     * @return PaginatedResult<int, CustomerEntity>
     */
    public function paginate(int $perPage = 15): PaginatedResult
    {
        $paginator = Customer::query()->with(self::RELATIONS)->latest()->paginate($perPage);

        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (Customer $model): CustomerEntity => CustomerMapper::toEntity($model),
            ),
        );

        return new PaginatedResult(
            items: $paginator->items(),
            total: $paginator->total(),
            perPage: $paginator->perPage(),
            currentPage: $paginator->currentPage(),
        );
    }
}

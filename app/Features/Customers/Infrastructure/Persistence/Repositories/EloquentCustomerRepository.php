<?php

namespace App\Features\Customers\Infrastructure\Persistence\Repositories;

use App\Features\Customers\Domain\Entities\CustomerEntity;
use App\Features\Customers\Domain\Repositories\CustomerRepositoryInterface;
use App\Features\Customers\Infrastructure\Persistence\Mappers\CustomerMapper;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\CustomerAddress;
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
        $model = Customer::create($data);
        $this->syncSavedAddress($model, $data);
        $model->load(self::RELATIONS);

        return CustomerMapper::toEntity($model);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $customerId, array $data): CustomerEntity
    {
        $model = Customer::query()->findOrFail($customerId);
        $model->update($data);
        $model->refresh();
        $this->syncSavedAddress($model, $data);
        $model->load(self::RELATIONS);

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

    /**
     * Reverse direction of the one-source-of-truth rule: when the
     * customer row's address fields are written (registration,
     * admin edit), mirror them into the single saved address the
     * app shows, so both surfaces always agree.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncSavedAddress(Customer $customer, array $data): void
    {
        $addressKeys = ['city_id', 'district_id', 'current_address', 'latitude', 'longitude'];

        if (array_intersect($addressKeys, array_keys($data)) === []) {
            return;
        }

        if ($customer->city_id === null && $customer->district_id === null && $customer->current_address === null) {
            CustomerAddress::query()->where('customer_id', $customer->id)->delete();

            return;
        }

        CustomerAddress::query()->updateOrCreate(
            ['customer_id' => $customer->id],
            [
                'label' => 'المنزل',
                'city_id' => $customer->city_id,
                'district_id' => $customer->district_id,
                'address_line' => $customer->current_address,
                'latitude' => $customer->latitude,
                'longitude' => $customer->longitude,
                'is_default' => true,
            ],
        );
    }
}

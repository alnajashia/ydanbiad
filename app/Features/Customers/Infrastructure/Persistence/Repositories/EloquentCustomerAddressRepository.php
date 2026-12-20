<?php

namespace App\Features\Customers\Infrastructure\Persistence\Repositories;

use App\Features\Customers\Domain\Entities\CustomerAddressEntity;
use App\Features\Customers\Domain\Repositories\CustomerAddressRepositoryInterface;
use App\Features\Customers\Infrastructure\Persistence\Mappers\CustomerAddressMapper;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\CustomerAddress;

class EloquentCustomerAddressRepository implements CustomerAddressRepositoryInterface
{
    /**
     * @return list<CustomerAddressEntity>
     */
    public function listForCustomer(int $customerId): array
    {
        return CustomerAddress::query()
            ->with(['city', 'district'])
            ->where('customer_id', $customerId)
            ->orderByDesc('is_default')
            ->latest()
            ->get()
            ->map(fn (CustomerAddress $m): CustomerAddressEntity => CustomerAddressMapper::toEntity($m))
            ->all();
    }

    public function findByIdForCustomer(int $addressId, int $customerId): ?CustomerAddressEntity
    {
        $model = CustomerAddress::query()
            ->with(['city', 'district'])
            ->where('id', $addressId)
            ->where('customer_id', $customerId)
            ->first();

        return $model !== null ? CustomerAddressMapper::toEntity($model) : null;
    }

    /**
     * One saved address per customer: storing an address replaces
     * the existing row in place (same id, so anything referencing
     * the saved address keeps pointing at the customer's address)
     * instead of creating a second row. The unique index on
     * customer_id enforces this at the database level too. The
     * single address is always the default one.
     *
     * @param  array<string, mixed>  $data
     */
    public function upsertForCustomer(int $customerId, array $data): CustomerAddressEntity
    {
        $model = CustomerAddress::query()->updateOrCreate(
            ['customer_id' => $customerId],
            [...$data, 'label' => 'المنزل', 'is_default' => true],
        );
        $this->syncCustomer($model);
        $model->loadMissing(['city', 'district']);

        return CustomerAddressMapper::toEntity($model);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $addressId, int $customerId, array $data): ?CustomerAddressEntity
    {
        $model = CustomerAddress::query()
            ->where('id', $addressId)
            ->where('customer_id', $customerId)
            ->first();

        if ($model === null) {
            return null;
        }

        // The single saved address is always the default one.
        $model->update([...$data, 'label' => 'المنزل', 'is_default' => true]);
        $model->refresh();
        $this->syncCustomer($model);
        $model->loadMissing(['city', 'district']);

        return CustomerAddressMapper::toEntity($model);
    }

    public function delete(int $addressId, int $customerId): bool
    {
        $deleted = (bool) CustomerAddress::query()
            ->where('id', $addressId)
            ->where('customer_id', $customerId)
            ->delete();

        if ($deleted) {
            Customer::query()->whereKey($customerId)->update([
                'city_id' => null,
                'district_id' => null,
                'current_address' => null,
                'latitude' => null,
                'longitude' => null,
            ]);
        }

        return $deleted;
    }

    /**
     * One source of truth: the saved address is what the customer
     * edits in the app, while admin/customer payloads read the
     * mirrored fields on the customer row. Keep both in step on
     * every write so no surface can show a stale address.
     */
    private function syncCustomer(CustomerAddress $address): void
    {
        Customer::query()->whereKey($address->customer_id)->update([
            'city_id' => $address->city_id,
            'district_id' => $address->district_id,
            'current_address' => $address->address_line,
            'latitude' => $address->latitude,
            'longitude' => $address->longitude,
        ]);
    }
}


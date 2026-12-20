<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Application\Services\PickupLocationService;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\CustomerAddress;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Home delivery request: once a shipment has arrived at the destination
 * branch, its owner can ask for it to be delivered to their door instead
 * of picking it up at the branch (the designs' «توصيل للمنزل» flow).
 *
 * The customer either picks one of their saved addresses («بعنوان
 * مسجل») or describes a new one («ليس لدي عنوان»: city + district +
 * free-form details). Either way the chosen address is frozen onto the
 * shipment as a JSON snapshot, so later edits to the saved address can
 * never rewrite what the courier was told to deliver to.
 *
 * The delivery fee is the intra-city fee of the delivery address's
 * district, falling back to its city, then zero (branch delivery_price
 * was removed 2026-12-16). It is recorded on the shipment for
 * transparency and never changes total_price.
 */
class RequestHomeDeliveryUseCase
{
    public function __construct(
        private readonly ActivityLogger $activity,
        private readonly PickupLocationService $pickupLocation,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Shipment $shipment, array $data, ?User $actor = null): Shipment
    {
        if ($shipment->status !== ShipmentStatus::AtDestinationBranch
            || $shipment->home_delivery_requested_at !== null) {
            throw ValidationException::withMessages([
                'shipment' => [__('errors.home_delivery_destination_only')],
            ]);
        }

        $snapshot = isset($data['address_id'])
            ? $this->snapshotFromSavedAddress($shipment, (int) $data['address_id'])
            : $this->snapshotFromFreeForm($data);

        $deliveryFee = $this->pickupLocation->feeFor(
            isset($snapshot['city_id']) ? (int) $snapshot['city_id'] : null,
            isset($snapshot['district_id']) ? (int) $snapshot['district_id'] : null,
        );

        $shipment->update([
            'status' => ShipmentStatus::AtDestinationBranch,
            'delivery_address' => $snapshot,
            'delivery_fee' => $deliveryFee,
            'home_delivery_requested_at' => now(),
        ]);

        $this->activity->log($actor, 'shipment.status_changed', $shipment, [
            'status' => ShipmentStatus::AtDestinationBranch->value,
        ], [
            'status' => ShipmentStatus::AtDestinationBranch->value,
            'delivery_fee' => $deliveryFee,
        ]);

        $shipment->trackingEvents()->create([
            'status' => ShipmentStatus::AtDestinationBranch->value,
            'title' => 'تم طلب التوصيل إلى المنزل',
            'description' => 'طلب العميل توصيل الشحنة إلى عنوانه وبانتظار خروجها مع المندوب.',
            'occurred_at' => now(),
        ]);

        return $shipment->fresh(['parcels', 'schedule', 'trackingEvents', 'senderBranch', 'receiverBranch']);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotFromSavedAddress(Shipment $shipment, int $addressId): array
    {
        $address = CustomerAddress::query()
            ->with(['city', 'district'])
            ->where('id', $addressId)
            ->where('customer_id', $shipment->customer_id)
            ->first();

        if ($address === null) {
            throw ValidationException::withMessages([
                'address_id' => [__('errors.address_not_customer')],
            ]);
        }

        return [
            'source' => 'saved',
            'address_id' => $address->id,
            'label' => $address->label,
            'city_id' => $address->city_id,
            'district_id' => $address->district_id,
            'city' => $address->city?->name_ar,
            'district' => $address->district?->name_ar,
            'address_details' => $address->address_line,
            'latitude' => $address->latitude,
            'longitude' => $address->longitude,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function snapshotFromFreeForm(array $data): array
    {
        $city = City::query()->find((int) $data['city_id']);
        $district = District::query()->find((int) $data['district_id']);

        if ($city === null || $district === null || $district->city_id !== $city->id) {
            throw ValidationException::withMessages([
                'district_id' => [__('errors.district_not_in_city')],
            ]);
        }

        return [
            'source' => 'custom',
            'address_id' => null,
            'city_id' => $city->id,
            'district_id' => $district->id,
            'city' => $city->name_ar,
            'district' => $district->name_ar,
            'address_details' => $data['address_details'],
            'latitude' => isset($data['latitude']) ? (float) $data['latitude'] : null,
            'longitude' => isset($data['longitude']) ? (float) $data['longitude'] : null,
        ];
    }
}

<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Application\DTOs\CreateShipmentDTO;
use App\Features\Customers\Application\Services\PickupLocationService;
use App\Features\Customers\Application\Services\ShipmentPricingService;
use App\Features\Customers\Domain\Enums\PickupMethod;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\ParcelTypeModel;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\ShippingPrice;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sender edits their shipment while it is still with them
 * (awaiting_pickup — بانتظار مندوب استلام الشحنة). Once the courier
 * collects it, the shipment can no longer be edited. The edit takes
 * the same payload as creation; parcels are replaced wholesale and
 * the price is recalculated with the same pricing service, so an
 * edit can never drift from what creation would have charged.
 * Tracking number, pickup code and status are untouched.
 */
class UpdateCustomerShipmentUseCase
{
    public function __construct(
        private readonly ShipmentPricingService $pricing,
        private readonly PickupLocationService $pickupLocation,
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, Shipment $shipment, CreateShipmentDTO $dto): Shipment
    {
        if ($shipment->status !== ShipmentStatus::AwaitingPickup) {
            throw ValidationException::withMessages([
                'shipment' => [__('errors.shipment_cannot_edit_collected')],
            ]);
        }

        return DB::transaction(function () use ($actor, $shipment, $dto): Shipment {
            // Sender branch stays unassigned until branch receipt,
            // exactly as at creation (2026-12-16 redesign).
            $receiverBranch = $dto->receiverBranchId !== null
                ? Branch::query()->find($dto->receiverBranchId)
                : ($dto->pickupBranchName !== null
                    ? Branch::query()->where('name', $dto->pickupBranchName)->first()
                    : null);

            $pickup = $this->pickupLocation->resolve($dto, $shipment->customer);

            $shippingPrice = ($pickup['source_city_id'] !== null && $receiverBranch)
                ? ShippingPrice::query()
                    ->where('source_city_id', $pickup['source_city_id'])
                    ->where('destination_city_id', $receiverBranch->city_id)
                    ->first()
                : null;

            $totalWeight = 0.0;
            foreach ($dto->parcels as $parcelDto) {
                $totalWeight += $parcelDto->weight * $parcelDto->itemCount;
            }

            $homePickup = $dto->pickupMethod !== PickupMethod::BranchDropoff;
            $totalPrice = $this->pricing->calculate($shippingPrice, $pickup['pickup_fee'], $totalWeight, $homePickup)->total;

            $shipment->update([
                'recipient_name' => $dto->recipientName,
                'recipient_phone' => $dto->recipientPhone,
                'recipient_alt_phone' => $dto->recipientAltPhone,
                'pickup_city_id' => $pickup['pickup_city_id'],
                'pickup_district_id' => $pickup['pickup_district_id'],
                'receiver_branch_id' => $receiverBranch?->id,
                'pickup_branch_name' => $dto->pickupBranchName ?? $receiverBranch?->name,
                'pickup_method' => $dto->pickupMethod,
                'pickup_person' => $dto->pickupPerson,
                'pickup_address' => $dto->pickupAddress,
                'pickup_area_name' => $dto->pickupAreaName,
                'pickup_latitude' => $dto->pickupLatitude,
                'pickup_longitude' => $dto->pickupLongitude,
                'notes' => $dto->notes,
                'price_id' => $shippingPrice?->id,
                'total_weight' => round($totalWeight, 2),
                'total_price' => round($totalPrice, 2),
            ]);

            $shipment->parcels()->delete();
            $typeMap = ParcelTypeModel::query()->pluck('id', 'code');
            foreach ($dto->parcels as $parcelDto) {
                $sensitivity = ($parcelDto->isFragile ? 1 : 0) + ($parcelDto->hasChemicals ? 2 : 0);
                $shipment->parcels()->create([
                    'parcel_type_id' => $typeMap[$parcelDto->typeCode] ?? null,
                    'type_code' => $parcelDto->typeCode,
                    'description' => $parcelDto->description,
                    'item_count' => $parcelDto->itemCount,
                    'weight' => $parcelDto->weight,
                    'is_fragile' => $parcelDto->isFragile,
                    'has_chemicals' => $parcelDto->hasChemicals,
                    'sensitivity_level' => $sensitivity,
                ]);
            }

            if ($dto->pickupDate !== null) {
                $shipment->schedule()->updateOrCreate(
                    ['schedule_type' => 'pickup'],
                    [
                        'scheduled_date' => $dto->pickupDate,
                        'time_slot' => $dto->pickupSlot?->value ?? 'afternoon',
                        'notes' => $dto->notes,
                    ],
                );
            } else {
                $shipment->schedule()->delete();
            }

            $this->activity->log($actor, 'shipment.updated', $shipment, [], [
                'total_weight' => $shipment->total_weight,
                'total_price' => $shipment->total_price,
            ]);

            return $shipment->fresh(['parcels', 'schedule', 'trackingEvents', 'senderBranch', 'receiverBranch', 'pickupCity', 'pickupDistrict']);
        });
    }
}

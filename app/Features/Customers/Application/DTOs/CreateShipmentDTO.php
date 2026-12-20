<?php

namespace App\Features\Customers\Application\DTOs;

use App\Features\Customers\Domain\Enums\PickupMethod;
use App\Features\Customers\Domain\Enums\PickupTimeSlot;

final readonly class CreateShipmentDTO
{
    /**
     * @param  list<CreateParcelDTO>  $parcels
     */
    public function __construct(
        public string $recipientName,
        public string $recipientPhone,
        public ?string $recipientAltPhone,
        public ?int $senderBranchId,
        public ?int $receiverBranchId,
        public ?string $pickupBranchName,
        public PickupMethod $pickupMethod,
        public ?string $pickupPerson,
        public ?string $pickupAddress,
        public ?string $pickupAreaName,
        public ?float $pickupLatitude,
        public ?float $pickupLongitude,
        public ?string $pickupDate,
        public ?PickupTimeSlot $pickupSlot,
        public ?string $notes,
        public array $parcels,
        public ?int $pickupCityId = null,
        public ?int $pickupDistrictId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function toDto(array $data): self
    {
        $parcels = array_map(
            static fn (array $p): CreateParcelDTO => CreateParcelDTO::toDto($p),
            $data['parcels'] ?? [],
        );

        return new self(
            recipientName: $data['recipient_name'],
            recipientPhone: $data['recipient_phone'],
            recipientAltPhone: $data['recipient_alt_phone'] ?? null,
            // Ignored on purpose: sender_branch_id is assigned only
            // when a branch employee confirms physical receipt.
            senderBranchId: null,
            receiverBranchId: isset($data['receiver_branch_id']) ? (int) $data['receiver_branch_id'] : null,
            pickupBranchName: $data['pickup_branch'] ?? $data['pickup_branch_name'] ?? null,
            pickupMethod: PickupMethod::from($data['pickup_method'] ?? PickupMethod::AnotherAddress->value),
            pickupPerson: $data['pickup_person'] ?? null,
            pickupAddress: $data['pickup_address'] ?? null,
            pickupAreaName: $data['pickup_area_name'] ?? null,
            pickupLatitude: isset($data['pickup_latitude']) ? (float) $data['pickup_latitude'] : null,
            pickupLongitude: isset($data['pickup_longitude']) ? (float) $data['pickup_longitude'] : null,
            pickupDate: $data['pickup_date'] ?? null,
            pickupSlot: isset($data['pickup_slot']) ? PickupTimeSlot::tryFrom($data['pickup_slot']) : null,
            pickupCityId: isset($data['pickup_city_id']) ? (int) $data['pickup_city_id'] : null,
            pickupDistrictId: isset($data['pickup_district_id']) ? (int) $data['pickup_district_id'] : null,
            notes: $data['pickup_note'] ?? $data['notes'] ?? null,
            parcels: $parcels,
        );
    }
}

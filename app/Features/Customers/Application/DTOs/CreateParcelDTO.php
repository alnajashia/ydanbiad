<?php

namespace App\Features\Customers\Application\DTOs;

final readonly class CreateParcelDTO
{
    public function __construct(
        public string $typeCode,
        public ?string $description = null,
        public int $itemCount = 1,
        // Actual weight is unknown at creation: the customer never
        // enters it. It is recorded later by the courier / branch
        // employee who physically receives the shipment, so a weight
        // sent by an older client is ignored, never stored.
        public ?float $weight = null,
        public bool $isFragile = false,
        public bool $hasChemicals = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function toDto(array $data): self
    {
        return new self(
            typeCode: $data['type'] ?? $data['type_code'] ?? 'documents',
            description: $data['description'] ?? null,
            itemCount: max(1, (int) ($data['item_count'] ?? 1)),
            weight: null,
            isFragile: (bool) ($data['is_fragile'] ?? false),
            hasChemicals: (bool) ($data['has_chemicals'] ?? false),
        );
    }
}

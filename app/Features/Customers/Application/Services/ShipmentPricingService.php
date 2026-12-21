<?php

namespace App\Features\Customers\Application\Services;

use App\Features\Customers\Application\DTOs\ShipmentPriceBreakdown;
use App\Features\Customers\Domain\Enums\PickupMethod;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\ShippingPrice;

/**
 * The single shipment price calculator for the whole system.
 *
 * Formula: total = (price_per_kg × total weight) + intra-city delivery fee (home pickup only).
 *
 * The per-kg rate comes from the matched shipping_prices row (managed by
 * the admin, mandatory). When no row matches the route, the default per-kg
 * rate below applies.
 *
 * The intra-city pickup fee applies ONLY when the sender asks for home
 * pickup (pickup methods current_address / another_address): the courier
 * collects the shipment from the sender's home. Its source is the pickup
 * district's delivery_price, falling back to the pickup city's, then zero
 * (pickup-assignment redesign 2026-12-16 — the sender branch is unknown
 * at creation, so branch delivery_price is no longer a pricing source).
 * When the sender brings the shipment to the branch themselves
 * (branch_dropoff), no pickup fee is charged. The destination branch's
 * delivery_price is a different leg — it is charged only when the recipient
 * requests home delivery (see RequestHomeDeliveryUseCase).
 *
 * A price exists ONLY after the actual weight is known: creation never
 * weighs or prices a shipment (the customer does not enter a weight).
 * The courier at pickup, or the branch employee at receipt, records
 * the actual weight and priceForActualWeight() prices it then.
 */
class ShipmentPricingService
{
    public const DEFAULT_PRICE_PER_KG = 500.0;

    public function __construct(
        private readonly PickupLocationService $pickupLocation,
    ) {}

    /**
     * Price a shipment from its ACTUAL weight, recorded by the courier
     * or branch employee who physically received it. The source city
     * is the pickup city, falling back to the sender branch's city
     * (branch dropoff has no pickup city; the receiving branch is the
     * physical origin), then the sender's registered city.
     * $senderBranchId is the branch confirming
     * receipt when the shipment has no sender branch yet.
     *
     * @return array{price_id: ?int, total_weight: float, total_price: float}
     */
    public function priceForActualWeight(Shipment $shipment, float $actualWeight, ?int $senderBranchId = null): array
    {
        $preview = $this->breakdownForActualWeight($shipment, $actualWeight, $senderBranchId);

        return [
            'price_id' => $preview['price_id'],
            'total_weight' => $preview['breakdown']->totalWeight,
            'total_price' => $preview['breakdown']->total,
        ];
    }

    /**
     * The same calculation as priceForActualWeight(), exposed as a
     * breakdown WITHOUT persisting anything. The courier weighs the
     * shipment and shows the sender the system price BEFORE the
     * sender's pickup code is verified — at that point the shipment
     * still has no recorded weight or price, so the price screen
     * must ask for this preview instead of reading total_price
     * (which is still null and rendered as 0 by old clients).
     * Verify-pickup then records the weight and the very same total.
     *
     * @return array{price_id: ?int, breakdown: ShipmentPriceBreakdown}
     */
    public function breakdownForActualWeight(Shipment $shipment, float $actualWeight, ?int $senderBranchId = null): array
    {
        $senderBranchId ??= $shipment->sender_branch_id;
        $senderBranchCityId = $senderBranchId !== null
            ? Branch::query()->whereKey($senderBranchId)->value('city_id')
            : null;
        $sourceCityId = $shipment->pickup_city_id
            ?? $senderBranchCityId
            ?? $shipment->customer?->city_id;
        $destinationCityId = $shipment->receiver_branch_id !== null
            ? Branch::query()->whereKey($shipment->receiver_branch_id)->value('city_id')
            : null;

        $shippingPrice = ($sourceCityId !== null && $destinationCityId !== null)
            ? ShippingPrice::query()
                ->where('source_city_id', $sourceCityId)
                ->where('destination_city_id', $destinationCityId)
                ->first()
            : null;

        $homePickup = $shipment->pickup_method !== PickupMethod::BranchDropoff;
        $pickupFee = $homePickup
            ? $this->pickupLocation->feeFor($shipment->pickup_city_id, $shipment->pickup_district_id)
            : 0.0;

        $totalWeight = round($actualWeight, 2);

        return [
            'price_id' => $shippingPrice?->id,
            'breakdown' => $this->calculate($shippingPrice, $pickupFee, $totalWeight, $homePickup),
        ];
    }

    public function calculate(?ShippingPrice $shippingPrice, float $pickupFee, float $totalWeight, bool $homePickup = false): ShipmentPriceBreakdown
    {
        // A missing row — or a row whose price_per_kg is 0, which
        // prices nothing — falls back to the default per-kg rate.
        // A weighed shipment must never total 0.
        $rowPricePerKg = $shippingPrice?->price_per_kg !== null
            ? (float) $shippingPrice->price_per_kg
            : null;
        $pricePerKg = $rowPricePerKg !== null && $rowPricePerKg > 0
            ? $rowPricePerKg
            : self::DEFAULT_PRICE_PER_KG;
        $weightCharge = $pricePerKg * $totalWeight;
        $deliveryFee = $homePickup ? max(0.0, $pickupFee) : 0.0;

        return new ShipmentPriceBreakdown(
            pricePerKg: $pricePerKg,
            totalWeight: $totalWeight,
            weightCharge: round($weightCharge, 2),
            deliveryFee: $deliveryFee,
            total: round($weightCharge + $deliveryFee, 2),
        );
    }
}

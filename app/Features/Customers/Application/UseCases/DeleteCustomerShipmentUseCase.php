<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Sender deletes their shipment while it is still with them
 * (awaiting_pickup). The row is removed entirely; cancelling a
 * shipment that already entered the network is the admin's
 * «ملغاة» action, which keeps the record.
 */
class DeleteCustomerShipmentUseCase
{
    public function __construct(
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, Shipment $shipment): void
    {
        if ($shipment->status !== ShipmentStatus::AwaitingPickup) {
            throw ValidationException::withMessages([
                'shipment' => [__('errors.shipment_cannot_delete_collected')],
            ]);
        }

        $this->activity->log($actor, 'shipment.deleted', $shipment, [
            'tracking_number' => $shipment->tracking_number,
            'status' => $shipment->status->value,
        ], []);

        $shipment->delete();
    }
}

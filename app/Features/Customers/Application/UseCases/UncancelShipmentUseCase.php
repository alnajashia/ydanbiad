<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Undo a cancellation: the shipment returns to the status stored in
 * previous_status when it was cancelled, so its journey continues.
 * The sender can only undo a cancellation that happened while the
 * shipment was still with him (awaiting_pickup); the admin can undo
 * any cancellation.
 */
class UncancelShipmentUseCase
{
    public function __construct(
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, Shipment $shipment, bool $senderScope = false): Shipment
    {
        if ($shipment->status !== ShipmentStatus::Cancelled || $shipment->previous_status === null) {
            throw ValidationException::withMessages([
                'status' => [__('errors.shipment_not_cancelled')],
            ]);
        }

        if ($senderScope && $shipment->previous_status !== ShipmentStatus::AwaitingPickup) {
            throw ValidationException::withMessages([
                'shipment' => [__('errors.uncancel_admin_only')],
            ]);
        }

        return DB::transaction(function () use ($shipment, $actor): Shipment {
            $restored = $shipment->previous_status;

            $shipment->update([
                'status' => $restored,
                'previous_status' => null,
            ]);

            $shipment->trackingEvents()->create([
                'status' => $restored->value,
                'title' => 'ألغي إلغاء الشحنة',
                'description' => 'عادت الشحنة إلى حالتها السابقة: '.$restored->label().'.',
                'occurred_at' => now(),
            ]);

            $this->activity->log($actor, 'shipment.status_changed', $shipment, [
                'status' => ShipmentStatus::Cancelled->value,
            ], [
                'status' => $restored->value,
            ]);

            return $shipment->fresh(['parcels', 'schedule', 'trackingEvents']);
        });
    }
}

<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The assigned delivery courier takes the shipment out of the destination
 * branch towards the recipient: at_destination_branch → out_for_delivery.
 * Final hand-over is then confirmed
 * through the existing verify-delivery custody endpoint with the
 * recipient's delivery_to_recipient code.
 *
 * Shipments not assigned to the acting courier are invisible (404), the
 * same scoping the courier task endpoints use.
 */
class StartCourierDeliveryUseCase
{
    public function __construct(
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $courier, Shipment $shipment): Shipment
    {
        if ($shipment->delivery_courier_id !== $courier->id) {
            abort(404);
        }

        if ($shipment->status !== ShipmentStatus::AtDestinationBranch) {
            throw ValidationException::withMessages([
                'status' => [__('errors.shipment_not_awaiting_delivery')],
            ]);
        }

        return DB::transaction(function () use ($shipment, $courier): Shipment {
            $oldStatus = $shipment->status;

            $shipment->update(['status' => ShipmentStatus::OutForDelivery]);

            $shipment->trackingEvents()->create([
                'status' => ShipmentStatus::OutForDelivery->value,
                'title' => 'خرجت الشحنة للتوصيل',
                'description' => 'استلم الموصّل الشحنة من فرع الوجهة وهي في الطريق إلى المستلم.',
                'occurred_at' => now(),
            ]);

            $this->activity->log($courier, 'shipment.status_changed', $shipment, [
                'status' => $oldStatus->value,
            ], [
                'status' => ShipmentStatus::OutForDelivery->value,
            ]);

            return $shipment->fresh(['parcels', 'schedule', 'trackingEvents']);
        });
    }
}

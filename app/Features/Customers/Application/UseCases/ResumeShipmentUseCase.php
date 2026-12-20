<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin lifts a hold: the shipment returns to the status stored in
 * previous_status when it was put on hold.
 */
class ResumeShipmentUseCase
{
    public function __construct(
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, Shipment $shipment): Shipment
    {
        if ($shipment->status !== ShipmentStatus::OnHold || $shipment->previous_status === null) {
            throw ValidationException::withMessages([
                'status' => [__('errors.shipment_not_on_hold')],
            ]);
        }

        return DB::transaction(function () use ($shipment, $actor): Shipment {
            $resumed = $shipment->previous_status;

            $shipment->update([
                'status' => $resumed,
                'previous_status' => null,
            ]);

            $shipment->trackingEvents()->create([
                'status' => $resumed->value,
                'title' => 'ألغي تعليق الشحنة',
                'description' => 'عادت الشحنة إلى حالتها السابقة: '.$resumed->label().'.',
                'occurred_at' => now(),
            ]);

            $this->activity->log($actor, 'shipment.status_changed', $shipment, [
                'status' => ShipmentStatus::OnHold->value,
            ], [
                'status' => $resumed->value,
            ]);

            return $shipment->fresh(['parcels', 'schedule', 'trackingEvents']);
        });
    }
}

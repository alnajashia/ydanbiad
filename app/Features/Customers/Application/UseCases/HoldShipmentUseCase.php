<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin puts a shipment on hold (معلقة — a problem needs management
 * intervention) from any non-terminal state. The status it came
 * from is kept in previous_status so resuming returns it exactly
 * where it was.
 */
class HoldShipmentUseCase
{
    public function __construct(
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, Shipment $shipment): Shipment
    {
        if ($shipment->status->isTerminal() || $shipment->status === ShipmentStatus::OnHold) {
            throw ValidationException::withMessages([
                'status' => [__('errors.shipment_cannot_hold')],
            ]);
        }

        return DB::transaction(function () use ($shipment, $actor): Shipment {
            $oldStatus = $shipment->status;

            $shipment->update([
                'status' => ShipmentStatus::OnHold,
                'previous_status' => $oldStatus,
            ]);

            $shipment->trackingEvents()->create([
                'status' => ShipmentStatus::OnHold->value,
                'title' => 'علّقت الشحنة',
                'description' => 'توجد مشكلة تتطلب تدخلاً من الإدارة.',
                'occurred_at' => now(),
            ]);

            $this->activity->log($actor, 'shipment.status_changed', $shipment, [
                'status' => $oldStatus->value,
            ], [
                'status' => ShipmentStatus::OnHold->value,
            ]);

            return $shipment->fresh(['parcels', 'schedule', 'trackingEvents']);
        });
    }
}

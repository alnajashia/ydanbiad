<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cancel a shipment (ملغاة): a status change only — the shipment
 * stays in the database and no courier is sent to collect it. The
 * sender cancels his own shipment while it is still with him
 * (awaiting_pickup) and can undo the cancellation himself; the
 * admin can cancel from any non-terminal state. The status it came
 * from is kept in previous_status so un-cancelling restores it.
 * Deleting the row entirely is the sender's separate delete action.
 */
class CancelShipmentUseCase
{
    public function __construct(
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, Shipment $shipment, bool $senderScope = false): Shipment
    {
        return DB::transaction(function () use ($shipment, $actor, $senderScope): Shipment {
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if ($senderScope && $locked->status !== ShipmentStatus::AwaitingPickup) {
                throw ValidationException::withMessages([
                    'shipment' => ['This shipment can no longer be cancelled; it has already been collected.'],
                ]);
            }

            if ($locked->status->isTerminal()) {
                throw ValidationException::withMessages([
                    'status' => ['This shipment is already closed and cannot be cancelled.'],
                ]);
            }

            $oldStatus = $locked->status;

            $locked->update([
                'status' => ShipmentStatus::Cancelled,
                'previous_status' => $oldStatus,
            ]);

            $locked->trackingEvents()->create([
                'status' => ShipmentStatus::Cancelled->value,
                'title' => 'ألغيت الشحنة',
                'description' => 'ألغيت الشحنة قبل إتمامها.',
                'occurred_at' => now(),
            ]);

            $this->activity->log($actor, 'shipment.status_changed', $locked, [
                'status' => $oldStatus->value,
            ], [
                'status' => ShipmentStatus::Cancelled->value,
            ]);

            return $locked->fresh(['parcels', 'schedule', 'trackingEvents']);
        });
    }
}

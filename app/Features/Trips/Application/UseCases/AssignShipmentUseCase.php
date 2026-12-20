<?php

namespace App\Features\Trips\Application\UseCases;

use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Trips\Application\Support\TripAuthorizer;
use App\Features\Trips\Domain\Entities\TripEntity;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Domain\Repositories\TripRepositoryInterface;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Assigns a shipment to a scheduled trip. The shipment must physically sit
 * at the trip's source branch (its sender branch) in a shippable status
 * (at_source_branch — the state a shipment reaches after the branch
 * handover), and must not already belong to any trip. Assignment does not
 * change the shipment status; departure does.
 */
class AssignShipmentUseCase
{
    public function __construct(
        private readonly TripRepositoryInterface $trips,
        private readonly TripAuthorizer $authorizer,
    ) {}

    public function execute(User $actor, int $tripId, int $shipmentId): TripEntity
    {
        $trip = Trip::query()->find($tripId);

        if ($trip === null) {
            abort(404);
        }

        $this->authorizer->authorizeAdminOrBranchEmployee($actor, $trip->source_branch_id);

        if ($trip->status !== TripStatus::Scheduled) {
            throw ValidationException::withMessages([
                'trip' => [__('errors.trip_assign_scheduled_only')],
            ]);
        }

        $shipment = Shipment::query()->find($shipmentId);

        if ($shipment === null) {
            abort(404);
        }

        if ($shipment->trip_id !== null) {
            throw ValidationException::withMessages([
                'shipment_id' => [__('errors.shipment_already_assigned_trip')],
            ]);
        }

        if ($shipment->sender_branch_id !== $trip->source_branch_id) {
            throw ValidationException::withMessages([
                'shipment_id' => [__('errors.shipment_not_at_source_branch')],
            ]);
        }

        if ($shipment->status !== ShipmentStatus::AtSourceBranch) {
            throw ValidationException::withMessages([
                'shipment_id' => [__('errors.shipment_not_shippable_status')],
            ]);
        }

        $shipment->update(['trip_id' => $trip->id]);

        return $this->trips->findById($trip->id) ?? abort(404);
    }
}

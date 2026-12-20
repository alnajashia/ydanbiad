<?php

namespace App\Features\Trips\Application\UseCases;

use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Trips\Application\Support\TripAuthorizer;
use App\Features\Trips\Domain\Entities\TripEntity;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Domain\Repositories\TripRepositoryInterface;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Validation\ValidationException;

class UnassignShipmentUseCase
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
                'trip' => [__('errors.trip_unassign_scheduled_only')],
            ]);
        }

        $shipment = Shipment::query()->find($shipmentId);

        if ($shipment === null || $shipment->trip_id !== $trip->id) {
            abort(404);
        }

        $shipment->update(['trip_id' => null]);

        return $this->trips->findById($trip->id) ?? abort(404);
    }
}

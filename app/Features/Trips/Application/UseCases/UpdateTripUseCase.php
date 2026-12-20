<?php

namespace App\Features\Trips\Application\UseCases;

use App\Features\Trips\Application\DTOs\UpdateTripDTO;
use App\Features\Trips\Application\Support\TripAssignmentValidator;
use App\Features\Trips\Application\Support\TripAuthorizer;
use App\Features\Trips\Domain\Entities\TripEntity;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Domain\Repositories\TripRepositoryInterface;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Validation\ValidationException;

class UpdateTripUseCase
{
    public function __construct(
        private readonly TripRepositoryInterface $trips,
        private readonly TripAuthorizer $authorizer,
        private readonly TripAssignmentValidator $assignmentValidator,
    ) {}

    public function execute(User $actor, int $tripId, UpdateTripDTO $dto): TripEntity
    {
        $trip = Trip::query()->find($tripId);

        if ($trip === null) {
            abort(404);
        }

        $this->authorizer->authorizeAdminOrBranchEmployee($actor, $trip->source_branch_id);

        if ($trip->status !== TripStatus::Scheduled) {
            throw ValidationException::withMessages([
                'status' => [__('errors.trip_update_scheduled_only')],
            ]);
        }

        $sourceBranchId = $dto->sourceBranchId ?? $trip->source_branch_id;
        $destinationBranchId = $dto->destinationBranchId ?? $trip->destination_branch_id;

        if ($sourceBranchId === $destinationBranchId) {
            throw ValidationException::withMessages([
                'destination_branch_id' => [__('errors.trip_same_branch')],
            ]);
        }

        $this->assignmentValidator->validateDriverAndVehicle(
            $dto->driverUserId ?? $trip->driver_user_id,
            $dto->vehicleId ?? $trip->vehicle_id,
        );

        return $this->trips->update($tripId, $dto->toPersistenceArray());
    }
}

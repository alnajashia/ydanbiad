<?php

namespace App\Features\Trips\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Trips\Application\Support\TripAuthorizer;
use App\Features\Trips\Domain\Entities\TripEntity;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Domain\Repositories\TripRepositoryInterface;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cancellation is only possible before departure; assigned shipments are
 * released back to the source branch (trip_id nulled, status untouched).
 */
class CancelTripUseCase
{
    public function __construct(
        private readonly TripRepositoryInterface $trips,
        private readonly TripAuthorizer $authorizer,
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, int $tripId): TripEntity
    {
        $trip = Trip::query()->find($tripId);

        if ($trip === null) {
            abort(404);
        }

        $this->authorizer->authorizeAdminOrBranchEmployee($actor, $trip->source_branch_id);

        if ($trip->status !== TripStatus::Scheduled) {
            throw ValidationException::withMessages([
                'status' => [__('errors.trip_cancel_scheduled_only')],
            ]);
        }

        DB::transaction(function () use ($trip, $actor): void {
            $trip->shipments()->update(['trip_id' => null]);
            $trip->update(['status' => TripStatus::Cancelled]);

            $this->activity->log($actor, 'trip.cancelled', $trip, [
                'status' => TripStatus::Scheduled->value,
            ], [
                'status' => TripStatus::Cancelled->value,
            ]);
        });

        return $this->trips->findById($trip->id) ?? abort(404);
    }
}

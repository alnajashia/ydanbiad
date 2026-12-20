<?php

namespace App\Features\Trips\Application\UseCases;

use App\Features\Trips\Application\Support\TripAuthorizer;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Domain\Repositories\TripRepositoryInterface;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteTripUseCase
{
    public function __construct(
        private readonly TripRepositoryInterface $trips,
        private readonly TripAuthorizer $authorizer,
    ) {}

    public function execute(User $actor, int $tripId): bool
    {
        $trip = Trip::query()->find($tripId);

        if ($trip === null) {
            abort(404);
        }

        $this->authorizer->authorizeAdminOrBranchEmployee($actor, $trip->source_branch_id);

        if (! in_array($trip->status, [TripStatus::Scheduled, TripStatus::Cancelled], true)) {
            throw ValidationException::withMessages([
                'status' => [__('errors.trip_delete_scheduled_or_cancelled_only')],
            ]);
        }

        return DB::transaction(function () use ($trip, $tripId): bool {
            $trip->shipments()->update(['trip_id' => null]);

            return $this->trips->delete($tripId);
        });
    }
}

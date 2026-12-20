<?php

namespace App\Features\Trips\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Trips\Application\Support\TripAuthorizer;
use App\Features\Trips\Domain\Entities\TripEntity;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Domain\Repositories\TripRepositoryInterface;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Source-branch handover: a branch employee or warehouse keeper of the
 * source branch verifies the trip OTP the driver shows when the
 * shipments are handed over, and stamps the handover as confirmed.
 * The trip must already have departed (the OTP only exists from depart).
 */
class VerifyTripDriverHandoverUseCase
{
    public function __construct(
        private readonly TripRepositoryInterface $trips,
        private readonly TripAuthorizer $authorizer,
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, int $tripId, string $code): TripEntity
    {
        $trip = Trip::query()->find($tripId);

        if ($trip === null) {
            abort(404);
        }

        $this->authorizer->authorizeDriverHandover($actor, $trip);

        if ($trip->status !== TripStatus::InProgress) {
            throw ValidationException::withMessages([
                'status' => ['Only a departed trip can be handed over to the driver.'],
            ]);
        }

        if ($trip->otp_handed_over_at !== null) {
            throw ValidationException::withMessages([
                'code' => ['This trip was already handed over to the driver.'],
            ]);
        }

        if ($trip->otp_code === null || ! Hash::check($code, $trip->otp_code)) {
            throw ValidationException::withMessages([
                'code' => ['Verification code is invalid or expired.'],
            ]);
        }

        $trip->update(['otp_handed_over_at' => now()]);

        // The OTP value itself is NEVER written to the log.
        $this->activity->log($actor, 'trip.driver_handover_verified', $trip, [], [
            'otp_handed_over_at' => now()->toDateTimeString(),
        ]);

        return $this->trips->findById($trip->id) ?? abort(404);
    }
}

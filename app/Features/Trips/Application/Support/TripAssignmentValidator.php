<?php

namespace App\Features\Trips\Application\Support;

use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Fleet\Infrastructure\Persistence\Models\Vehicle;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Business rules for the driver/vehicle pairing on a trip: the assigned
 * user must hold the driver role, and a given vehicle must belong to that
 * driver.
 */
class TripAssignmentValidator
{
    public function validateDriverAndVehicle(int $driverUserId, ?int $vehicleId): void
    {
        $driver = User::query()->find($driverUserId);

        // Same one-source-of-truth rule as couriers: a «سائق» job
        // employee is assignable even if his role lagged (healed here).
        if ($driver !== null && $driver->role !== UserRole::Driver) {
            JobRoleResolver::syncUserRoleFromJob($driver);
            $driver->refresh();
        }

        if ($driver === null || $driver->role !== UserRole::Driver) {
            throw ValidationException::withMessages([
                'driver_user_id' => [__('errors.assigned_user_must_be_driver')],
            ]);
        }

        if ($vehicleId === null) {
            return;
        }

        $vehicle = Vehicle::query()->find($vehicleId);

        if ($vehicle === null) {
            throw ValidationException::withMessages([
                'vehicle_id' => [__('errors.vehicle_invalid')],
            ]);
        }

        if ($vehicle->user_id !== $driverUserId) {
            throw ValidationException::withMessages([
                'vehicle_id' => [__('errors.vehicle_not_driver')],
            ]);
        }
    }
}

<?php

namespace App\Features\Fleet\Application\UseCases;

use App\Features\Fleet\Domain\Contracts\TripAssignmentCheckerInterface;
use App\Features\Fleet\Domain\Repositories\VehicleRepositoryInterface;
use Illuminate\Validation\ValidationException;

class DeleteVehicleUseCase
{
    public function __construct(
        private readonly VehicleRepositoryInterface $vehicles,
        private readonly TripAssignmentCheckerInterface $tripAssignments,
    ) {}

    /**
     * A vehicle assigned to an active trip cannot be deleted. The check is
     * delegated to TripAssignmentCheckerInterface — a no-op until the
     * phase-4 Trips feature provides the real implementation.
     */
    public function execute(int $vehicleId): bool
    {
        if ($this->tripAssignments->vehicleHasActiveTrip($vehicleId)) {
            throw ValidationException::withMessages([
                'vehicle' => [__('errors.vehicle_assigned_active_trip')],
            ]);
        }

        return $this->vehicles->delete($vehicleId);
    }
}

<?php

namespace App\Features\Employees\Application\UseCases;

use App\Features\Employees\Application\Support\BranchRoster;
use App\Features\Fleet\Infrastructure\Persistence\Models\Vehicle;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;

/**
 * Driver roster for the branch-manager console's trip form (Ahmed,
 * 2026-12-17): the form must never ask for raw driver or vehicle
 * IDs, so the console picks a driver by name and phone and then one
 * of that driver's vehicles, embedded here with its status so
 * unavailable vehicles can be shown disabled. Membership follows
 * the employee job as well as the account role, scoped to the
 * actor's branch (see BranchRoster) — a «سائق» added from the
 * employees page always appears here.
 */
class ListBranchManagerDriversUseCase
{
    /**
     * @return list<array{id: int, full_name: string, phone: string, vehicles: list<array{id: int, type: string, model: string, plate_number: string, status: string}>}>
     */
    public function execute(?User $actor = null): array
    {
        $drivers = BranchRoster::activeStaffForRole(UserRole::Driver, $actor);

        $vehiclesByDriver = Vehicle::query()
            ->whereIn('user_id', $drivers->pluck('id'))
            ->orderBy('id')
            ->get(['id', 'user_id', 'type', 'model', 'plate_number', 'status'])
            ->groupBy('user_id');

        return $drivers
            ->map(fn (User $driver): array => [
                'id' => $driver->id,
                'full_name' => $driver->full_name,
                'phone' => $driver->phone,
                'vehicles' => $vehiclesByDriver->get($driver->id, collect())
                    ->map(fn (Vehicle $vehicle): array => [
                        'id' => $vehicle->id,
                        'type' => $vehicle->type,
                        'model' => $vehicle->model,
                        'plate_number' => $vehicle->plate_number,
                        'status' => $vehicle->status->value,
                    ])
                    ->values()
                    ->all(),
            ])
            ->all();
    }
}

<?php

namespace App\Features\Trips\Domain\Repositories;

use App\Features\Trips\Domain\Entities\TripEntity;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Shared\Domain\Pagination\PaginatedResult;

interface TripRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): TripEntity;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $tripId, array $data): TripEntity;

    public function delete(int $tripId): bool;

    public function findById(int $id): ?TripEntity;

    public function findByIdForDriver(int $id, int $driverUserId): ?TripEntity;

    /**
     * A trip touching the branch (as source or destination) — branch staff
     * (managers, employees, keepers) only ever see their own branch.
     */
    public function findByIdForBranch(int $id, int $branchId): ?TripEntity;

    /**
     * @param  array{status?: TripStatus|null, source_branch_id?: int|null, destination_branch_id?: int|null, driver_user_id?: int|null}  $filters
     * @return PaginatedResult<int, TripEntity>
     */
    public function paginate(int $perPage = 15, array $filters = []): PaginatedResult;

    /**
     * @return PaginatedResult<int, TripEntity>
     */
    public function paginateForDriver(int $driverUserId, int $perPage = 15, ?TripStatus $status = null): PaginatedResult;

    /**
     * Trips touching the branch (as source or destination), newest first.
     *
     * @return PaginatedResult<int, TripEntity>
     */
    public function paginateForBranch(int $branchId, int $perPage = 15, ?TripStatus $status = null): PaginatedResult;

    public function tripNumberExists(string $tripNumber): bool;

    /**
     * Whether the vehicle is assigned to a trip that is still active
     * (scheduled or in progress) — backs the Fleet deletion guard.
     */
    public function vehicleHasActiveTrip(int $vehicleId): bool;
}

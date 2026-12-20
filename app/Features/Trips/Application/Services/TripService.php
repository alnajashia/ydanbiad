<?php

namespace App\Features\Trips\Application\Services;

use App\Features\Trips\Application\DTOs\CreateTripDTO;
use App\Features\Trips\Application\DTOs\UpdateTripDTO;
use App\Features\Trips\Application\UseCases\ArriveTripUseCase;
use App\Features\Trips\Application\UseCases\AssignShipmentUseCase;
use App\Features\Trips\Application\UseCases\CancelTripUseCase;
use App\Features\Trips\Application\UseCases\CreateTripUseCase;
use App\Features\Trips\Application\UseCases\DeleteTripUseCase;
use App\Features\Trips\Application\UseCases\DepartTripUseCase;
use App\Features\Trips\Application\UseCases\GetTripUseCase;
use App\Features\Trips\Application\UseCases\ListTripsUseCase;
use App\Features\Trips\Application\UseCases\UnassignShipmentUseCase;
use App\Features\Trips\Application\UseCases\UpdateTripUseCase;
use App\Features\Trips\Application\UseCases\VerifyTripDriverHandoverUseCase;
use App\Features\Trips\Domain\Entities\TripEntity;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Shared\Domain\Pagination\PaginatedResult;

class TripService
{
    public function __construct(
        private readonly ListTripsUseCase $listTrips,
        private readonly GetTripUseCase $getTrip,
        private readonly CreateTripUseCase $createTrip,
        private readonly UpdateTripUseCase $updateTrip,
        private readonly DeleteTripUseCase $deleteTrip,
        private readonly AssignShipmentUseCase $assignShipment,
        private readonly UnassignShipmentUseCase $unassignShipment,
        private readonly DepartTripUseCase $departTrip,
        private readonly ArriveTripUseCase $arriveTrip,
        private readonly VerifyTripDriverHandoverUseCase $verifyDriverHandover,
        private readonly CancelTripUseCase $cancelTrip,
    ) {}

    /**
     * @param  array{status?: TripStatus|null, source_branch_id?: int|null, destination_branch_id?: int|null, driver_user_id?: int|null}  $filters
     * @return PaginatedResult<int, TripEntity>
     */
    public function paginate(int $perPage = 15, array $filters = []): PaginatedResult
    {
        return $this->listTrips->execute($perPage, $filters);
    }

    /**
     * @return PaginatedResult<int, TripEntity>
     */
    public function paginateForDriver(int $driverUserId, int $perPage = 15, ?TripStatus $status = null): PaginatedResult
    {
        return $this->listTrips->forDriver($driverUserId, $perPage, $status);
    }

    /**
     * @return PaginatedResult<int, TripEntity>
     */
    public function paginateForBranch(int $branchId, int $perPage = 15, ?TripStatus $status = null): PaginatedResult
    {
        return $this->listTrips->forBranch($branchId, $perPage, $status);
    }

    public function find(int $id): ?TripEntity
    {
        return $this->getTrip->execute($id);
    }

    public function findForBranch(int $id, int $branchId): ?TripEntity
    {
        return $this->getTrip->forBranch($id, $branchId);
    }

    public function findForDriver(int $id, int $driverUserId): ?TripEntity
    {
        return $this->getTrip->forDriver($id, $driverUserId);
    }

    public function create(User $actor, CreateTripDTO $dto): TripEntity
    {
        return $this->createTrip->execute($actor, $dto);
    }

    public function update(User $actor, int $tripId, UpdateTripDTO $dto): TripEntity
    {
        return $this->updateTrip->execute($actor, $tripId, $dto);
    }

    public function delete(User $actor, int $tripId): bool
    {
        return $this->deleteTrip->execute($actor, $tripId);
    }

    public function assignShipment(User $actor, int $tripId, int $shipmentId): TripEntity
    {
        return $this->assignShipment->execute($actor, $tripId, $shipmentId);
    }

    public function unassignShipment(User $actor, int $tripId, int $shipmentId): TripEntity
    {
        return $this->unassignShipment->execute($actor, $tripId, $shipmentId);
    }

    /**
     * @return array{trip: TripEntity, otp_code: string}
     */
    public function depart(User $actor, int $tripId): array
    {
        return $this->departTrip->execute($actor, $tripId);
    }

    public function arrive(User $actor, int $tripId, string $code): TripEntity
    {
        return $this->arriveTrip->execute($actor, $tripId, $code);
    }

    public function verifyDriverHandover(User $actor, int $tripId, string $code): TripEntity
    {
        return $this->verifyDriverHandover->execute($actor, $tripId, $code);
    }

    public function cancel(User $actor, int $tripId): TripEntity
    {
        return $this->cancelTrip->execute($actor, $tripId);
    }
}

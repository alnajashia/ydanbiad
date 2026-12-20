<?php

namespace App\Features\Trips\Infrastructure\Persistence\Repositories;

use App\Features\Trips\Domain\Entities\TripEntity;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Domain\Repositories\TripRepositoryInterface;
use App\Features\Trips\Infrastructure\Persistence\Mappers\TripMapper;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Shared\Domain\Pagination\PaginatedResult;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class EloquentTripRepository implements TripRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): TripEntity
    {
        $model = Trip::create($data);

        return TripMapper::toEntity($this->withAggregates($model)->firstOrFail());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $tripId, array $data): TripEntity
    {
        $model = Trip::query()->findOrFail($tripId);
        $model->update($data);
        $model->refresh();

        return TripMapper::toEntity($this->withAggregates($model)->firstOrFail());
    }

    public function delete(int $tripId): bool
    {
        $model = Trip::query()->find($tripId);

        if ($model === null) {
            return false;
        }

        return (bool) $model->delete();
    }

    public function findById(int $id): ?TripEntity
    {
        $model = $this->withAggregates(Trip::query())
            ->with('shipments')
            ->find($id);

        return $model !== null ? TripMapper::toEntity($model) : null;
    }

    public function findByIdForDriver(int $id, int $driverUserId): ?TripEntity
    {
        $model = $this->withAggregates(Trip::query())
            ->with('shipments')
            ->where('driver_user_id', $driverUserId)
            ->find($id);

        return $model !== null ? TripMapper::toEntity($model) : null;
    }

    public function findByIdForBranch(int $id, int $branchId): ?TripEntity
    {
        $model = $this->withAggregates(Trip::query())
            ->with('shipments')
            ->where(function ($query) use ($branchId): void {
                $query->where('source_branch_id', $branchId)
                    ->orWhere('destination_branch_id', $branchId);
            })
            ->find($id);

        return $model !== null ? TripMapper::toEntity($model) : null;
    }

    /**
     * @param  array{status?: TripStatus|null, source_branch_id?: int|null, destination_branch_id?: int|null, driver_user_id?: int|null}  $filters
     * @return PaginatedResult<int, TripEntity>
     */
    public function paginate(int $perPage = 15, array $filters = []): PaginatedResult
    {
        $query = $this->withAggregates(Trip::query()->latest());

        if (($filters['status'] ?? null) instanceof TripStatus) {
            $query->where('status', $filters['status']->value);
        }

        foreach (['source_branch_id', 'destination_branch_id', 'driver_user_id'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        return $this->mapPaginator($query->paginate($perPage));
    }

    /**
     * @return PaginatedResult<int, TripEntity>
     */
    public function paginateForDriver(int $driverUserId, int $perPage = 15, ?TripStatus $status = null): PaginatedResult
    {
        $query = $this->withAggregates(Trip::query()->latest())
            ->where('driver_user_id', $driverUserId);

        if ($status !== null) {
            $query->where('status', $status->value);
        }

        return $this->mapPaginator($query->paginate($perPage));
    }

    public function paginateForBranch(int $branchId, int $perPage = 15, ?TripStatus $status = null): PaginatedResult
    {
        $query = $this->withAggregates(Trip::query()->latest())
            ->where(function ($query) use ($branchId): void {
                $query->where('source_branch_id', $branchId)
                    ->orWhere('destination_branch_id', $branchId);
            });

        if ($status !== null) {
            $query->where('status', $status->value);
        }

        return $this->mapPaginator($query->paginate($perPage));
    }

    public function tripNumberExists(string $tripNumber): bool
    {
        return Trip::query()->where('trip_number', $tripNumber)->exists();
    }

    public function vehicleHasActiveTrip(int $vehicleId): bool
    {
        return Trip::query()
            ->where('vehicle_id', $vehicleId)
            ->whereIn('status', array_map(fn (TripStatus $status): string => $status->value, TripStatus::active()))
            ->exists();
    }

    /**
     * Attach the computed aggregates (shipments count + total weight) that
     * TripEntity exposes; they are never stored on the trips table. The
     * driver relation is eager-loaded here too, so every trip payload
     * carries the driver's name/phone without N+1 queries.
     */
    private function withAggregates(Trip|Builder $query): Builder
    {
        if ($query instanceof Trip) {
            $query = $query->newQuery()->whereKey($query->getKey());
        }

        return $query
            ->with([
                'driver:id,full_name,phone',
                'sourceBranch:id,name',
                'destinationBranch:id,name',
                'vehicle:id,plate_number,model,type',
                'vehicle.vehicleType:code,name_ar',
            ])
            ->withCount('shipments')
            ->withSum('shipments', 'total_weight');
    }

    /**
     * @param  LengthAwarePaginator<int, Trip>  $paginator
     * @return PaginatedResult<int, TripEntity>
     */
    private function mapPaginator(LengthAwarePaginator $paginator): PaginatedResult
    {
        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (Trip $model): TripEntity => TripMapper::toEntity($model),
            ),
        );

        return new PaginatedResult(
            items: $paginator->items(),
            total: $paginator->total(),
            perPage: $paginator->perPage(),
            currentPage: $paginator->currentPage(),
        );
    }
}

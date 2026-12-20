<?php

namespace App\Features\Fleet\Infrastructure\Persistence\Repositories;

use App\Features\Fleet\Domain\Entities\DriverSummaryEntity;
use App\Features\Fleet\Domain\Repositories\DriverRepositoryInterface;
use App\Features\Fleet\Infrastructure\Persistence\Mappers\DriverSummaryMapper;
use App\Features\Fleet\Infrastructure\Persistence\Models\Vehicle;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Shared\Domain\Pagination\PaginatedResult;

class EloquentDriverRepository implements DriverRepositoryInterface
{
    /**
     * @return PaginatedResult<int, DriverSummaryEntity>
     */
    public function paginateDrivers(int $perPage = 15): PaginatedResult
    {
        $paginator = User::query()
            ->where('role', UserRole::Driver->value)
            ->latest()
            ->paginate($perPage);

        $vehiclesByUser = Vehicle::query()
            ->whereIn('user_id', $paginator->getCollection()->pluck('id'))
            ->latest()
            ->get()
            ->groupBy('user_id');

        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (User $user): DriverSummaryEntity => DriverSummaryMapper::toEntity(
                    $user,
                    $vehiclesByUser->get($user->id, collect()),
                ),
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

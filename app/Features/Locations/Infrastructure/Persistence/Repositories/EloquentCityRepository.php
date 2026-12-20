<?php

namespace App\Features\Locations\Infrastructure\Persistence\Repositories;

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Locations\Domain\Entities\CityEntity;
use App\Features\Locations\Domain\Repositories\CityRepositoryInterface;
use App\Features\Locations\Infrastructure\Persistence\Mappers\CityMapper;
use App\Shared\Domain\Pagination\PaginatedResult;

class EloquentCityRepository implements CityRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): CityEntity
    {
        $model = City::create($data);

        return CityMapper::toEntity($model);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $cityId, array $data): CityEntity
    {
        $model = City::query()->findOrFail($cityId);
        $model->update($data);
        $model->refresh();

        return CityMapper::toEntity($model);
    }

    public function delete(int $cityId): bool
    {
        $model = City::query()->find($cityId);

        if ($model === null) {
            return false;
        }

        return (bool) $model->delete();
    }

    public function findById(int $id): ?CityEntity
    {
        $model = City::query()->find($id);

        return $model !== null ? CityMapper::toEntity($model) : null;
    }

    /**
     * @return PaginatedResult<int, CityEntity>
     */
    public function paginate(int $perPage = 15): PaginatedResult
    {
        $paginator = City::query()->latest()->paginate($perPage);

        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (City $model): CityEntity => CityMapper::toEntity($model),
            ),
        );

        return new PaginatedResult(
            items: $paginator->items(),
            total: $paginator->total(),
            perPage: $paginator->perPage(),
            currentPage: $paginator->currentPage(),
        );
    }

    public function countDistricts(int $cityId): int
    {
        return District::query()->where('city_id', $cityId)->count();
    }

    public function countBranches(int $cityId): int
    {
        return Branch::query()->where('city_id', $cityId)->count();
    }
}

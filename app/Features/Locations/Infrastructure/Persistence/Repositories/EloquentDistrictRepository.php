<?php

namespace App\Features\Locations\Infrastructure\Persistence\Repositories;

use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Locations\Domain\Entities\DistrictEntity;
use App\Features\Locations\Domain\Repositories\DistrictRepositoryInterface;
use App\Features\Locations\Infrastructure\Persistence\Mappers\DistrictMapper;
use App\Shared\Domain\Pagination\PaginatedResult;

class EloquentDistrictRepository implements DistrictRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): DistrictEntity
    {
        $model = District::create($data);

        return DistrictMapper::toEntity($model);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $districtId, array $data): DistrictEntity
    {
        $model = District::query()->findOrFail($districtId);
        $model->update($data);
        $model->refresh();

        return DistrictMapper::toEntity($model);
    }

    public function delete(int $districtId): bool
    {
        $model = District::query()->find($districtId);

        if ($model === null) {
            return false;
        }

        return (bool) $model->delete();
    }

    public function findById(int $id): ?DistrictEntity
    {
        $model = District::query()->find($id);

        return $model !== null ? DistrictMapper::toEntity($model) : null;
    }

    /**
     * @return PaginatedResult<int, DistrictEntity>
     */
    public function paginate(int $perPage = 15, ?int $cityId = null): PaginatedResult
    {
        // Stable order (grouped by city, then id). The previous
        // `latest()` ordered by `created_at DESC`; the seeder inserts
        // all 333 districts within the same second, so ties made the
        // first page an arbitrary mix and a city filter applied
        // client-side over that page showed 0 districts for some
        // cities (e.g. Taiz) and a few for others (e.g. Al Hudaydah).
        $query = District::query()->orderBy('city_id')->orderBy('id');

        if ($cityId !== null) {
            $query->where('city_id', $cityId);
        }

        $paginator = $query->paginate($perPage);

        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (District $model): DistrictEntity => DistrictMapper::toEntity($model),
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

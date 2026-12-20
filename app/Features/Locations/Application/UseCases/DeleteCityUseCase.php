<?php

namespace App\Features\Locations\Application\UseCases;

use App\Features\Locations\Domain\Repositories\CityRepositoryInterface;
use Illuminate\Validation\ValidationException;

class DeleteCityUseCase
{
    public function __construct(
        private readonly CityRepositoryInterface $cities,
    ) {}

    public function execute(int $cityId): bool
    {
        if ($this->cities->countDistricts($cityId) > 0 || $this->cities->countBranches($cityId) > 0) {
            throw ValidationException::withMessages([
                'city' => [__('errors.city_has_districts_or_branches')],
            ]);
        }

        return $this->cities->delete($cityId);
    }
}

<?php

namespace App\Features\Locations\Presentation\Http\Controllers;

use App\Features\Locations\Application\DTOs\CreateCityDTO;
use App\Features\Locations\Application\DTOs\UpdateCityDTO;
use App\Features\Locations\Application\Services\CityService;
use App\Features\Locations\Presentation\Http\Requests\StoreCityRequest;
use App\Features\Locations\Presentation\Http\Requests\UpdateCityRequest;
use App\Features\Locations\Presentation\Http\Resources\CityResource;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CityController extends Controller
{
    public function __construct(
        private readonly CityService $cityService,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return CityResource::collection(PaginatorAdapter::toLengthAwarePaginator($this->cityService->paginate($perPage), $request));
    }

    public function store(StoreCityRequest $request): JsonResponse
    {
        $city = $this->cityService->create(CreateCityDTO::toDto($request->validated()));

        return response()->json(['city' => new CityResource($city)], 201);
    }

    public function show(int $city): JsonResponse
    {
        $entity = $this->cityService->find($city);

        if ($entity === null) {
            abort(404);
        }

        return response()->json(['city' => new CityResource($entity)]);
    }

    public function update(UpdateCityRequest $request, int $city): JsonResponse
    {
        $entity = $this->cityService->find($city);

        if ($entity === null) {
            abort(404);
        }

        $updated = $this->cityService->update($city, UpdateCityDTO::toDto($request->validated()));

        return response()->json(['city' => new CityResource($updated)]);
    }

    public function destroy(int $city): JsonResponse
    {
        $entity = $this->cityService->find($city);

        if ($entity === null) {
            abort(404);
        }

        $this->cityService->delete($city);

        return response()->json(['message' => 'City deleted.']);
    }
}

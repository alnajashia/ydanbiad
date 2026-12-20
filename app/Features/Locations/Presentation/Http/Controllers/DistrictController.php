<?php

namespace App\Features\Locations\Presentation\Http\Controllers;

use App\Features\Locations\Application\DTOs\CreateDistrictDTO;
use App\Features\Locations\Application\DTOs\UpdateDistrictDTO;
use App\Features\Locations\Application\Services\DistrictService;
use App\Features\Locations\Presentation\Http\Requests\StoreDistrictRequest;
use App\Features\Locations\Presentation\Http\Requests\UpdateDistrictRequest;
use App\Features\Locations\Presentation\Http\Resources\DistrictResource;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DistrictController extends Controller
{
    public function __construct(
        private readonly DistrictService $districtService,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $cityId = $request->integer('city_id') ?: null;

        return DistrictResource::collection(PaginatorAdapter::toLengthAwarePaginator($this->districtService->paginate($perPage, $cityId), $request));
    }

    public function store(StoreDistrictRequest $request): JsonResponse
    {
        $district = $this->districtService->create(CreateDistrictDTO::toDto($request->validated()));

        return response()->json(['district' => new DistrictResource($district)], 201);
    }

    public function show(int $district): JsonResponse
    {
        $entity = $this->districtService->find($district);

        if ($entity === null) {
            abort(404);
        }

        return response()->json(['district' => new DistrictResource($entity)]);
    }

    public function update(UpdateDistrictRequest $request, int $district): JsonResponse
    {
        $entity = $this->districtService->find($district);

        if ($entity === null) {
            abort(404);
        }

        $updated = $this->districtService->update($district, UpdateDistrictDTO::toDto($request->validated()));

        return response()->json(['district' => new DistrictResource($updated)]);
    }

    public function destroy(int $district): JsonResponse
    {
        $entity = $this->districtService->find($district);

        if ($entity === null) {
            abort(404);
        }

        $this->districtService->delete($district);

        return response()->json(['message' => 'District deleted.']);
    }
}

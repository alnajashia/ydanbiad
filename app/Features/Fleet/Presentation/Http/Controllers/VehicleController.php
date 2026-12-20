<?php

namespace App\Features\Fleet\Presentation\Http\Controllers;

use App\Features\Fleet\Application\DTOs\CreateVehicleDTO;
use App\Features\Fleet\Application\DTOs\UpdateVehicleDTO;
use App\Features\Fleet\Application\Services\VehicleService;
use App\Features\Fleet\Domain\Enums\VehicleStatus;
use App\Features\Fleet\Presentation\Http\Requests\StoreVehicleRequest;
use App\Features\Fleet\Presentation\Http\Requests\UpdateVehicleRequest;
use App\Features\Fleet\Presentation\Http\Resources\VehicleResource;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class VehicleController extends Controller
{
    public function __construct(
        private readonly VehicleService $vehicleService,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $userId = $request->integer('user_id') ?: null;
        $status = VehicleStatus::tryFrom((string) $request->input('status', ''));

        return VehicleResource::collection(PaginatorAdapter::toLengthAwarePaginator($this->vehicleService->paginate($perPage, $userId, $status), $request));
    }

    public function store(StoreVehicleRequest $request): JsonResponse
    {
        $vehicle = $this->vehicleService->create(CreateVehicleDTO::toDto($request->validated()));

        return response()->json(['vehicle' => new VehicleResource($vehicle)], 201);
    }

    public function show(int $vehicle): JsonResponse
    {
        $entity = $this->vehicleService->find($vehicle);

        if ($entity === null) {
            abort(404);
        }

        return response()->json(['vehicle' => new VehicleResource($entity)]);
    }

    public function update(UpdateVehicleRequest $request, int $vehicle): JsonResponse
    {
        $entity = $this->vehicleService->find($vehicle);

        if ($entity === null) {
            abort(404);
        }

        $updated = $this->vehicleService->update($vehicle, UpdateVehicleDTO::toDto($request->validated()));

        return response()->json(['vehicle' => new VehicleResource($updated)]);
    }

    public function destroy(int $vehicle): JsonResponse
    {
        $entity = $this->vehicleService->find($vehicle);

        if ($entity === null) {
            abort(404);
        }

        $this->vehicleService->delete($vehicle);

        return response()->json(['message' => 'Vehicle deleted.']);
    }
}

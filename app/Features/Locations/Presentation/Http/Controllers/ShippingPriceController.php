<?php

namespace App\Features\Locations\Presentation\Http\Controllers;

use App\Features\Locations\Application\DTOs\CreateShippingPriceDTO;
use App\Features\Locations\Application\DTOs\UpdateShippingPriceDTO;
use App\Features\Locations\Application\Services\ShippingPriceService;
use App\Features\Locations\Presentation\Http\Requests\StoreShippingPriceRequest;
use App\Features\Locations\Presentation\Http\Requests\UpdateShippingPriceRequest;
use App\Features\Locations\Presentation\Http\Resources\ShippingPriceResource;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ShippingPriceController extends Controller
{
    public function __construct(
        private readonly ShippingPriceService $shippingPriceService,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $sourceCityId = $request->integer('source_city_id') ?: null;
        $destinationCityId = $request->integer('destination_city_id') ?: null;

        return ShippingPriceResource::collection(PaginatorAdapter::toLengthAwarePaginator(
            $this->shippingPriceService->paginate($perPage, $sourceCityId, $destinationCityId),
            $request,
        ));
    }

    public function store(StoreShippingPriceRequest $request): JsonResponse
    {
        $price = $this->shippingPriceService->create(CreateShippingPriceDTO::toDto($request->validated()));

        return response()->json(['price' => new ShippingPriceResource($price)], 201);
    }

    public function show(int $price): JsonResponse
    {
        $entity = $this->shippingPriceService->find($price);

        if ($entity === null) {
            abort(404);
        }

        return response()->json(['price' => new ShippingPriceResource($entity)]);
    }

    public function update(UpdateShippingPriceRequest $request, int $price): JsonResponse
    {
        $entity = $this->shippingPriceService->find($price);

        if ($entity === null) {
            abort(404);
        }

        $updated = $this->shippingPriceService->update($price, UpdateShippingPriceDTO::toDto($request->validated()));

        return response()->json(['price' => new ShippingPriceResource($updated)]);
    }

    public function destroy(int $price): JsonResponse
    {
        $entity = $this->shippingPriceService->find($price);

        if ($entity === null) {
            abort(404);
        }

        $this->shippingPriceService->delete($price);

        return response()->json(['message' => 'Shipping price deleted.']);
    }
}

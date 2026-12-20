<?php

namespace App\Features\Trips\Presentation\Http\Controllers;

use App\Features\Trips\Application\Services\TripService;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Presentation\Http\Resources\TripResource;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DriverTripController extends Controller
{
    public function __construct(
        private readonly TripService $tripService,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $status = TripStatus::tryFrom((string) $request->input('status'));

        return TripResource::collection(PaginatorAdapter::toLengthAwarePaginator(
            $this->tripService->paginateForDriver($request->user()->id, $perPage, $status),
            $request,
        ));
    }

    public function show(Request $request, int $trip): JsonResponse
    {
        $entity = $this->tripService->findForDriver($trip, $request->user()->id);

        if ($entity === null) {
            abort(404);
        }

        return response()->json(['trip' => new TripResource($entity)]);
    }
}

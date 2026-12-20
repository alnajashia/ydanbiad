<?php

namespace App\Features\Trips\Presentation\Http\Controllers;

use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Trips\Application\Services\TripService;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Presentation\Http\Resources\TripResource;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Warehouse keeper trip views: the trips touching the keeper's own branch
 * (as source — handover to the driver — or as destination — receipt).
 * The keeper never sees other branches' trips.
 */
class KeeperTripController extends Controller
{
    public function __construct(
        private readonly TripService $tripService,
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $keeper = $this->employees->findByUserId($request->user()->id);

        if ($keeper === null) {
            return TripResource::collection(collect());
        }

        return TripResource::collection(PaginatorAdapter::toLengthAwarePaginator(
            $this->tripService->paginateForBranch(
                $keeper->branchId,
                $perPage,
                TripStatus::tryFrom((string) $request->input('status')),
            ),
            $request,
        ));
    }

    public function show(Request $request, int $trip): JsonResponse
    {
        $keeper = $this->employees->findByUserId($request->user()->id);
        $entity = $keeper !== null
            ? $this->tripService->findForBranch($trip, $keeper->branchId)
            : null;

        if ($entity === null) {
            abort(404);
        }

        return response()->json(['trip' => new TripResource($entity)]);
    }
}

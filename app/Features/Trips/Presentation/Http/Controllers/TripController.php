<?php

namespace App\Features\Trips\Presentation\Http\Controllers;

use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Trips\Application\DTOs\CreateTripDTO;
use App\Features\Trips\Application\DTOs\UpdateTripDTO;
use App\Features\Trips\Application\Services\TripService;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Presentation\Http\Requests\AssignTripShipmentRequest;
use App\Features\Trips\Presentation\Http\Requests\StoreTripRequest;
use App\Features\Trips\Presentation\Http\Requests\UpdateTripRequest;
use App\Features\Trips\Presentation\Http\Requests\VerifyTripOtpRequest;
use App\Features\Trips\Presentation\Http\Resources\TripResource;
use App\Features\Users\Domain\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TripController extends Controller
{
    public function __construct(
        private readonly TripService $tripService,
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        // Branch staff only ever see trips touching their own branch —
        // enforced here, not just in the UI.
        $branchId = $this->ownBranchId($request);

        if ($branchId !== null) {
            return TripResource::collection(PaginatorAdapter::toLengthAwarePaginator(
                $this->tripService->paginateForBranch(
                    $branchId,
                    $perPage,
                    TripStatus::tryFrom((string) $request->input('status')),
                ),
                $request,
            ));
        }

        return TripResource::collection(PaginatorAdapter::toLengthAwarePaginator(
            $this->tripService->paginate($perPage, [
                'status' => TripStatus::tryFrom((string) $request->input('status')),
                'source_branch_id' => $request->integer('source_branch_id') ?: null,
                'destination_branch_id' => $request->integer('destination_branch_id') ?: null,
                'driver_user_id' => $request->integer('driver_user_id') ?: null,
            ]),
            $request,
        ));
    }

    public function store(StoreTripRequest $request): JsonResponse
    {
        $trip = $this->tripService->create($request->user(), CreateTripDTO::toDto($request->validated()));

        return response()->json(['trip' => new TripResource($trip)], 201);
    }

    public function show(Request $request, int $trip): JsonResponse
    {
        $branchId = $this->ownBranchId($request);

        $entity = $branchId !== null
            ? $this->tripService->findForBranch($trip, $branchId)
            : $this->tripService->find($trip);

        if ($entity === null) {
            abort(404);
        }

        return response()->json(['trip' => new TripResource($entity)]);
    }

    /**
     * The actor's own branch when they are branch staff (employee or
     * branch manager); null for admins, who may see every branch.
     */
    private function ownBranchId(Request $request): ?int
    {
        $user = $request->user();

        if ($user === null || ! in_array($user->role, [UserRole::Employee, UserRole::BranchManager], true)) {
            return null;
        }

        return $this->employees->findByUserId($user->id)?->branchId;
    }

    public function update(UpdateTripRequest $request, int $trip): JsonResponse
    {
        if ($this->tripService->find($trip) === null) {
            abort(404);
        }

        $updated = $this->tripService->update($request->user(), $trip, UpdateTripDTO::toDto($request->validated()));

        return response()->json(['trip' => new TripResource($updated)]);
    }

    public function destroy(Request $request, int $trip): JsonResponse
    {
        if ($this->tripService->find($trip) === null) {
            abort(404);
        }

        $this->tripService->delete($request->user(), $trip);

        return response()->json(['message' => 'Trip deleted.']);
    }

    public function assignShipment(AssignTripShipmentRequest $request, int $trip): JsonResponse
    {
        $entity = $this->tripService->assignShipment(
            $request->user(),
            $trip,
            (int) $request->validated('shipment_id'),
        );

        return response()->json(['trip' => new TripResource($entity)]);
    }

    public function unassignShipment(Request $request, int $trip, int $shipment): JsonResponse
    {
        $entity = $this->tripService->unassignShipment($request->user(), $trip, $shipment);

        return response()->json(['trip' => new TripResource($entity)]);
    }

    /**
     * Departure returns the trip OTP with the trip: the driver shows this
     * same code at the source handover and at the destination receipt.
     * The OTP is never part of the general trip resource.
     */
    public function depart(Request $request, int $trip): JsonResponse
    {
        $result = $this->tripService->depart($request->user(), $trip);

        return response()->json([
            'trip' => new TripResource($result['trip']),
            'otp_code' => $result['otp_code'],
        ]);
    }

    public function arrive(VerifyTripOtpRequest $request, int $trip): JsonResponse
    {
        $entity = $this->tripService->arrive($request->user(), $trip, $request->validated('code'));

        return response()->json(['trip' => new TripResource($entity)]);
    }

    /**
     * Source-branch handover: the keeper/employee verifies the trip OTP
     * the driver shows when the shipments are handed over.
     */
    public function verifyDriverHandover(VerifyTripOtpRequest $request, int $trip): JsonResponse
    {
        $entity = $this->tripService->verifyDriverHandover($request->user(), $trip, $request->validated('code'));

        return response()->json([
            'message' => 'Trip handed over to the driver.',
            'trip' => new TripResource($entity),
        ]);
    }

    public function cancel(Request $request, int $trip): JsonResponse
    {
        $entity = $this->tripService->cancel($request->user(), $trip);

        return response()->json(['trip' => new TripResource($entity)]);
    }
}

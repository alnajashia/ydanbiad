<?php

namespace App\Features\Customers\Presentation\Http\Controllers;

use App\Features\Customers\Application\DTOs\CreateShipmentDTO;
use App\Features\Customers\Application\Services\CustomerService;
use App\Features\Customers\Application\UseCases\CancelShipmentUseCase;
use App\Features\Customers\Application\UseCases\CreateCustomerShipmentUseCase;
use App\Features\Customers\Application\UseCases\DeleteCustomerShipmentUseCase;
use App\Features\Customers\Application\UseCases\UncancelShipmentUseCase;
use App\Features\Customers\Application\UseCases\UpdateCustomerShipmentUseCase;
use App\Features\Customers\Application\UseCases\VerifyShipmentReceiptUseCase;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Presentation\Http\Requests\StoreCustomerShipmentRequest;
use App\Features\Customers\Presentation\Http\Requests\VerifyShipmentReceiptRequest;
use App\Features\Customers\Presentation\Http\Resources\ShipmentResource;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerShipmentController extends Controller
{
    public function __construct(
        private readonly CustomerService $customerService,
        private readonly CreateCustomerShipmentUseCase $createShipment,
        private readonly UpdateCustomerShipmentUseCase $updateShipment,
        private readonly DeleteCustomerShipmentUseCase $deleteShipment,
        private readonly CancelShipmentUseCase $cancelShipment,
        private readonly UncancelShipmentUseCase $uncancelShipment,
        private readonly VerifyShipmentReceiptUseCase $verifyReceipt,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $customer = $this->customerService->findOrCreateForUser($request->user()->id);
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $status = $request->string('status')->trim()->toString();
        $search = $request->string('q')->trim()->toString();

        $baseQuery = Shipment::query()->where('customer_id', $customer->id);

        $grouped = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $counts = [
            'all' => (int) $grouped->sum(),
            'awaiting_pickup' => (int) ($grouped[ShipmentStatus::AwaitingPickup->value] ?? 0),
            'to_source_branch' => (int) ($grouped[ShipmentStatus::ToSourceBranch->value] ?? 0),
            'in_transit' => (int) ($grouped[ShipmentStatus::InTransit->value] ?? 0),
            'at_source_branch' => (int) ($grouped[ShipmentStatus::AtSourceBranch->value] ?? 0),
            'delivered' => (int) ($grouped[ShipmentStatus::Delivered->value] ?? 0),
        ];

        $query = (clone $baseQuery)
            ->with(['senderBranch', 'receiverBranch', 'schedule'])
            ->withCount('parcels')
            ->latest();

        if ($status !== '' && ShipmentStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        if ($request->boolean('favorites_only')) {
            $query->where('is_favorite', true);
        }

        if ($search !== '') {
            $likeOp = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function ($q) use ($search, $likeOp): void {
                $q->where('tracking_number', $likeOp, "%{$search}%")
                    ->orWhere('recipient_phone', $likeOp, "%{$search}%")
                    ->orWhere('recipient_name', $likeOp, "%{$search}%");
            });
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => ShipmentResource::collection($paginator->items()),
            'counts' => $counts,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function store(StoreCustomerShipmentRequest $request): JsonResponse
    {
        $shipment = $this->createShipment->execute(
            $request->user(),
            CreateShipmentDTO::toDto($request->validated()),
        );

        return response()->json([
            'shipment' => new ShipmentResource($shipment),
            'message' => 'Shipment created successfully.',
        ], 201);
    }

    /**
     * Sender edits their shipment while it is still with them
     * (awaiting_pickup). Same payload as creation.
     */
    public function update(StoreCustomerShipmentRequest $request, int $shipment): JsonResponse
    {
        $customer = $this->customerService->findOrCreateForUser($request->user()->id);
        $model = Shipment::query()
            ->where('id', $shipment)
            ->where('customer_id', $customer->id)
            ->first();

        if ($model === null) {
            abort(404);
        }

        $updated = $this->updateShipment->execute(
            $request->user(),
            $model,
            CreateShipmentDTO::toDto($request->validated()),
        );

        return response()->json([
            'shipment' => new ShipmentResource($updated),
            'message' => 'Shipment updated successfully.',
        ]);
    }

    /**
     * Sender deletes their shipment while it is still with them
     * (awaiting_pickup).
     */
    public function destroy(Request $request, int $shipment): JsonResponse
    {
        $customer = $this->customerService->findOrCreateForUser($request->user()->id);
        $model = Shipment::query()
            ->where('id', $shipment)
            ->where('customer_id', $customer->id)
            ->first();

        if ($model === null) {
            abort(404);
        }

        $this->deleteShipment->execute($request->user(), $model);

        return response()->json(['message' => 'Shipment deleted successfully.']);
    }

    /**
     * Sender cancels his shipment while it is still with him: a
     * status change only, no courier is sent, and he can undo it.
     */
    public function cancel(Request $request, int $shipment): JsonResponse
    {
        $model = $this->ownShipment($request, $shipment);

        $updated = $this->cancelShipment->execute($request->user(), $model, senderScope: true);

        return response()->json([
            'shipment' => new ShipmentResource($updated),
            'message' => 'Shipment cancelled.',
        ]);
    }

    /**
     * Sender undoes his cancellation; the journey continues.
     */
    public function uncancel(Request $request, int $shipment): JsonResponse
    {
        $model = $this->ownShipment($request, $shipment);

        $updated = $this->uncancelShipment->execute($request->user(), $model, senderScope: true);

        return response()->json([
            'shipment' => new ShipmentResource($updated),
            'message' => 'Shipment cancellation undone.',
        ]);
    }

    private function ownShipment(Request $request, int $shipment): Shipment
    {
        $customer = $this->customerService->findOrCreateForUser($request->user()->id);
        $model = Shipment::query()
            ->where('id', $shipment)
            ->where('customer_id', $customer->id)
            ->first();

        if ($model === null) {
            abort(404);
        }

        return $model;
    }

    public function show(Request $request, int $shipment): JsonResponse
    {
        $customer = $this->customerService->findOrCreateForUser($request->user()->id);
        $model = Shipment::query()
            ->where('id', $shipment)
            ->where('customer_id', $customer->id)
            ->with(['parcels', 'schedule', 'trackingEvents', 'senderBranch', 'receiverBranch'])
            ->first();

        if ($model === null) {
            abort(404);
        }

        return response()->json(['shipment' => new ShipmentResource($model)]);
    }

    public function track(Request $request, string $trackingNumber): JsonResponse
    {
        $customer = $this->customerService->findOrCreateForUser($request->user()->id);
        $model = Shipment::query()
            ->where('tracking_number', $trackingNumber)
            ->where('customer_id', $customer->id)
            ->with(['parcels', 'schedule', 'trackingEvents', 'senderBranch', 'receiverBranch'])
            ->first();

        if ($model === null) {
            abort(404, __('errors.shipment_not_found'));
        }

        return response()->json(['shipment' => new ShipmentResource($model)]);
    }

    public function toggleFavorite(Request $request, int $shipment): JsonResponse
    {
        $customer = $this->customerService->findOrCreateForUser($request->user()->id);
        $model = Shipment::query()
            ->where('id', $shipment)
            ->where('customer_id', $customer->id)
            ->first();

        if ($model === null) {
            abort(404);
        }

        $model->update(['is_favorite' => ! $model->is_favorite]);

        return response()->json([
            'id' => $model->id,
            'is_favorite' => (bool) $model->is_favorite,
        ]);
    }

    public function verifyReceipt(VerifyShipmentReceiptRequest $request, int $shipment): JsonResponse
    {
        $customer = $this->customerService->findOrCreateForUser($request->user()->id);
        $model = Shipment::query()
            ->where('id', $shipment)
            ->where('customer_id', $customer->id)
            ->first();

        if ($model === null) {
            abort(404);
        }

        $outcome = $this->verifyReceipt->execute($model, $request->validated('code'), $request->user());

        return response()->json([
            'message' => 'Shipment receipt verified successfully.',
            'branch_confirmation_code' => $outcome['branch_confirmation_code'],
            'shipment' => new ShipmentResource($outcome['shipment']),
        ]);
    }
}

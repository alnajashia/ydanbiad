<?php

namespace App\Features\Customers\Presentation\Http\Controllers;

use App\Features\Customers\Application\Services\ShipmentPricingService;
use App\Features\Customers\Application\UseCases\StartCourierDeliveryUseCase;
use App\Features\Customers\Application\UseCases\VerifyCourierPickupUseCase;
use App\Features\Customers\Domain\Enums\CourierTaskKind;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Presentation\Http\Requests\VerifyCustodyCodeRequest;
use App\Features\Customers\Presentation\Http\Resources\ShipmentResource;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The courier's own task list: shipments assigned to them for pickup from
 * the sender (still pending) and shipments assigned to them for final
 * delivery (at the destination branch / out for delivery). A courier only
 * ever sees their own tasks — other couriers' shipments are invisible.
 */
class CourierTaskController extends Controller
{
    /**
     * Delivery-side statuses that keep a shipment on the courier's list.
     *
     * @var list<ShipmentStatus>
     */
    private const DELIVERY_TASK_STATUSES = [
        ShipmentStatus::AtDestinationBranch,
        ShipmentStatus::OutForDelivery,
    ];

    public function __construct(
        private readonly VerifyCourierPickupUseCase $verifyPickup,
        private readonly StartCourierDeliveryUseCase $startDelivery,
        private readonly ShipmentPricingService $pricing,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $courierId = $request->user()->id;
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $kind = CourierTaskKind::tryFrom($request->string('kind')->trim()->toString());
        $status = $request->string('status')->trim()->toString();

        $counts = [
            'all' => $this->pickupTasksQuery($courierId)->count() + $this->deliveryTasksQuery($courierId)->count(),
            'pickup' => $this->pickupTasksQuery($courierId)->count(),
            'delivery' => $this->deliveryTasksQuery($courierId)->count(),
        ];

        $query = match ($kind) {
            CourierTaskKind::Pickup => $this->pickupTasksQuery($courierId),
            CourierTaskKind::Delivery => $this->deliveryTasksQuery($courierId),
            default => $this->allTasksQuery($courierId),
        };

        // customer.user feeds sender_name/sender_phone (WhatsApp
        // button, point 5): the assigned courier needs the sender's
        // number on a pickup task. The queries above already scope
        // to THIS courier's own tasks, so no other courier or branch
        // ever receives another sender's number.
        $query->with(['senderBranch', 'receiverBranch', 'schedule', 'customer.user'])
            ->withCount('parcels')
            ->latest();

        if ($status !== '' && ShipmentStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        $paginator = $query->paginate($perPage);

        foreach ($paginator->items() as $shipment) {
            $shipment->setAttribute('task_kind', $this->taskKindFor($courierId, $shipment));
        }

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

    public function show(Request $request, int $shipment): JsonResponse
    {
        $model = $this->findOwnTask($request->user()->id, $shipment, [
            'parcels', 'schedule', 'trackingEvents', 'senderBranch', 'receiverBranch',
            // sender_name/sender_phone for the assigned courier only
            // (findOwnTask 404s for anyone not assigned).
            'customer.user',
        ]);

        return response()->json([
            'shipment' => new ShipmentResource($model),
            'task_kind' => $this->taskKindFor($request->user()->id, $model),
        ]);
    }

    /**
     * POST /courier/tasks/{id}/price-preview — the system price for
     * the weight the courier just weighed, shown to the sender
     * BEFORE the pickup code is verified. Read-only: nothing is
     * recorded (weight/price stay null, sender branch unassigned)
     * until verify-pickup sends the same actual_weight, which then
     * stores exactly this total. Source city is the pickup city
     * (the sender branch is still null pre-receipt); a route with
     * no price row uses the default per-kg rate, so a weighed
     * shipment never previews as 0.
     */
    public function pricePreview(Request $request, int $shipment): JsonResponse
    {
        $validated = $request->validate([
            'actual_weight' => ['required', 'numeric', 'min:0.01', 'max:50000'],
        ]);

        $model = Shipment::query()
            ->where('id', $shipment)
            ->where('pickup_courier_id', $request->user()->id)
            ->where('status', ShipmentStatus::AwaitingPickup)
            ->first();

        if ($model === null) {
            abort(404);
        }

        $breakdown = $this->pricing->breakdownForActualWeight(
            $model,
            (float) $validated['actual_weight'],
        )['breakdown'];

        // Naming matches the stored shipment: total_price is the
        // shipment price (weight charge + home-pickup fee).
        // delivery_price is the separate recipient home-delivery
        // fee, usually not requested yet at pickup; the grand
        // total is shipment price + delivery price.
        $deliveryPrice = $model->delivery_fee !== null
            ? (float) $model->delivery_fee
            : null;

        return response()->json([
            'price' => [
                'price_per_kg' => $breakdown->pricePerKg,
                'total_weight' => $breakdown->totalWeight,
                'weight_charge' => $breakdown->weightCharge,
                'pickup_fee' => $breakdown->deliveryFee,
                'shipment_price' => $breakdown->total,
                'delivery_price' => $deliveryPrice,
                'total_price' => $breakdown->total,
                'grand_total' => $breakdown->total + ($deliveryPrice ?? 0.0),
            ],
        ]);
    }

    public function verifyPickup(VerifyCustodyCodeRequest $request, int $shipment): JsonResponse
    {
        $model = Shipment::query()->find($shipment);

        if ($model === null) {
            abort(404);
        }

        $outcome = $this->verifyPickup->execute(
            $request->user(),
            $model,
            $request->validated('code'),
            $request->validated('actual_weight') !== null
                ? (float) $request->validated('actual_weight')
                : null,
        );

        return response()->json([
            'message' => 'Pickup verified successfully.',
            'branch_confirmation_code' => $outcome['branch_confirmation_code'],
            'shipment' => new ShipmentResource($outcome['shipment']),
        ]);
    }

    public function startDelivery(Request $request, int $shipment): JsonResponse
    {
        $model = Shipment::query()->find($shipment);

        if ($model === null) {
            abort(404);
        }

        $updated = $this->startDelivery->execute($request->user(), $model);

        return response()->json([
            'message' => 'Shipment is now out for delivery.',
            'shipment' => new ShipmentResource($updated),
        ]);
    }

    /**
     * Shipments assigned to the courier for pickup and still awaiting it.
     *
     * @return Builder<Shipment>
     */
    private function pickupTasksQuery(int $courierId): Builder
    {
        return Shipment::query()
            ->where('pickup_courier_id', $courierId)
            ->where('status', ShipmentStatus::AwaitingPickup);
    }

    /**
     * Shipments assigned to the courier for final delivery and still on
     * that leg of the journey.
     *
     * @return Builder<Shipment>
     */
    private function deliveryTasksQuery(int $courierId): Builder
    {
        return Shipment::query()
            ->where('delivery_courier_id', $courierId)
            ->whereIn('status', self::DELIVERY_TASK_STATUSES);
    }

    /**
     * @return Builder<Shipment>
     */
    private function allTasksQuery(int $courierId): Builder
    {
        return Shipment::query()->where(function (Builder $query) use ($courierId): void {
            $query->where(function (Builder $pickup) use ($courierId): void {
                $pickup->where('pickup_courier_id', $courierId)
                    ->where('status', ShipmentStatus::AwaitingPickup);
            })->orWhere(function (Builder $delivery) use ($courierId): void {
                $delivery->where('delivery_courier_id', $courierId)
                    ->whereIn('status', self::DELIVERY_TASK_STATUSES);
            });
        });
    }

    /**
     * @param  list<string>  $relations
     */
    private function findOwnTask(int $courierId, int $shipmentId, array $relations): Shipment
    {
        $model = Shipment::query()
            ->where('id', $shipmentId)
            ->where(function (Builder $query) use ($courierId): void {
                $query->where('pickup_courier_id', $courierId)
                    ->orWhere('delivery_courier_id', $courierId);
            })
            ->with($relations)
            ->first();

        if ($model === null) {
            abort(404);
        }

        return $model;
    }

    private function taskKindFor(int $courierId, Shipment $shipment): string
    {
        if ($shipment->delivery_courier_id === $courierId
            && in_array($shipment->status, self::DELIVERY_TASK_STATUSES, true)) {
            return CourierTaskKind::Delivery->value;
        }

        return CourierTaskKind::Pickup->value;
    }
}

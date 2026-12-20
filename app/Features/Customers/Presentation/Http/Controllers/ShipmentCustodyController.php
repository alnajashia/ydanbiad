<?php

namespace App\Features\Customers\Presentation\Http\Controllers;

use App\Features\Customers\Application\UseCases\RecordActualWeightUseCase;
use App\Features\Customers\Application\UseCases\VerifyShipmentCustodyUseCase;
use App\Features\Customers\Domain\Enums\VerificationType;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Presentation\Http\Requests\VerifyCustodyCodeRequest;
use App\Features\Customers\Presentation\Http\Resources\ShipmentResource;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Custody handovers performed by staff (branch employees / couriers),
 * as opposed to the customer-owned verify-receipt flow.
 */
class ShipmentCustodyController extends Controller
{
    public function __construct(
        private readonly VerifyShipmentCustodyUseCase $verifyCustody,
        private readonly RecordActualWeightUseCase $recordActualWeight,
    ) {}

    /**
     * Confirm the branch received a shipment from a courier, using the
     * SAME pickup code the sender gave the courier (one code end-to-end).
     */
    public function verifyBranchHandover(VerifyCustodyCodeRequest $request, int $shipment): JsonResponse
    {
        $model = Shipment::query()->find($shipment);

        if ($model === null) {
            abort(404);
        }

        $outcome = $this->verifyCustody->verifyBranchHandover(
            $request->user(),
            $model,
            $request->validated('code'),
            $request->validated('actual_weight') !== null
                ? (float) $request->validated('actual_weight')
                : null,
        );

        return response()->json([
            'message' => 'Branch handover verified successfully.',
            'delivery_confirmation_code' => $outcome['delivery_confirmation_code'],
            'shipment' => new ShipmentResource($outcome['shipment']),
        ]);
    }

    /**
     * Record (or correct) the actual weight at the branch; the price
     * is calculated from it. Never assigns the sender branch.
     */
    public function recordActualWeight(Request $request, int $shipment): JsonResponse
    {
        $validated = $request->validate([
            'actual_weight' => ['required', 'numeric', 'min:0.01', 'max:50000'],
        ]);

        $model = Shipment::query()->find($shipment);

        if ($model === null) {
            abort(404);
        }

        $updated = $this->recordActualWeight->execute(
            $request->user(),
            $model,
            (float) $validated['actual_weight'],
        );

        return response()->json([
            'message' => 'Actual weight recorded successfully.',
            'shipment' => new ShipmentResource($updated),
        ]);
    }

    public function verifyDelivery(VerifyCustodyCodeRequest $request, int $shipment): JsonResponse
    {
        $model = Shipment::query()->find($shipment);

        if ($model === null) {
            abort(404);
        }

        $outcome = $this->verifyCustody->execute(
            $request->user(),
            $model,
            VerificationType::DeliveryToRecipient,
            $request->validated('code'),
        );

        return response()->json([
            'message' => 'Delivery to recipient verified successfully.',
            'shipment' => new ShipmentResource($outcome['shipment']),
        ]);
    }
}

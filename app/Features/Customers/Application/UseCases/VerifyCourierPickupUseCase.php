<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Domain\Enums\VerificationType;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\ShipmentVerification;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The assigned pickup courier collects the shipment from the sender and
 * confirms the hand-over with the sender's pickup_from_customer code (the
 * code the sender received when the shipment was created).
 *
 * ONE CODE END-TO-END: the pickup code is the same code the courier shows
 * at the branch — no second branch code is generated. It is returned so
 * the courier app can display it.
 *
 * Mirrors VerifyShipmentReceiptUseCase (the customer-owned variant).
 *
 * Shipments not assigned to the acting courier are invisible (404), the
 * same scoping the courier task endpoints use.
 *
 * @return array{shipment: Shipment, branch_confirmation_code: string}
 */
class VerifyCourierPickupUseCase
{
    public function __construct(
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $courier, Shipment $shipment, string $code): array
    {
        if ($shipment->pickup_courier_id !== $courier->id) {
            abort(404);
        }

        if ($shipment->status !== ShipmentStatus::AwaitingPickup) {
            throw ValidationException::withMessages([
                'status' => [__('errors.shipment_not_awaiting_pickup')],
            ]);
        }

        /** @var ShipmentVerification|null $verification */
        $verification = $shipment->verifications()
            ->where('verification_type', VerificationType::PickupFromCustomer)
            ->where('code', $code)
            ->whereNull('verified_at')
            ->first();

        if ($verification === null || $verification->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'code' => [__('errors.code_invalid_or_expired')],
            ]);
        }

        return DB::transaction(function () use ($shipment, $verification, $courier): array {
            $verification->update(['verified_at' => now()]);

            $oldStatus = $shipment->status;

            $shipment->update(['status' => ShipmentStatus::ToSourceBranch]);

            $shipment->trackingEvents()->create([
                'status' => ShipmentStatus::ToSourceBranch->value,
                'title' => 'تم استلام الشحنة من المرسل',
                'description' => 'استلم الموصّل الشحنة من المرسل بعد التحقق من الرمز، وهي في الطريق إلى الفرع.',
                'occurred_at' => now(),
            ]);

            $this->activity->log($courier, 'shipment.status_changed', $shipment, [
                'status' => $oldStatus->value,
            ], [
                'status' => ShipmentStatus::ToSourceBranch->value,
            ]);

            return [
                'shipment' => $shipment->fresh(['parcels', 'schedule', 'trackingEvents']),
                'branch_confirmation_code' => $verification->code,
            ];
        });
    }
}

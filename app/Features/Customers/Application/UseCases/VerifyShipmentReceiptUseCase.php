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

class VerifyShipmentReceiptUseCase
{
    public function __construct(
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * Verify a customer's receipt code (matching the VerifyReceiptScreen ->
     * ShipmentReceivedScreen flow). ONE CODE END-TO-END: the pickup code
     * is returned so the customer/courier can show the same code at the
     * branch — no second branch code is generated.
     *
     * @return array{shipment: Shipment, branch_confirmation_code: string}
     */
    public function execute(Shipment $shipment, string $code, ?User $actor = null): array
    {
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

        return DB::transaction(function () use ($shipment, $verification, $actor): array {
            $verification->update(['verified_at' => now()]);

            $oldStatus = $shipment->status;

            $shipment->update(['status' => ShipmentStatus::ToSourceBranch]);

            $shipment->trackingEvents()->create([
                'status' => ShipmentStatus::ToSourceBranch->value,
                'title' => 'تم استلام الشحنة من المرسل',
                'description' => 'تم التحقق من الرمز واستلام الطرود بنجاح.',
                'occurred_at' => now(),
            ]);

            $this->activity->log($actor, 'shipment.status_changed', $shipment, [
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

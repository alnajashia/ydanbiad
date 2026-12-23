<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Application\Services\ShipmentPricingService;
use App\Features\Customers\Domain\Enums\BranchStatus;
use App\Features\Customers\Domain\Enums\PickupMethod;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Domain\Enums\VerificationType;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\ShipmentVerification;
use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Custody-code verification for the handovers the customer-facing
 * VerifyShipmentReceiptUseCase does not cover.
 *
 * ONE CODE END-TO-END: the pickup code the sender received at shipment
 * creation is the only code for the whole first leg. The courier shows
 * that same code to the branch employee, who verifies it here — no second
 * "branch handover" code is ever generated. The verification rows are
 * looked up BY VALUE + shipment (codes are globally unique), and the
 * pickup row must already be marked verified (the courier really
 * collected the shipment) before the branch can accept it.
 *
 * The delivery_to_recipient code is a different code: it is generated
 * here at branch handover (and guaranteed again at trip arrival) and is
 * what the recipient uses for the final delivery.
 *
 * Authorization is role + assignment based (never customer ownership).
 */
class VerifyShipmentCustodyUseCase
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
        private readonly ActivityLogger $activity,
        private readonly ShipmentPricingService $pricing,
    ) {}

    /**
     * Branch handover: a branch employee of the receiving branch confirms
     * the courier handed the shipment over, using the SAME pickup code the
     * sender gave the courier. Generates the delivery_to_recipient code.
     * This confirmation is the ONLY place sender_branch_id is assigned.
     * The employee may record the ACTUAL weight here (required in
     * practice for branch dropoff, where no courier weighed it); the
     * price is calculated from it. A weight the courier already
     * recorded at pickup is kept as-is.
     *
     * @return array{shipment: Shipment, delivery_confirmation_code: string|null}
     */
    public function verifyBranchHandover(User $actor, Shipment $shipment, string $code, ?float $actualWeight = null): array
    {
        $employeeBranchId = $this->employeeBranchId($actor);

        $isDropoff = $shipment->pickup_method === PickupMethod::BranchDropoff;
        $isPendingDropoff = $shipment->isPendingBranchDropoff();

        // The receiving branch becomes the sender branch. A courier
        // brings the shipment to the branch that claimed the pickup;
        // a branch-dropoff customer may use ANY active branch in any
        // city/district while the shipment is still awaiting receipt
        // (Ahmed, 2026-12-23) — a pickup assignment never reserves a
        // dropoff. Once the sender branch is set, only its employees
        // confirm receipt.
        $expectedBranchId = $shipment->sender_branch_id
            ?? ($isPendingDropoff ? null : $shipment->pickup_assigned_branch_id);

        if ($employeeBranchId === null
            || ($expectedBranchId !== null && $employeeBranchId !== $expectedBranchId)) {
            abort(403, __('errors.unauthorized'));
        }

        if ($isPendingDropoff
            && Branch::query()->find($employeeBranchId)?->status !== BranchStatus::Active) {
            abort(403, __('errors.unauthorized'));
        }

        /** @var ShipmentVerification|null $verification */
        $verification = $shipment->verifications()
            ->where('verification_type', VerificationType::PickupFromCustomer)
            ->where('code', $code)
            // Courier path: the courier must already have collected
            // the shipment (code verified at pickup). Dropoff path:
            // the customer hands it over here, so this confirmation
            // is the first verification of the code.
            ->when(! $isDropoff, fn ($query) => $query->whereNotNull('verified_at'))
            ->first();

        if ($verification === null || $verification->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'code' => [__('errors.code_invalid_or_expired')],
            ]);
        }

        return DB::transaction(function () use ($shipment, $actor, $verification, $employeeBranchId, $actualWeight): array {
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
            // Re-check under the lock: another branch may have
            // received this dropoff first, and it is theirs now.
            if ($locked->sender_branch_id !== null && $locked->sender_branch_id !== $employeeBranchId) {
                throw ValidationException::withMessages([
                    'shipment' => [__('errors.shipment_already_handed_or_closed')],
                ]);
            }
            if ($locked->status === ShipmentStatus::AtSourceBranch || $locked->status->isTerminal()) {
                throw ValidationException::withMessages([
                    'shipment' => [__('errors.shipment_already_handed_or_closed')],
                ]);
            }

            $oldStatus = $locked->status;

            if ($verification->verified_at === null) {
                $verification->update(['verified_at' => now()]);
            }

            $locked->update([
                'status' => ShipmentStatus::AtSourceBranch,
                'sender_branch_id' => $employeeBranchId,
                ...($actualWeight !== null
                    ? $this->pricing->priceForActualWeight($locked, $actualWeight, $employeeBranchId)
                    : []),
            ]);

            $locked->trackingEvents()->create([
                'status' => ShipmentStatus::AtSourceBranch->value,
                'title' => 'تم استلام الشحنة في الفرع',
                'description' => 'تم التحقق من رمز الاستلام واستلام الشحنة في الفرع.',
                'occurred_at' => now(),
            ]);

            $this->activity->log($actor, 'shipment.status_changed', $locked, [
                'status' => $oldStatus->value,
            ], [
                'status' => ShipmentStatus::AtSourceBranch->value,
            ]);

            $deliveryCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $locked->verifications()->create([
                'verification_type' => VerificationType::DeliveryToRecipient,
                'code' => $deliveryCode,
                'recipient_phone' => $locked->recipient_phone,
                'expires_at' => now()->addDays(7),
            ]);

            if ($shipment->recipient_phone !== null && $shipment->recipient_phone !== '') {
                SmsMessage::create([
                    'recipient_phone' => $shipment->recipient_phone,
                    'body' => "رمز استلام الشحنة #{$shipment->tracking_number} في يداً بيد هو: {$deliveryCode}",
                    'purpose' => 'delivery_otp',
                    'shipment_id' => $shipment->id,
                    'status' => 'queued',
                ]);
            }

            return [
                'shipment' => $shipment->fresh(['parcels', 'schedule', 'trackingEvents']),
                'delivery_confirmation_code' => $deliveryCode,
            ];
        });
    }

    /**
     * Final delivery to the recipient, confirmed with the
     * delivery_to_recipient code by the assigned courier or an employee
     * of the destination branch.
     *
     * @return array{shipment: Shipment, delivery_confirmation_code: string|null}
     */
    public function execute(User $actor, Shipment $shipment, VerificationType $type, string $code): array
    {
        $this->authorize($actor, $shipment, $type);

        /** @var ShipmentVerification|null $verification */
        $verification = $shipment->verifications()
            ->where('verification_type', $type)
            ->where('code', $code)
            ->whereNull('verified_at')
            ->first();

        if ($verification === null || $verification->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'code' => [__('errors.code_invalid_or_expired')],
            ]);
        }

        return DB::transaction(function () use ($shipment, $verification, $type, $actor): array {
            $verification->update(['verified_at' => now()]);

            if ($type === VerificationType::DeliveryToRecipient) {
                $oldStatus = $shipment->status;

                $shipment->update(['status' => ShipmentStatus::Delivered]);

                $shipment->trackingEvents()->create([
                    'status' => ShipmentStatus::Delivered->value,
                    'title' => 'تم تسليم الشحنة للمستلم',
                    'description' => 'تم التحقق من رمز التسليم وتسليم الشحنة للمستلم بنجاح.',
                    'occurred_at' => now(),
                ]);

                $this->activity->log($actor, 'shipment.status_changed', $shipment, [
                    'status' => $oldStatus->value,
                ], [
                    'status' => ShipmentStatus::Delivered->value,
                ]);
            }

            return [
                'shipment' => $shipment->fresh(['parcels', 'schedule', 'trackingEvents']),
                'delivery_confirmation_code' => null,
            ];
        });
    }

    private function authorize(User $actor, Shipment $shipment, VerificationType $type): void
    {
        $authorized = match ($type) {
            VerificationType::DeliveryToRecipient => $this->isAssignedDeliveryCourier($actor, $shipment)
                || $this->isEmployeeOfBranch(
                    $actor,
                    $shipment->receiver_branch_id ?? $shipment->sender_branch_id,
                ),
            default => false,
        };

        if (! $authorized) {
            abort(403, __('errors.unauthorized'));
        }
    }

    /**
     * Courier authorization for final delivery. While a shipment has no
     * assigned delivery courier (the pre-Phase-5 flow) any courier may
     * confirm the delivery; once a delivery courier is assigned, only
     * that courier can.
     */
    private function isAssignedDeliveryCourier(User $actor, Shipment $shipment): bool
    {
        if ($actor->role !== UserRole::Courier) {
            return false;
        }

        return $shipment->delivery_courier_id === null
            || $shipment->delivery_courier_id === $actor->id;
    }

    private function employeeBranchId(User $actor): ?int
    {
        // The route's shipments.custody permission (with explicit
        // deny overriding everyone) decides who may receive; the
        // branch comes from the employee record, manager included.
        if (! in_array($actor->role, [UserRole::Employee, UserRole::BranchManager], true)) {
            return null;
        }

        return $this->employees->findByUserId($actor->id)?->branchId;
    }

    private function isEmployeeOfBranch(User $actor, ?int $branchId): bool
    {
        $employeeBranchId = $this->employeeBranchId($actor);

        if ($employeeBranchId === null) {
            return false;
        }

        return $branchId === null || $employeeBranchId === $branchId;
    }
}

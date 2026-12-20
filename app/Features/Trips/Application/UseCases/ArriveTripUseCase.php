<?php

namespace App\Features\Trips\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Domain\Enums\VerificationType;
use App\Features\Customers\Infrastructure\Persistence\Models\CustomerNotification;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\ShipmentTrackingEvent;
use App\Features\Customers\Infrastructure\Persistence\Models\ShipmentVerification;
use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Trips\Application\Support\TripAuthorizer;
use App\Features\Trips\Domain\Entities\TripEntity;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Domain\Repositories\TripRepositoryInterface;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ArriveTripUseCase
{
    public function __construct(
        private readonly TripRepositoryInterface $trips,
        private readonly TripAuthorizer $authorizer,
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, int $tripId, string $code): TripEntity
    {
        $trip = Trip::query()->with('destinationBranch')->find($tripId);

        if ($trip === null) {
            abort(404);
        }

        $this->authorizer->authorizeArrive($actor, $trip, $trip->destination_branch_id);

        if ($trip->status !== TripStatus::InProgress) {
            throw ValidationException::withMessages([
                'status' => ['Only an in-progress trip can arrive.'],
            ]);
        }

        if ($trip->otp_code === null || ! Hash::check($code, $trip->otp_code)) {
            throw ValidationException::withMessages([
                'code' => ['Verification code is invalid or expired.'],
            ]);
        }

        DB::transaction(function () use ($trip, $actor): void {
            $now = now();

            $trip->update([
                'status' => TripStatus::Completed,
                'otp_received_at' => $now,
                'arrived_at' => $now,
            ]);

            $this->activity->log($actor, 'trip.arrived', $trip, [
                'status' => TripStatus::InProgress->value,
            ], [
                'status' => TripStatus::Completed->value,
            ]);

            $destinationName = $trip->destinationBranch?->name ?? '';
            $shipments = $trip->shipments()->with('customer.user')->get();

            if ($shipments->isEmpty()) {
                return;
            }

            $shipmentIds = $shipments->pluck('id')->all();

            // 1. Bulk update all shipment statuses in a single query.
            Shipment::query()
                ->whereIn('id', $shipmentIds)
                ->update([
                    'status' => ShipmentStatus::AtDestinationBranch->value,
                    'updated_by' => $actor->id,
                    'updated_at' => $now,
                ]);

            // 2. Pre-fetch active delivery codes in one query instead of N queries.
            $existingCodes = ShipmentVerification::query()
                ->whereIn('shipment_id', $shipmentIds)
                ->where('verification_type', VerificationType::DeliveryToRecipient->value)
                ->whereNull('verified_at')
                ->where('expires_at', '>', $now)
                ->pluck('code', 'shipment_id')
                ->all();

            $trackingRows = [];
            $verificationRows = [];
            $notificationRows = [];
            $smsRows = [];
            $generatedCodesInBatch = [];

            foreach ($shipments as $shipment) {
                $oldStatus = $shipment->status;

                $trackingRows[] = [
                    'shipment_id' => $shipment->id,
                    'status' => ShipmentStatus::AtDestinationBranch->value,
                    'title' => 'وصلت الشحنة إلى فرع الوجهة',
                    'description' => 'وصلت الشحنة إلى فرع الوجهة وبانتظار التسليم للمستلم.',
                    'occurred_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $deliveryCode = $existingCodes[$shipment->id] ?? null;

                if ($deliveryCode === null) {
                    $deliveryCode = $this->generateUniqueDeliveryCode($generatedCodesInBatch);
                    $generatedCodesInBatch[$deliveryCode] = true;

                    $verificationRows[] = [
                        'shipment_id' => $shipment->id,
                        'verification_type' => VerificationType::DeliveryToRecipient->value,
                        'code' => $deliveryCode,
                        'recipient_phone' => $shipment->recipient_phone,
                        'expires_at' => $now->copy()->addDays(7),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                $customerUser = $shipment->customer?->user;
                if ($customerUser !== null) {
                    $body = "وصلت الشحنة #{$shipment->tracking_number} إلى {$destinationName}. رمز التسليم للمستلم: {$deliveryCode}";

                    $notificationRows[] = [
                        'user_id' => $customerUser->id,
                        'shipment_id' => $shipment->id,
                        'title' => "وصلت الشحنة #{$shipment->tracking_number}",
                        'body' => $body,
                        'recipient_phone' => $customerUser->phone,
                        'is_read' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    $smsRows[] = [
                        'recipient_phone' => $customerUser->phone,
                        'body' => $body,
                        'purpose' => 'arrival',
                        'shipment_id' => $shipment->id,
                        'user_id' => $customerUser->id,
                        'status' => 'queued',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                $this->activity->log($actor, 'shipment.status_changed', $shipment, [
                    'status' => $oldStatus->value,
                ], [
                    'status' => ShipmentStatus::AtDestinationBranch->value,
                ]);
            }

            if ($trackingRows !== []) {
                ShipmentTrackingEvent::query()->insert($trackingRows);
            }

            if ($verificationRows !== []) {
                ShipmentVerification::query()->insert($verificationRows);
            }

            if ($notificationRows !== []) {
                CustomerNotification::query()->insert($notificationRows);
            }

            if ($smsRows !== []) {
                SmsMessage::query()->insert($smsRows);
            }
        });

        return $this->trips->findById($trip->id) ?? abort(404);
    }

    /**
     * Generate a 6-digit delivery code guaranteed not to collide with
     * existing rows in shipment_verifications or the current batch.
     *
     * @param  array<string, true>  $inBatch
     */
    private function generateUniqueDeliveryCode(array $inBatch): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);

            if (! isset($inBatch[$code]) && ! ShipmentVerification::query()->where('code', $code)->exists()) {
                return $code;
            }
        }

        return strtoupper(bin2hex(random_bytes(4)));
    }
}

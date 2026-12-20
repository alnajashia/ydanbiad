<?php

namespace App\Features\Trips\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\CustomerNotification;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\ShipmentTrackingEvent;
use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Trips\Application\Support\TripAuthorizer;
use App\Features\Trips\Domain\Entities\TripEntity;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Domain\Repositories\TripRepositoryInterface;
use App\Features\Trips\Domain\ValueObjects\TripOtp;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class DepartTripUseCase
{
    public function __construct(
        private readonly TripRepositoryInterface $trips,
        private readonly TripAuthorizer $authorizer,
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, int $tripId): array
    {
        $trip = Trip::query()->find($tripId);

        if ($trip === null) {
            abort(404);
        }

        $this->authorizer->authorizeDriverOrBranchEmployee($actor, $trip, $trip->source_branch_id);

        if ($trip->status !== TripStatus::Scheduled) {
            throw ValidationException::withMessages([
                'status' => [__('errors.trip_depart_scheduled_only')],
            ]);
        }

        $otp = TripOtp::generate();
        $shipments = $trip->shipments()->get();

        DB::transaction(function () use ($trip, $otp, $shipments, $actor): void {
            $now = now();

            $trip->update([
                'status' => TripStatus::InProgress,
                // DB-004: only the hash is stored; the plain code is
                // returned/notified once and never persisted.
                'otp_code' => Hash::make($otp->value),
                'departed_at' => $now,
            ]);

            $this->activity->log($actor, 'trip.departed', $trip, [
                'status' => TripStatus::Scheduled->value,
            ], [
                'status' => TripStatus::InProgress->value,
                'otp_generated' => true,
                'shipment_count' => $shipments->count(),
            ]);

            if ($shipments->isNotEmpty()) {
                Shipment::query()
                    ->whereIn('id', $shipments->pluck('id')->all())
                    ->update([
                        'status' => ShipmentStatus::InTransit->value,
                        'updated_by' => $actor->id,
                        'updated_at' => $now,
                    ]);

                $trackingRows = [];
                foreach ($shipments as $shipment) {
                    $oldStatus = $shipment->status;

                    $trackingRows[] = [
                        'shipment_id' => $shipment->id,
                        'status' => ShipmentStatus::InTransit->value,
                        'title' => 'الشحنة في الطريق',
                        'description' => 'غادرت الشحنة الفرع وهي في الطريق إلى فرع الوجهة.',
                        'occurred_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    $this->activity->log($actor, 'shipment.status_changed', $shipment, [
                        'status' => $oldStatus->value,
                    ], [
                        'status' => ShipmentStatus::InTransit->value,
                    ]);
                }

                ShipmentTrackingEvent::query()->insert($trackingRows);
            }

            $driverPhone = User::query()->find($trip->driver_user_id)?->phone;
            $body = "رمز الرحلة: {$otp->value}. أظهر هذا الرمز عند استلام الشحنات من الفرع المصدر وعند تسليمها في فرع الوجهة.";

            CustomerNotification::create([
                'user_id' => $trip->driver_user_id,
                'shipment_id' => null,
                'title' => "بدأت الرحلة {$trip->trip_number}",
                'body' => $body,
                'recipient_phone' => $driverPhone,
            ]);

            if ($driverPhone !== null && $driverPhone !== '') {
                SmsMessage::create([
                    'recipient_phone' => $driverPhone,
                    'body' => $body,
                    'purpose' => 'trip_otp',
                    'user_id' => $trip->driver_user_id,
                    'status' => 'queued',
                ]);
            }
        });

        $entity = $this->trips->findById($trip->id) ?? abort(404);

        return ['trip' => $entity, 'otp_code' => $otp->value];
    }
}

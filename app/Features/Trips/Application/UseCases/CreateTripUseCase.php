<?php

namespace App\Features\Trips\Application\UseCases;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Infrastructure\Persistence\Models\CustomerNotification;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Trips\Application\DTOs\CreateTripDTO;
use App\Features\Trips\Application\Support\TripAssignmentValidator;
use App\Features\Trips\Domain\Entities\TripEntity;
use App\Features\Trips\Domain\Enums\TripStatus;
use App\Features\Trips\Domain\Repositories\TripRepositoryInterface;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;

class CreateTripUseCase
{
    public function __construct(
        private readonly TripRepositoryInterface $trips,
        private readonly EmployeeRepositoryInterface $employees,
        private readonly TripAssignmentValidator $assignmentValidator,
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, CreateTripDTO $dto): TripEntity
    {
        $creatorEmployeeId = $this->authorizeCreator($actor, $dto->sourceBranchId);
        $this->assignmentValidator->validateDriverAndVehicle($dto->driverUserId, $dto->vehicleId);

        $data = $dto->toPersistenceArray();
        $data['trip_number'] = $this->generateTripNumber();
        $data['status'] = TripStatus::Scheduled->value;
        $data['created_by_employee_id'] = $creatorEmployeeId;

        $trip = $this->trips->create($data);

        $tripModel = Trip::query()->find($trip->id);

        $this->activity->log($actor, 'trip.created', $tripModel, [], [
            'trip_number' => $trip->tripNumber,
            'status' => TripStatus::Scheduled->value,
            'source_branch_id' => $dto->sourceBranchId,
            'destination_branch_id' => $dto->destinationBranchId,
        ]);

        // The driver learns of the new trip from this notification (and
        // from their tasks list) — the trip OTP itself is only generated
        // later, at depart.
        $driverPhone = User::query()->find($trip->driverUserId)?->phone;
        $body = "تم إسناد الرحلة {$trip->tripNumber} إليك. راجع تفاصيل الرحلة في تطبيق السائق.";

        CustomerNotification::create([
            'user_id' => $trip->driverUserId,
            'shipment_id' => null,
            'title' => 'لديك رحلة توصيل جديدة',
            'body' => $body,
            'recipient_phone' => $driverPhone,
        ]);

        if ($driverPhone !== null && $driverPhone !== '') {
            SmsMessage::create([
                'recipient_phone' => $driverPhone,
                'body' => $body,
                'purpose' => 'trip_assigned',
                'user_id' => $trip->driverUserId,
                'status' => 'queued',
            ]);
        }

        return $trip;
    }

    /**
     * Admins create trips for any branch (no employee profile recorded);
     * employees and branch managers create trips only out of their own
     * branch, and the trip is stamped with their employee profile as
     * creator. Drivers can never create trips (403).
     */
    private function authorizeCreator(User $actor, int $sourceBranchId): ?int
    {
        if ($actor->role === UserRole::Admin) {
            return null;
        }

        $employee = in_array($actor->role, [UserRole::Employee, UserRole::BranchManager], true)
            ? $this->employees->findByUserId($actor->id)
            : null;

        if ($employee === null || $employee->branchId !== $sourceBranchId) {
            abort(403, __('errors.unauthorized'));
        }

        return $employee->id;
    }

    private function generateTripNumber(): string
    {
        do {
            $number = 'TRP-'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while ($this->trips->tripNumberExists($number));

        return $number;
    }
}

<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Customers\Domain\Enums\CourierTaskKind;
use App\Features\Customers\Domain\Enums\PickupMethod;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Assign a courier to a shipment for one leg of its journey:
 *
 *  - pickup: while the shipment is awaiting collection from the sender.
 *    Any branch in the pickup district may claim it (or any branch in
 *    the pickup city when that district has no branch); the FIRST
 *    branch to assign its courier takes it and it disappears from the
 *    other branches' pickup queue. The claiming branch is recorded in
 *    pickup_assigned_branch_id — sender_branch_id is NOT set here, it
 *    is set when a branch employee confirms physical receipt. A queued
 *    SMS to the courier is stored (no link; storage only).
 *  - delivery: once the shipment has reached the destination branch,
 *    organized by the receiver branch.
 *
 * Admins assign anywhere. The assignee must hold the courier role.
 * Reassignment is allowed for the claiming branch (and admins) while
 * the shipment is still in the eligible state.
 */
class AssignCourierUseCase
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    public function execute(User $actor, Shipment $shipment, CourierTaskKind $kind, int $courierUserId): Shipment
    {
        $actorBranchId = $this->authorize($actor, $shipment, $kind);

        $courier = User::query()->find($courierUserId);

        // The job is the source of truth: an employee whose job is
        // «موصل» is assignable even if his account role lagged behind
        // (sync heals the role so his courier app agrees too).
        if ($courier !== null && $courier->role !== UserRole::Courier) {
            JobRoleResolver::syncUserRoleFromJob($courier);
            $courier->refresh();
        }

        if ($courier === null || $courier->role !== UserRole::Courier) {
            throw ValidationException::withMessages([
                'user_id' => [__('errors.assigned_user_must_be_courier')],
            ]);
        }

        $eligibleStatuses = match ($kind) {
            CourierTaskKind::Pickup => [ShipmentStatus::AwaitingPickup],
            CourierTaskKind::Delivery => [ShipmentStatus::AtDestinationBranch],
        };

        if (! in_array($shipment->status, $eligibleStatuses, true)) {
            throw ValidationException::withMessages([
                'shipment' => [__('errors.shipment_not_awaiting_courier', ['kind' => $kind->value])],
            ]);
        }

        if ($kind === CourierTaskKind::Delivery) {
            $shipment->update([
                'delivery_courier_id' => $courier->id,
                'delivery_assigned_at' => now(),
            ]);

            return $shipment->fresh(['parcels', 'schedule', 'senderBranch', 'receiverBranch']);
        }

        if ($shipment->pickup_method === PickupMethod::BranchDropoff) {
            throw ValidationException::withMessages([
                'shipment' => [__('errors.shipment_no_pickup_courier_needed')],
            ]);
        }

        return DB::transaction(function () use ($actor, $shipment, $courier, $actorBranchId): Shipment {
            // First claim wins: lock the row and refuse if another
            // branch already claimed the pickup.
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if ($locked->pickup_courier_id !== null
                && $actor->role !== UserRole::Admin
                && $locked->pickup_assigned_branch_id !== null
                && $locked->pickup_assigned_branch_id !== $actorBranchId) {
                abort(409, __('errors.shipment_claimed_other_branch'));
            }

            $locked->update([
                'pickup_courier_id' => $courier->id,
                'pickup_assigned_at' => now(),
                'pickup_assigned_branch_id' => $actorBranchId ?? $locked->pickup_assigned_branch_id,
            ]);

            $this->storeCourierSms($locked, $courier);

            return $locked->fresh(['parcels', 'schedule', 'senderBranch', 'receiverBranch', 'pickupCity', 'pickupDistrict', 'pickupAssignedBranch']);
        });
    }

    /**
     * Whether a branch may see/claim a pickup: branches in the pickup
     * district, or — when that district has no branch — branches in
     * the pickup city. Legacy shipments without a pickup location
     * fall back to their sender/receiver branch.
     */
    public static function branchCanServePickup(Branch $branch, Shipment $shipment): bool
    {
        if ($shipment->pickup_district_id !== null
            && Branch::query()->where('district_id', $shipment->pickup_district_id)->exists()) {
            return $branch->district_id === $shipment->pickup_district_id;
        }

        if ($shipment->pickup_city_id !== null) {
            return $branch->city_id === $shipment->pickup_city_id;
        }

        $legacyBranchId = $shipment->sender_branch_id ?? $shipment->receiver_branch_id;

        return $legacyBranchId === null || $branch->id === $legacyBranchId;
    }

    private function storeCourierSms(Shipment $shipment, User $courier): void
    {
        if ($courier->phone === null || $courier->phone === '') {
            return;
        }

        $sender = $shipment->customer?->user;
        $senderName = $sender?->full_name ?? $shipment->pickup_person ?? 'المرسل';
        $senderPhone = $sender?->phone ?? '';
        $date = $shipment->schedule?->scheduled_date?->format('Y-m-d');
        $address = $shipment->pickup_address ?? $shipment->pickup_area_name ?? '';

        $body = "لديك شحنة جديدة للاستلام رقم {$shipment->tracking_number} من المرسل {$senderName} ورقم هاتفه {$senderPhone}."
            .($address !== '' ? " عنوان الاستلام: {$address}." : '')
            .($date !== null ? " تاريخ الاستلام: {$date}." : '')
            .' ستظهر لك المهمة في التطبيق.';

        SmsMessage::create([
            'recipient_phone' => $courier->phone,
            'body' => $body,
            'purpose' => 'courier_pickup_assigned',
            'shipment_id' => $shipment->id,
            'user_id' => $courier->id,
            'status' => 'queued',
        ]);
    }

    /**
     * @return ?int the actor's branch id (null for admins)
     */
    private function authorize(User $actor, Shipment $shipment, CourierTaskKind $kind): ?int
    {
        if ($actor->role === UserRole::Admin) {
            return null;
        }

        if (! in_array($actor->role, [UserRole::Employee, UserRole::BranchManager], true)) {
            abort(403, __('errors.unauthorized'));
        }

        $employee = $this->employees->findByUserId($actor->id);
        $branch = $employee !== null ? Branch::query()->find($employee->branchId) : null;

        if ($branch === null) {
            abort(403, __('errors.unauthorized'));
        }

        $allowed = match ($kind) {
            CourierTaskKind::Pickup => $shipment->pickup_assigned_branch_id === $branch->id
                || self::branchCanServePickup($branch, $shipment),
            CourierTaskKind::Delivery => $this->isEmployeeOfBranch(
                $branch->id,
                $shipment->receiver_branch_id ?? $shipment->sender_branch_id,
            ),
        };

        if (! $allowed) {
            abort(403, __('errors.unauthorized'));
        }

        return $branch->id;
    }

    private function isEmployeeOfBranch(int $actorBranchId, ?int $branchId): bool
    {
        return $branchId === null || $actorBranchId === $branchId;
    }
}

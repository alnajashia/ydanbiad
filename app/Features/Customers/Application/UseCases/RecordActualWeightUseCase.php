<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Application\Services\ShipmentPricingService;
use App\Features\Customers\Domain\Enums\PickupMethod;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A branch employee records (or corrects) the ACTUAL weight of a
 * shipment they physically hold, and the price is calculated from it.
 * This is the standalone counterpart of the actual_weight accepted at
 * courier pickup and branch handover — e.g. a dropoff weighed at the
 * counter before the receipt confirmation, or a correction while the
 * shipment is still at the source branch.
 *
 * Weighing never assigns the sender branch: sender_branch_id is set
 * only when a branch employee confirms receipt (branch handover).
 * Once the shipment leaves the source branch the weight and price are
 * locked.
 */
class RecordActualWeightUseCase
{
    /** @var list<ShipmentStatus> */
    private const WEIGHABLE_STATUSES = [
        ShipmentStatus::AwaitingPickup,
        ShipmentStatus::ToSourceBranch,
        ShipmentStatus::AtSourceBranch,
    ];

    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
        private readonly ShipmentPricingService $pricing,
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, Shipment $shipment, float $actualWeight): Shipment
    {
        $actorBranchId = $this->authorize($actor, $shipment);

        if (! in_array($shipment->status, self::WEIGHABLE_STATUSES, true)) {
            throw ValidationException::withMessages([
                'shipment' => [__('errors.shipment_weight_locked')],
            ]);
        }

        return DB::transaction(function () use ($actor, $shipment, $actualWeight, $actorBranchId): Shipment {
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if (! in_array($locked->status, self::WEIGHABLE_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'shipment' => [__('errors.shipment_weight_locked')],
                ]);
            }

            $oldWeight = $locked->total_weight;
            $oldPrice = $locked->total_price;

            $locked->update($this->pricing->priceForActualWeight(
                $locked,
                $actualWeight,
                $locked->sender_branch_id ?? $actorBranchId,
            ));

            $this->activity->log($actor, 'shipment.actual_weight_recorded', $locked, [
                'total_weight' => $oldWeight,
                'total_price' => $oldPrice,
            ], [
                'total_weight' => $locked->total_weight,
                'total_price' => $locked->total_price,
            ]);

            return $locked->fresh(['parcels', 'schedule', 'trackingEvents', 'senderBranch', 'receiverBranch']);
        });
    }

    /**
     * Admins anywhere; a branch employee / manager only for a shipment
     * their branch holds or is receiving: the sender branch once
     * received, the branch that claimed the pickup before that, or —
     * for a branch dropoff still awaiting receipt, which any branch
     * may receive — any branch.
     *
     * @return ?int the actor's branch id (null for admins)
     */
    private function authorize(User $actor, Shipment $shipment): ?int
    {
        if ($actor->role === UserRole::Admin) {
            return null;
        }

        if (! in_array($actor->role, [UserRole::Employee, UserRole::BranchManager], true)) {
            abort(403, __('errors.unauthorized'));
        }

        $employee = $this->employees->findByUserId($actor->id);
        $branchId = $employee?->branchId;

        if ($branchId === null) {
            abort(403, __('errors.unauthorized'));
        }

        $holdingBranchId = $shipment->sender_branch_id ?? $shipment->pickup_assigned_branch_id;

        $allowed = $holdingBranchId === $branchId
            || ($holdingBranchId === null
                && $shipment->pickup_method === PickupMethod::BranchDropoff
                && $shipment->status === ShipmentStatus::AwaitingPickup);

        if (! $allowed) {
            abort(403, __('errors.unauthorized'));
        }

        return $branchId;
    }
}

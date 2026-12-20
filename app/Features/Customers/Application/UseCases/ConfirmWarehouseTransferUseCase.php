<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Domain\Enums\WarehouseState;
use App\Features\Customers\Domain\Enums\WarehouseTransferStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\WarehouseTransfer;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Warehouse transfer, step 2 of 2: a warehouse keeper of the branch
 * confirms receipt of a pending transfer. The shipment's warehouse_state
 * becomes transferred and the shipment moves to in_warehouse, from
 * where it can be assigned to a trip.
 */
class ConfirmWarehouseTransferUseCase
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
        private readonly ActivityLogger $activity,
    ) {}

    public function execute(User $actor, int $transferId): WarehouseTransfer
    {
        $transfer = WarehouseTransfer::query()->find($transferId);

        if ($transfer === null) {
            abort(404);
        }

        $keeper = $actor->role === UserRole::WarehouseKeeper
            ? $this->employees->findByUserId($actor->id)
            : null;

        if ($keeper === null) {
            abort(403, __('errors.unauthorized'));
        }

        $shipment = $transfer->shipment;

        $holdingBranchId = $shipment->sender_branch_id ?? $shipment->receiver_branch_id;

        if ($holdingBranchId !== null && $keeper->branchId !== $holdingBranchId) {
            abort(403, __('errors.unauthorized'));
        }

        if ($transfer->status !== WarehouseTransferStatus::Pending) {
            throw ValidationException::withMessages([
                'transfer' => [__('errors.warehouse_transfer_already_confirmed')],
            ]);
        }

        if ($shipment->status !== ShipmentStatus::AtSourceBranch) {
            throw ValidationException::withMessages([
                'shipment' => [__('errors.warehouse_receive_branch_only')],
            ]);
        }

        DB::transaction(function () use ($transfer, $shipment, $keeper, $actor): void {
            $transfer->update([
                'status' => WarehouseTransferStatus::Confirmed,
                'confirmed_by_keeper_id' => $keeper->id,
            ]);

            $oldStatus = $shipment->status;

            $shipment->update([
                'status' => ShipmentStatus::AtSourceBranch,
                'warehouse_state' => WarehouseState::Transferred,
            ]);

            $shipment->trackingEvents()->create([
                'status' => ShipmentStatus::AtSourceBranch->value,
                'title' => 'تم تحويل الشحنة إلى المخزن',
                'description' => 'أكّد أمين المخزن استلام الشحنة وتحويلها إلى مخزن الفرع بانتظار إسنادها إلى رحلة.',
                'occurred_at' => now(),
            ]);

            $this->activity->log($actor, 'warehouse.transfer_confirmed', $transfer, [
                'status' => WarehouseTransferStatus::Pending->value,
            ], [
                'status' => WarehouseTransferStatus::Confirmed->value,
                'shipment_id' => $shipment->id,
            ]);

            $this->activity->log($actor, 'shipment.status_changed', $shipment, [
                'status' => $oldStatus->value,
            ], [
                'status' => ShipmentStatus::AtSourceBranch->value,
                'warehouse_state' => WarehouseState::Transferred->value,
            ]);
        });

        return $transfer->fresh(['shipment', 'initiatedBy.user', 'confirmedBy.user']);
    }
}

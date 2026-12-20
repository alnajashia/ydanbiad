<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Customers\Infrastructure\Persistence\Models\CustomerNotification;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\WarehouseTransfer;
use App\Features\Employees\Domain\Entities\EmployeeEntity;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bulk warehouse transfer: the employee initiates transfers for several
 * shipments at once, and the branch's warehouse keeper(s) receive ONE
 * notification for the whole batch ("استقبال N شحنات من الموظف X").
 *
 * Shipments that fail validation (wrong branch, wrong state, already
 * pending) abort the whole batch with a 422 — a batch is all-or-nothing.
 *
 * @return list<WarehouseTransfer>
 */
class BulkTransferShipmentsToWarehouseUseCase
{
    public function __construct(
        private readonly TransferShipmentToWarehouseUseCase $transfer,
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    public function execute(User $actor, array $shipmentIds): array
    {
        if ($shipmentIds === []) {
            throw ValidationException::withMessages([
                'shipment_ids' => [__('errors.at_least_one_shipment_required')],
            ]);
        }

        $transfers = DB::transaction(function () use ($actor, $shipmentIds): array {
            $created = [];

            foreach ($shipmentIds as $shipmentId) {
                $shipment = Shipment::query()->find($shipmentId);

                if ($shipment === null) {
                    abort(404);
                }

                $created[] = $this->transfer->execute($actor, $shipment);
            }

            return $created;
        });

        $employee = $this->employees->findByUserId($actor->id);

        if ($employee !== null) {
            $this->notifyKeepers($employee, count($transfers));
        }

        return $transfers;
    }

    /**
     * @param  EmployeeEntity  $employee
     */
    private function notifyKeepers($employee, int $count): void
    {
        $keeperUserIds = Employee::query()
            ->where('branch_id', $employee->branchId)
            ->whereHas('user', fn ($query) => $query->where('role', UserRole::WarehouseKeeper))
            ->pluck('user_id')
            ->all();

        $employeeName = User::query()->find($employee->userId)?->full_name ?? 'موظف الفرع';
        $keeperPhones = User::query()->whereIn('id', $keeperUserIds)->pluck('phone', 'id');

        foreach ($keeperUserIds as $keeperUserId) {
            $keeperPhone = $keeperPhones->get($keeperUserId);
            $body = "حوّل الموظف {$employeeName} {$count} شحنة إلى مخزن الفرع. بانتظار تأكيد الاستلام.";

            CustomerNotification::create([
                'user_id' => $keeperUserId,
                'shipment_id' => null,
                'title' => 'تحويل شحنات إلى المخزن',
                'body' => $body,
                'recipient_phone' => $keeperPhone,
            ]);

            if ($keeperPhone !== null && $keeperPhone !== '') {
                SmsMessage::create([
                    'recipient_phone' => $keeperPhone,
                    'body' => $body,
                    'purpose' => 'warehouse_transfer',
                    'user_id' => $keeperUserId,
                    'status' => 'queued',
                ]);
            }
        }
    }
}

<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class ListBranchPickupTrackingUseCase
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Shipment>
     */
    public function execute(User $actor, ?string $status = null, int $perPage = 50): LengthAwarePaginator
    {
        $perPage = min(max($perPage, 1), 100);

        $query = Shipment::query()
            ->with(['parcels', 'schedule', 'customer.user', 'pickupCourier', 'pickupCity', 'pickupDistrict', 'senderBranch', 'receiverBranch'])
            ->when($status !== null && $status !== '', fn (Builder $q) => $q->where('status', $status))
            ->orderByDesc('pickup_assigned_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($actor->role === UserRole::Admin) {
            return $query
                ->where(fn (Builder $q) => $q
                    ->whereNotNull('pickup_assigned_branch_id')
                    ->orWhereNotNull('sender_branch_id'))
                ->paginate($perPage);
        }

        $employee = $this->employees->findByUserId($actor->id);

        if ($employee === null) {
            abort(403, __('errors.unauthorized'));
        }

        return $query
            ->where(fn (Builder $q) => $q
                ->where('pickup_assigned_branch_id', $employee->branchId)
                ->orWhere('sender_branch_id', $employee->branchId))
            ->paginate($perPage);
    }
}

<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Customers\Domain\Enums\PickupMethod;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class ListPickupQueueUseCase
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Shipment>
     */
    public function execute(User $actor, int $perPage = 50): LengthAwarePaginator
    {
        $perPage = min(max($perPage, 1), 100);

        $query = Shipment::query()
            ->with(['parcels', 'schedule', 'customer.user', 'pickupCity', 'pickupDistrict', 'receiverBranch'])
            ->where('status', ShipmentStatus::AwaitingPickup)
            ->whereIn('pickup_method', [PickupMethod::CurrentAddress, PickupMethod::AnotherAddress])
            ->whereNull('pickup_courier_id')
            // Newest first (Ahmed, 2026-12-24): the latest added
            // shipment heads the «شحنات تحتاج توصيل» table. The id
            // tiebreak keeps the order stable across pages when two
            // shipments share a created_at second.
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($actor->role === UserRole::Admin) {
            return $query->paginate($perPage);
        }

        $employee = $this->employees->findByUserId($actor->id);
        $branch = $employee !== null ? Branch::query()->find($employee->branchId) : null;

        if ($branch === null) {
            abort(403, __('errors.unauthorized'));
        }

        return $query
            ->where(function (Builder $visible) use ($branch): void {
                $visible->where(function (Builder $district) use ($branch): void {
                    $district->whereNotNull('pickup_district_id')
                        ->where('pickup_district_id', $branch->district_id)
                        ->whereExists(fn ($sub) => $sub->selectRaw('1')
                            ->from('branches')
                            ->whereColumn('branches.district_id', 'shipments.pickup_district_id'));
                })
                    ->orWhere(function (Builder $city) use ($branch): void {
                        $city->whereNotNull('pickup_city_id')
                            ->where('pickup_city_id', $branch->city_id)
                            ->where(function (Builder $noDistrictBranch): void {
                                $noDistrictBranch->whereNull('pickup_district_id')
                                    ->orWhereNotExists(fn ($sub) => $sub->selectRaw('1')
                                        ->from('branches')
                                        ->whereColumn('branches.district_id', 'shipments.pickup_district_id'));
                            });
                    })
                    ->orWhere(function (Builder $legacy) use ($branch): void {
                        $legacy->whereNull('pickup_city_id')
                            ->whereNull('pickup_district_id')
                            ->where(fn (Builder $own) => $own
                                ->where('sender_branch_id', $branch->id)
                                ->orWhere('receiver_branch_id', $branch->id));
                    });
            })
            ->paginate($perPage);
    }
}

<?php

namespace App\Features\Trips\Application\Support;

use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;

/**
 * Role + branch authorization for trip operations, mirroring the custody
 * verification pattern: admins act anywhere, branch employees and branch
 * managers act only on trips touching their own branch, drivers act only
 * on their own trips, warehouse keepers act only on handovers at their
 * own branch.
 */
class TripAuthorizer
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    public function authorizeAdminOrBranchEmployee(User $actor, int $branchId): void
    {
        if ($actor->role === UserRole::Admin) {
            return;
        }

        if (! $this->isEmployeeOfBranch($actor, $branchId)) {
            abort(403, __('errors.unauthorized'));
        }
    }

    public function authorizeDriverOrBranchEmployee(User $actor, Trip $trip, int $branchId): void
    {
        if ($actor->role === UserRole::Driver && $trip->driver_user_id === $actor->id) {
            return;
        }

        if (! $this->isEmployeeOfBranch($actor, $branchId)) {
            abort(403, __('errors.unauthorized'));
        }
    }

    /**
     * Destination receipt: the assigned driver, an employee / branch
     * manager of the destination branch, or the warehouse keeper of the
     * destination branch completes the trip. The keeper is a receipt
     * party here (unlike depart, which the keeper must never call).
     */
    public function authorizeArrive(User $actor, Trip $trip, int $branchId): void
    {
        if ($actor->role === UserRole::Driver && $trip->driver_user_id === $actor->id) {
            return;
        }

        if ($this->isEmployeeOfBranch($actor, $branchId)) {
            return;
        }

        if ($this->isStaffOfBranch($actor, $branchId, [UserRole::WarehouseKeeper])) {
            return;
        }

        abort(403, __('errors.unauthorized'));
    }

    /**
     * Source-branch handover to the driver: a branch employee or a
     * warehouse keeper of the source branch (the branch manager is not
     * a handover party — the keeper or the receiving employee hands the
     * shipments over).
     */
    public function authorizeDriverHandover(User $actor, Trip $trip): void
    {
        if (! $this->isStaffOfBranch($actor, $trip->source_branch_id, [UserRole::Employee, UserRole::WarehouseKeeper])) {
            abort(403, __('errors.unauthorized'));
        }
    }

    /**
     * Branch staff = a user holding one of the given staff roles whose
     * employee profile belongs to the branch. Branch managers hold an
     * employee profile too, so they count wherever Employee is listed.
     */
    public function isEmployeeOfBranch(User $actor, int $branchId): bool
    {
        return $this->isStaffOfBranch($actor, $branchId, [UserRole::Employee, UserRole::BranchManager]);
    }

    /**
     * @param  list<UserRole>  $roles
     */
    public function isStaffOfBranch(User $actor, int $branchId, array $roles): bool
    {
        if (! in_array($actor->role, $roles, true)) {
            return false;
        }

        $employee = $this->employees->findByUserId($actor->id);

        return $employee !== null && $employee->branchId === $branchId;
    }
}

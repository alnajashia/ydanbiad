<?php

namespace App\Features\Employees\Application\Support;

use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;

/**
 * Branch scoping for staff management: admins act on any branch; branch
 * managers act only on their own branch (employees, couriers and trips
 * of that branch). Every other role is refused outright.
 */
class BranchEmployeeAuthorizer
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    /**
     * The branch the actor is restricted to: null for admins (no
     * restriction), the manager's own branch otherwise.
     */
    public function ownBranchId(User $actor): ?int
    {
        if ($actor->role === UserRole::Admin) {
            return null;
        }

        $employee = $actor->role === UserRole::BranchManager
            ? $this->employees->findByUserId($actor->id)
            : null;

        // A manager with no branch yet is restricted to nothing —
        // never read his null branch as the admin's unrestricted.
        if ($employee === null || $employee->branchId === null) {
            abort(403, __('errors.unauthorized'));
        }

        return $employee->branchId;
    }

    public function authorizeBranch(User $actor, ?int $branchId): void
    {
        $ownBranchId = $this->ownBranchId($actor);

        if ($ownBranchId !== null && $ownBranchId !== $branchId) {
            abort(403, __('errors.unauthorized'));
        }
    }
}

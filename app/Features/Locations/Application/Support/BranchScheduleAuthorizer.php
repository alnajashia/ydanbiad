<?php

namespace App\Features\Locations\Application\Support;

use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;

/**
 * Branch-schedule authorization (holidays + working days): admins manage
 * any branch (including global, branch-less holidays); branch managers
 * manage only their own branch. Other roles cannot manage schedules.
 */
class BranchScheduleAuthorizer
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    /**
     * Resolve the branch a schedule write applies to. A manager who omits
     * the branch gets their own branch; a manager who names another
     * branch is forbidden. Admins pass through (null = global).
     */
    public function resolveBranchId(User $actor, ?int $requestedBranchId): ?int
    {
        if ($actor->role === UserRole::Admin) {
            return $requestedBranchId;
        }

        $employee = $actor->role === UserRole::BranchManager
            ? $this->employees->findByUserId($actor->id)
            : null;

        if ($employee === null) {
            abort(403, __('errors.unauthorized'));
        }

        if ($requestedBranchId !== null && $requestedBranchId !== $employee->branchId) {
            abort(403, __('errors.unauthorized'));
        }

        return $employee->branchId;
    }

    /**
     * Read access to a branch's schedule: admins anywhere, branch
     * managers only for their own branch.
     */
    public function authorizeBranchRead(User $actor, int $branchId): void
    {
        if ($actor->role === UserRole::Admin) {
            return;
        }

        $employee = $actor->role === UserRole::BranchManager
            ? $this->employees->findByUserId($actor->id)
            : null;

        if ($employee === null || $employee->branchId !== $branchId) {
            abort(403, __('errors.unauthorized'));
        }
    }
}

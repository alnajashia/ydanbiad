<?php

namespace App\Features\Employees\Application\Support;

use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Collection;

/**
 * Assignment rosters (couriers for shipments, drivers for trips).
 *
 * A person belongs on the roster when EITHER his account role OR his
 * employee job says so — the job is the source of truth, and rows
 * created before the job→role sync existed (a «موصل» employee whose
 * account stayed plain `employee`) must still appear. Listing also
 * heals such a lagging role so assignment and the courier/driver
 * apps agree with what the manager sees.
 *
 * Scope: the actor's own branch (the console says «في فرعك»), plus
 * accounts with no employee profile/branch yet (created directly as
 * courier/driver accounts). Admins (no branch) see everyone.
 */
final class BranchRoster
{
    /** @return Collection<int, User> */
    public static function activeStaffForRole(UserRole $role, ?User $actor): Collection
    {
        $actorBranchId = $actor?->employee?->branch_id;

        $candidates = User::query()
            ->where('status', UserStatus::Active->value)
            ->where(function ($query) use ($role): void {
                $query->where('role', $role->value)
                    ->orWhereHas('employee');
            })
            ->with('employee.job:id,name')
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'phone', 'role', 'status']);

        return $candidates
            ->filter(function (User $user) use ($role, $actorBranchId): bool {
                $jobName = $user->employee?->job?->name;
                $matches = $user->role === $role
                    || ($jobName !== null && JobRoleResolver::roleForJobName($jobName) === $role);

                if (! $matches) {
                    return false;
                }

                $branchId = $user->employee?->branch_id;

                return $actorBranchId === null
                    || $branchId === null
                    || (int) $branchId === (int) $actorBranchId;
            })
            ->each(function (User $user) use ($role): void {
                if ($user->role !== $role) {
                    JobRoleResolver::syncUserRoleFromJob($user);
                }
            })
            ->values();
    }
}

<?php

namespace App\Features\Employees\Application\Support;

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;

/**
 * One source of truth for staff kind: the employee's JOB decides the
 * account role, so every surface (assignment rosters, courier/driver
 * apps, permissions) agrees with the employees list.
 *
 * Before this existed, only «مدير فرع» and «أمين مخزن» were mapped and
 * a «موصل»/«سائق» employee silently got the plain employee role — he
 * showed in the employees list yet never appeared in the courier
 * assignment roster (which filters by role). Every creation/update
 * path and the rosters now go through this resolver.
 */
final class JobRoleResolver
{
    /**
     * Normalized job name => account role. Any other job (reception,
     * custom titles…) is plain branch staff.
     *
     * @var array<string, UserRole>
     */
    private const ROLE_BY_JOB = [
        'مدير فرع' => UserRole::BranchManager,
        'امين مخزن' => UserRole::WarehouseKeeper,
        'موصل' => UserRole::Courier,
        'مندوب توصيل' => UserRole::Courier,
        'مندوب' => UserRole::Courier,
        'سائق' => UserRole::Driver,
    ];

    /** Roles whose kind is decided by the employee job. */
    public const STAFF_ROLES = [
        UserRole::Employee,
        UserRole::BranchManager,
        UserRole::WarehouseKeeper,
        UserRole::Courier,
        UserRole::Driver,
    ];

    /**
     * Every system employee except the admin must belong to a branch
     * to log in / use the API (Ahmed's rule: جميع موظفي النظام عدا
     * المدير لا يسجلون الدخول إلا إذا كانوا مرتبطين بفرع). Staff
     * roles are exactly STAFF_ROLES (employee, branch manager,
     * warehouse keeper, courier, driver — kind decided by job);
     * admin is exempt and customers are not employees. A staff
     * account with no employee profile, or a profile whose branch
     * was cleared, counts as not assigned.
     */
    public static function staffWithoutBranch(User $user): bool
    {
        if (! in_array($user->role, self::STAFF_ROLES, true)) {
            return false;
        }

        $branchId = $user->relationLoaded('employee')
            ? $user->employee?->branch_id
            : Employee::query()->where('user_id', $user->id)->value('branch_id');

        return $branchId === null;
    }

    public static function roleForJobName(?string $jobName): UserRole
    {
        return self::ROLE_BY_JOB[self::normalize($jobName)] ?? UserRole::Employee;
    }

    /** @return list<string> normalized job names that mean this role */
    public static function jobNamesForRole(UserRole $role): array
    {
        return array_keys(array_filter(
            self::ROLE_BY_JOB,
            static fn (UserRole $mapped): bool => $mapped === $role,
        ));
    }

    /**
     * Make the account role follow the employee's current job.
     * Admins and customers are never touched. Returns the role the
     * account holds afterwards.
     */
    public static function syncUserRoleFromJob(User $user): UserRole
    {
        if (! in_array($user->role, self::STAFF_ROLES, true)) {
            return $user->role;
        }

        $jobName = Employee::query()
            ->where('user_id', $user->id)
            ->with('job:id,name')
            ->first()?->job?->name;

        if ($jobName === null) {
            return $user->role;
        }

        $role = self::roleForJobName($jobName);

        if ($user->role !== $role) {
            $user->update(['role' => $role]);
        }

        return $role;
    }

    /**
     * Compare job names the way a person reads them: «موصّل» = «موصل»,
     * «أمين مخزن» = «امين مخزن», extra spaces/tatweel ignored.
     */
    public static function normalize(?string $name): string
    {
        $name = trim((string) $name);
        // Strip Arabic diacritics (shadda, harakat) and tatweel.
        $name = (string) preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', $name);
        $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']);

        return (string) preg_replace('/\s+/u', ' ', $name);
    }
}

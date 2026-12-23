<?php

namespace App\Features\Employees\Application\Support;

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Locations\Infrastructure\Persistence\Support\BranchManagerSynchronizer;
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
    /** The system admin's own job (Ahmed, 2026-12-23: «مدير النظام يعتبر احد الموظفين»). */
    public const ADMIN_JOB_NAME = 'مدير نظام';

    private const ROLE_BY_JOB = [
        'مدير نظام' => UserRole::Admin,
        'مدير فرع' => UserRole::BranchManager,
        'امين مخزن' => UserRole::WarehouseKeeper,
        'موصل' => UserRole::Courier,
        'مندوب توصيل' => UserRole::Courier,
        'مندوب' => UserRole::Courier,
        'سائق' => UserRole::Driver,
    ];

    /**
     * Roles whose kind is decided by the employee job AND who must
     * belong to a branch to log in. Admin is deliberately NOT here
     * (Ahmed, 2026-12-23): he is an employee with a «مدير نظام»
     * record and branch_id = null, and adding him would break both
     * branchless login (staffWithoutBranch) and job→role sync
     * (syncUserRoleFromJob could demote him). His profile is covered
     * by PROFILE_ROLES below instead.
     */
    public const STAFF_ROLES = [
        UserRole::Employee,
        UserRole::BranchManager,
        UserRole::WarehouseKeeper,
        UserRole::Courier,
        UserRole::Driver,
    ];

    /** Roles that own an employee record: staff plus the system admin. */
    public const PROFILE_ROLES = [
        UserRole::Admin,
        UserRole::Employee,
        UserRole::BranchManager,
        UserRole::WarehouseKeeper,
        UserRole::Courier,
        UserRole::Driver,
    ];

    public static function isAdminJobName(?string $jobName): bool
    {
        return self::normalize($jobName) === self::normalize(self::ADMIN_JOB_NAME);
    }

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
     * The job a staff account created by ROLE (users page) is born
     * with, so he exists in the employees list from the first moment
     * (Ahmed, 2026-12-22: a branch manager created as a user never
     * appeared among the employees nor in the branch-manager picker,
     * because only an employee record puts a person there).
     */
    public static function canonicalJobNameForRole(UserRole $role): ?string
    {
        return match ($role) {
            UserRole::Admin => self::ADMIN_JOB_NAME,
            UserRole::BranchManager => 'مدير فرع',
            UserRole::WarehouseKeeper => 'أمين مخزن',
            UserRole::Courier => 'موصل',
            UserRole::Driver => 'سائق',
            UserRole::Employee => 'موظف',
            default => null,
        };
    }

    /**
     * Every staff account owns an employee record — the employees
     * list and every assignment picker read records, not accounts.
     * Creates the missing record (job from the role, no branch yet:
     * staff without a branch still cannot log in until assigned;
     * the admin needs no branch). Customers never get one.
     * Idempotent.
     */
    public static function ensureEmployeeProfile(User $user): ?Employee
    {
        if (! in_array($user->role, self::PROFILE_ROLES, true)) {
            return null;
        }

        $existing = Employee::query()->where('user_id', $user->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        return Employee::query()->create([
            'user_id' => $user->id,
            'branch_id' => null,
            'job_id' => self::jobForRole($user->role)->id,
        ]);
    }

    /**
     * An explicit role change (users page, إدارة الصلاحيات holder)
     * is an explicit kind change: the employee record follows, so
     * a person promoted to branch_manager holds the «مدير فرع» job
     * and appears in the branch-manager picker, and a demoted one
     * leaves it. Creates the record first when missing.
     */
    public static function syncEmployeeJobToRole(User $user): ?Employee
    {
        // Changed to a customer: he leaves the employees list — the
        // record is deleted (a branch he managed promotes a
        // successor), never left behind for a customer account.
        if ($user->role === UserRole::Customer) {
            $existing = Employee::query()->where('user_id', $user->id)->first();
            if ($existing !== null) {
                $employeeId = (int) $existing->id;
                $existing->delete();
                BranchManagerSynchronizer::syncFromEmployeeDeleted($employeeId);
            }

            return null;
        }

        $employee = self::ensureEmployeeProfile($user);
        if ($employee === null) {
            return null;
        }

        $job = self::jobForRole($user->role);
        if ((int) $employee->job_id !== (int) $job->id) {
            $employee->forceFill(['job_id' => $job->id])->save();
        }

        return $employee;
    }

    /**
     * The existing job that means this role (spelling variants
     * included — «موصّل» is «موصل»), or the canonical job created
     * on first need. The plain employee role matches only the
     * generic «موظف» job, never a specific title like reception.
     */
    public static function jobForRole(UserRole $role): Job
    {
        $canonical = self::canonicalJobNameForRole($role);
        $accepted = $role === UserRole::Employee
            ? [self::normalize($canonical)]
            : self::jobNamesForRole($role);

        $job = Job::query()->get()->first(
            fn (Job $candidate): bool => in_array(self::normalize($candidate->name), $accepted, true),
        );

        return $job ?? Job::query()->create(['name' => $canonical]);
    }

    /**
     * Make the account role follow the employee's current job.
     * Admins and customers are never touched (admin not in STAFF_ROLES). Returns the role the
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

        // The «مدير نظام» job never promotes by itself: becoming a
        // system admin stays reserved to the full-admin-guarded
        // paths, which set the role explicitly. (Admins themselves
        // returned above — a job edit cannot demote them either;
        // demotion goes through the guarded role-change paths.)
        if ($role === UserRole::Admin) {
            return $user->role;
        }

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

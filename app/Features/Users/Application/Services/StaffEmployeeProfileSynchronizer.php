<?php

namespace App\Features\Users\Application\Services;

use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Enums\UserRole;

/**
 * Ensures any user created or updated with a staff role (branch_manager,
 * warehouse_keeper, courier, driver, employee) automatically has a matching
 * record in the `employees` table so they immediately appear on the Employees
 * page and in branch-manager selection lists.
 */
final class StaffEmployeeProfileSynchronizer
{
    /** @var array<string, string> */
    public const ROLE_TO_JOB_NAME = [
        UserRole::BranchManager->value => 'مدير فرع',
        UserRole::WarehouseKeeper->value => 'أمين مخزن',
        UserRole::Courier->value => 'موصل',
        UserRole::Driver->value => 'سائق',
        UserRole::Employee->value => 'موظف',
    ];

    public static function sync(UserEntity $user): void
    {
        $jobName = self::ROLE_TO_JOB_NAME[$user->role->value] ?? null;
        if ($jobName === null) {
            return;
        }

        // Reuse the existing job that means this role («موصّل» is «موصل»)
        // instead of creating a spelling-variant duplicate.
        $job = JobRoleResolver::jobForRole($user->role);
        $existing = Employee::query()->where('user_id', $user->id)->first();

        if ($existing === null) {
            Employee::query()->create([
                'user_id' => $user->id,
                'job_id' => $job->id,
                'branch_id' => null,
            ]);

            return;
        }

        if ($existing->job_id !== $job->id && $user->role === UserRole::BranchManager) {
            $existing->update(['job_id' => $job->id]);
        }
    }
}

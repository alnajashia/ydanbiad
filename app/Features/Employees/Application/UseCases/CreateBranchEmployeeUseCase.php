<?php

namespace App\Features\Employees\Application\UseCases;

use App\Features\Employees\Application\DTOs\CreateEmployeeDTO;
use App\Features\Employees\Application\Support\BranchEmployeeAuthorizer;
use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Employees\Domain\Entities\EmployeeEntity;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Locations\Infrastructure\Persistence\Support\BranchManagerSynchronizer;
use App\Features\Users\Application\DTOs\CreateUserDTO;
use App\Features\Users\Application\UseCases\CreateUserUseCase;
use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One-step employee creation for a branch manager (Ahmed, 2026-12-17):
 * user account + employee profile in a single transaction, always in
 * the manager's own branch. The account role is derived from the job
 * by JobRoleResolver («موصل» → courier, «سائق» → driver,
 * «أمين مخزن» → warehouse_keeper, «مدير فرع» → branch_manager,
 * anything else → employee) so the assignment rosters, which filter
 * by role, always agree with the employees list; the
 * «مدير فرع» job is refused — only the system admin appoints branch
 * managers, and customers are never created from the branch console.
 */
class CreateBranchEmployeeUseCase
{
    public const WAREHOUSE_KEEPER_JOB_NAME = 'أمين مخزن';

    public function __construct(
        private readonly BranchEmployeeAuthorizer $authorizer,
        private readonly CreateUserUseCase $createUser,
        private readonly CreateEmployeeUseCase $createEmployee,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated StoreBranchEmployeeRequest data
     * @return array{employee: EmployeeEntity, user: UserEntity}
     */
    public function execute(User $actor, array $data, bool $allowManagerJob = false): array
    {
        $ownBranchId = $this->authorizer->ownBranchId($actor);

        $requestedBranchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;

        if ($ownBranchId !== null && $requestedBranchId !== null && $requestedBranchId !== $ownBranchId) {
            abort(403, 'لا يمكنك إنشاء موظف في فرع آخر غير فرعك.');
        }

        $branchId = $ownBranchId ?? $requestedBranchId;

        if ($branchId === null) {
            throw ValidationException::withMessages([
                'branch_id' => 'حدد الفرع الذي سيعمل فيه الموظف.',
            ]);
        }

        $job = isset($data['job_id'])
            ? Job::query()->findOrFail((int) $data['job_id'])
            : Job::query()->where('name', $data['job_name'])->firstOrFail();

        if (! $allowManagerJob && $job->name === BranchManagerSynchronizer::MANAGER_JOB_NAME) {
            throw ValidationException::withMessages([
                'job_id' => 'لا يمكن لمدير الفرع إنشاء مدير فرع آخر؛ تعيين مديري الفروع من صلاحيات مدير النظام.',
            ]);
        }

        $role = JobRoleResolver::roleForJobName($job->name);

        return DB::transaction(function () use ($data, $branchId, $job, $role): array {
            // An employee account is never born protected through
            // this path; the admin protects it afterwards if needed.
            unset($data['is_protected']);

            $user = $this->createUser->execute(CreateUserDTO::toDto([
                ...$data,
                'status' => UserStatus::Active->value,
                'account_verified_at' => (new DateTimeImmutable)->format('Y-m-d H:i:s'),
                'role' => $role->value,
            ]));

            $employee = $this->createEmployee->execute(new CreateEmployeeDTO(
                userId: (int) $user->id,
                branchId: $branchId,
                jobId: (int) $job->id,
                employeeNumber: $data['employee_number'] ?? null,
            ));

            return ['employee' => $employee, 'user' => $user];
        });
    }
}

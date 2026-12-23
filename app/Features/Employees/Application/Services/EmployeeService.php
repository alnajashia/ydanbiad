<?php

namespace App\Features\Employees\Application\Services;

use App\Features\Employees\Application\DTOs\CreateEmployeeDTO;
use App\Features\Employees\Application\DTOs\UpdateEmployeeDTO;
use App\Features\Employees\Application\Support\BranchEmployeeAuthorizer;
use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Employees\Application\UseCases\CreateEmployeeUseCase;
use App\Features\Employees\Application\UseCases\DeleteEmployeeUseCase;
use App\Features\Employees\Application\UseCases\GetEmployeeUseCase;
use App\Features\Employees\Application\UseCases\ListEmployeesUseCase;
use App\Features\Employees\Application\UseCases\UpdateEmployeeUseCase;
use App\Features\Employees\Domain\Entities\EmployeeEntity;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Shared\Domain\Pagination\PaginatedResult;

/**
 * Staff management, branch-scoped: admins act on any branch, branch
 * managers only on their own branch (a manager's branch filter is
 * forced, and a manager can neither see nor move an employee of
 * another branch). Deletion stays admin-only at the route level.
 */
class EmployeeService
{
    public function __construct(
        private readonly ListEmployeesUseCase $listEmployees,
        private readonly GetEmployeeUseCase $getEmployee,
        private readonly CreateEmployeeUseCase $createEmployee,
        private readonly UpdateEmployeeUseCase $updateEmployee,
        private readonly DeleteEmployeeUseCase $deleteEmployee,
        private readonly BranchEmployeeAuthorizer $authorizer,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @return PaginatedResult<int, EmployeeEntity>
     */
    public function paginate(User $actor, int $perPage = 15, ?int $branchId = null, ?string $search = null, ?int $jobId = null): PaginatedResult
    {
        $ownBranchId = $this->authorizer->ownBranchId($actor);

        return $this->listEmployees->execute($perPage, $ownBranchId ?? $branchId, $search, $jobId);
    }

    /**
     * @return list<EmployeeEntity>
     */
    public function listByBranch(int $branchId): array
    {
        return $this->listEmployees->byBranch($branchId);
    }

    public function find(User $actor, int $id): ?EmployeeEntity
    {
        $entity = $this->getEmployee->execute($id);

        if ($entity !== null) {
            $this->authorizer->authorizeBranch($actor, $entity->branchId);
        }

        return $entity;
    }

    public function findByUserId(int $userId): ?EmployeeEntity
    {
        return $this->getEmployee->byUserId($userId);
    }

    public function create(User $actor, CreateEmployeeDTO $dto): EmployeeEntity
    {
        $target = User::query()->find($dto->userId);
        $jobName = Job::query()->whereKey($dto->jobId)->value('name');

        // A customer account is never turned into an employee here:
        // converting him is a role change (permissions.manage, users
        // page), not an employee-profile attach.
        abort_if($target?->role === UserRole::Customer, 403, __('errors.unauthorized'));

        // Attaching the «مدير نظام» job makes the account a system
        // admin — full admin only, like every admin-creation path.
        if (JobRoleResolver::isAdminJobName(is_string($jobName) ? $jobName : null)
            && ! $this->permissions->isFullAdmin($actor)) {
            abort(403, __('errors.admin_account_manage_only'));
        }

        $ownBranchId = $this->authorizer->ownBranchId($actor);

        if ($ownBranchId !== null) {
            $dto = new CreateEmployeeDTO(
                userId: $dto->userId,
                branchId: $ownBranchId,
                jobId: $dto->jobId,
                employeeNumber: $dto->employeeNumber,
            );
        }

        $employee = $this->createEmployee->execute($dto);

        if (JobRoleResolver::isAdminJobName(is_string($jobName) ? $jobName : null)
            && $target !== null && $target->role !== UserRole::Admin) {
            $target->forceFill(['role' => UserRole::Admin])->save();
        }

        return $employee;
    }

    public function update(User $actor, int $employeeId, UpdateEmployeeDTO $dto): EmployeeEntity
    {
        $existing = $this->getEmployee->execute($employeeId);

        if ($existing !== null) {
            $this->authorizer->authorizeBranch($actor, $existing->branchId);
        }

        $ownBranchId = $this->authorizer->ownBranchId($actor);

        if ($ownBranchId !== null && $dto->branchId !== null && $dto->branchId !== $ownBranchId) {
            abort(403, __('errors.unauthorized'));
        }

        // A job change into/out of «مدير نظام» is a role change
        // into/out of system admin and obeys the same guards as the
        // users page: into admin = full admin only; out of admin =
        // إدارة الصلاحيات holder, never on oneself.
        $target = $existing !== null ? User::query()->find($existing->userId) : null;
        $newJobName = $dto->jobId !== null ? Job::query()->whereKey($dto->jobId)->value('name') : null;
        $jobChanged = $dto->jobId !== null && $existing !== null
            && (int) $dto->jobId !== (int) $existing->jobId;
        $toAdminJob = $jobChanged
            && JobRoleResolver::isAdminJobName(is_string($newJobName) ? $newJobName : null);
        $fromAdmin = $jobChanged && $target?->role === UserRole::Admin && ! $toAdminJob;

        if ($toAdminJob && $target?->role !== UserRole::Admin
            && ! $this->permissions->isFullAdmin($actor)) {
            abort(403, __('errors.admin_account_manage_only'));
        }

        if ($fromAdmin
            && ((int) $actor->id === (int) $target->id
                || ! $this->permissions->has($actor, 'permissions.manage'))) {
            abort(403, __('errors.admin_account_manage_only'));
        }

        $updated = $this->updateEmployee->execute($employeeId, $dto);

        if ($target !== null && $toAdminJob && $target->role !== UserRole::Admin) {
            $target->forceFill(['role' => UserRole::Admin])->save();
        } elseif ($target !== null && $fromAdmin) {
            // UpdateEmployeeUseCase could not demote an admin (job
            // sync never touches admins); the guarded demotion here
            // moves the role to the new job's role.
            $target->forceFill(['role' => JobRoleResolver::roleForJobName(is_string($newJobName) ? $newJobName : null)])->save();
        }

        return $updated;
    }

    public function delete(int $employeeId): bool
    {
        return $this->deleteEmployee->execute($employeeId);
    }
}

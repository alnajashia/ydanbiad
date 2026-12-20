<?php

namespace App\Features\Employees\Application\Services;

use App\Features\Employees\Application\DTOs\CreateEmployeeDTO;
use App\Features\Employees\Application\DTOs\UpdateEmployeeDTO;
use App\Features\Employees\Application\Support\BranchEmployeeAuthorizer;
use App\Features\Employees\Application\UseCases\CreateEmployeeUseCase;
use App\Features\Employees\Application\UseCases\DeleteEmployeeUseCase;
use App\Features\Employees\Application\UseCases\GetEmployeeUseCase;
use App\Features\Employees\Application\UseCases\ListEmployeesUseCase;
use App\Features\Employees\Application\UseCases\UpdateEmployeeUseCase;
use App\Features\Employees\Domain\Entities\EmployeeEntity;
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
    ) {}

    /**
     * @return PaginatedResult<int, EmployeeEntity>
     */
    public function paginate(User $actor, int $perPage = 15, ?int $branchId = null): PaginatedResult
    {
        $ownBranchId = $this->authorizer->ownBranchId($actor);

        return $this->listEmployees->execute($perPage, $ownBranchId ?? $branchId);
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
        $ownBranchId = $this->authorizer->ownBranchId($actor);

        if ($ownBranchId !== null) {
            $dto = new CreateEmployeeDTO(
                userId: $dto->userId,
                branchId: $ownBranchId,
                jobId: $dto->jobId,
                employeeNumber: $dto->employeeNumber,
            );
        }

        return $this->createEmployee->execute($dto);
    }

    public function update(User $actor, int $employeeId, UpdateEmployeeDTO $dto): EmployeeEntity
    {
        $existing = $this->getEmployee->execute($employeeId);

        if ($existing !== null) {
            $this->authorizer->authorizeBranch($actor, $existing->branchId);
        }

        $ownBranchId = $this->authorizer->ownBranchId($actor);

        if ($ownBranchId !== null && $dto->branchId !== null && $dto->branchId !== $ownBranchId) {
            abort(403, 'This action is unauthorized.');
        }

        return $this->updateEmployee->execute($employeeId, $dto);
    }

    public function delete(int $employeeId): bool
    {
        return $this->deleteEmployee->execute($employeeId);
    }
}

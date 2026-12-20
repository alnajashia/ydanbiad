<?php

namespace App\Features\Employees\Application\UseCases;

use App\Features\Employees\Application\DTOs\UpdateEmployeeDTO;
use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Employees\Domain\Entities\EmployeeEntity;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Infrastructure\Persistence\Models\User;

class UpdateEmployeeUseCase
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    public function execute(int $employeeId, UpdateEmployeeDTO $dto): EmployeeEntity
    {
        $employee = $this->employees->update($employeeId, $dto->toPersistenceArray());

        // Changing the job changes the account role with it (one
        // source of truth), so rosters/apps follow the employees list.
        if ($dto->jobId !== null) {
            $user = User::query()->find($employee->userId);
            if ($user !== null) {
                JobRoleResolver::syncUserRoleFromJob($user);
            }
        }

        return $employee;
    }
}

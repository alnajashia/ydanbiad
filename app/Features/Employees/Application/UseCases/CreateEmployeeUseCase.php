<?php

namespace App\Features\Employees\Application\UseCases;

use App\Features\Employees\Application\DTOs\CreateEmployeeDTO;
use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Employees\Domain\Entities\EmployeeEntity;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Infrastructure\Persistence\Models\User;

class CreateEmployeeUseCase
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    public function execute(CreateEmployeeDTO $dto): EmployeeEntity
    {
        $employee = $this->employees->create($dto->toPersistenceArray());

        // The job decides the account role (one source of truth):
        // assigning an existing account the «موصل» job makes it a
        // courier account, «سائق» a driver, and so on — otherwise the
        // person shows in the employees list but never in the
        // assignment rosters.
        $user = User::query()->find($dto->userId);
        if ($user !== null) {
            JobRoleResolver::syncUserRoleFromJob($user);
        }

        return $employee;
    }
}

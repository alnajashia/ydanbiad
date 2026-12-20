<?php

namespace App\Features\Employees\Application\UseCases;

use App\Features\Employees\Domain\Entities\EmployeeEntity;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class ListEmployeesUseCase
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    /**
     * @return PaginatedResult<int, EmployeeEntity>
     */
    public function execute(int $perPage = 15, ?int $branchId = null): PaginatedResult
    {
        return $this->employees->paginate($perPage, $branchId);
    }

    /**
     * @return list<EmployeeEntity>
     */
    public function byBranch(int $branchId): array
    {
        return $this->employees->listByBranch($branchId);
    }
}

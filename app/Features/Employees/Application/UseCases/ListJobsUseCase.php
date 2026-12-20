<?php

namespace App\Features\Employees\Application\UseCases;

use App\Features\Employees\Domain\Entities\JobEntity;
use App\Features\Employees\Domain\Repositories\JobRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class ListJobsUseCase
{
    public function __construct(
        private readonly JobRepositoryInterface $jobs,
    ) {}

    /**
     * @return PaginatedResult<int, JobEntity>
     */
    public function execute(int $perPage = 15): PaginatedResult
    {
        return $this->jobs->paginate($perPage);
    }
}

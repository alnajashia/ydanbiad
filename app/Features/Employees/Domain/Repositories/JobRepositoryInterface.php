<?php

namespace App\Features\Employees\Domain\Repositories;

use App\Features\Employees\Domain\Entities\JobEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

interface JobRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): JobEntity;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $jobId, array $data): JobEntity;

    public function delete(int $jobId): bool;

    public function findById(int $id): ?JobEntity;

    /**
     * @return PaginatedResult<int, JobEntity>
     */
    public function paginate(int $perPage = 15): PaginatedResult;

    public function countEmployees(int $jobId): int;
}

<?php

namespace App\Features\Employees\Application\Services;

use App\Features\Employees\Application\DTOs\CreateJobDTO;
use App\Features\Employees\Application\DTOs\UpdateJobDTO;
use App\Features\Employees\Application\UseCases\CreateJobUseCase;
use App\Features\Employees\Application\UseCases\DeleteJobUseCase;
use App\Features\Employees\Application\UseCases\GetJobUseCase;
use App\Features\Employees\Application\UseCases\ListJobsUseCase;
use App\Features\Employees\Application\UseCases\UpdateJobUseCase;
use App\Features\Employees\Domain\Entities\JobEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

class JobService
{
    public function __construct(
        private readonly ListJobsUseCase $listJobs,
        private readonly GetJobUseCase $getJob,
        private readonly CreateJobUseCase $createJob,
        private readonly UpdateJobUseCase $updateJob,
        private readonly DeleteJobUseCase $deleteJob,
    ) {}

    /**
     * @return PaginatedResult<int, JobEntity>
     */
    public function paginate(int $perPage = 15): PaginatedResult
    {
        return $this->listJobs->execute($perPage);
    }

    public function find(int $id): ?JobEntity
    {
        return $this->getJob->execute($id);
    }

    public function create(CreateJobDTO $dto): JobEntity
    {
        return $this->createJob->execute($dto);
    }

    public function update(int $jobId, UpdateJobDTO $dto): JobEntity
    {
        return $this->updateJob->execute($jobId, $dto);
    }

    public function delete(int $jobId): bool
    {
        return $this->deleteJob->execute($jobId);
    }
}

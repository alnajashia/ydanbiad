<?php

namespace App\Features\Locations\Application\UseCases;

use App\Features\Customers\Domain\Enums\BranchStatus;
use App\Features\Locations\Domain\Entities\BranchEntity;
use App\Features\Locations\Domain\Repositories\BranchRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class ListBranchesUseCase
{
    public function __construct(
        private readonly BranchRepositoryInterface $branches,
    ) {}

    /**
     * @return PaginatedResult<int, BranchEntity>
     */
    public function execute(int $perPage = 15, ?int $cityId = null, ?BranchStatus $status = null): PaginatedResult
    {
        return $this->branches->paginate($perPage, $cityId, $status);
    }
}

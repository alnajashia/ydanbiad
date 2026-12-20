<?php

namespace App\Features\Locations\Application\Services;

use App\Features\Customers\Domain\Enums\BranchStatus;
use App\Features\Locations\Application\DTOs\CreateBranchDTO;
use App\Features\Locations\Application\DTOs\UpdateBranchDTO;
use App\Features\Locations\Application\UseCases\CreateBranchUseCase;
use App\Features\Locations\Application\UseCases\DeleteBranchUseCase;
use App\Features\Locations\Application\UseCases\GetBranchUseCase;
use App\Features\Locations\Application\UseCases\ListBranchesUseCase;
use App\Features\Locations\Application\UseCases\UpdateBranchUseCase;
use App\Features\Locations\Domain\Entities\BranchEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

class BranchService
{
    public function __construct(
        private readonly ListBranchesUseCase $listBranches,
        private readonly GetBranchUseCase $getBranch,
        private readonly CreateBranchUseCase $createBranch,
        private readonly UpdateBranchUseCase $updateBranch,
        private readonly DeleteBranchUseCase $deleteBranch,
    ) {}

    /**
     * @return PaginatedResult<int, BranchEntity>
     */
    public function paginate(int $perPage = 15, ?int $cityId = null, ?BranchStatus $status = null): PaginatedResult
    {
        return $this->listBranches->execute($perPage, $cityId, $status);
    }

    public function find(int $id): ?BranchEntity
    {
        return $this->getBranch->execute($id);
    }

    public function create(CreateBranchDTO $dto): BranchEntity
    {
        return $this->createBranch->execute($dto);
    }

    public function update(int $branchId, UpdateBranchDTO $dto): BranchEntity
    {
        return $this->updateBranch->execute($branchId, $dto);
    }

    public function delete(int $branchId): bool
    {
        return $this->deleteBranch->execute($branchId);
    }
}

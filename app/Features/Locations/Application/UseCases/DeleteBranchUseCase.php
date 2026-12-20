<?php

namespace App\Features\Locations\Application\UseCases;

use App\Features\Locations\Domain\Repositories\BranchRepositoryInterface;
use Illuminate\Validation\ValidationException;

class DeleteBranchUseCase
{
    public function __construct(
        private readonly BranchRepositoryInterface $branches,
    ) {}

    public function execute(int $branchId): bool
    {
        if ($this->branches->countEmployees($branchId) > 0 || $this->branches->countShipments($branchId) > 0) {
            throw ValidationException::withMessages([
                'branch' => [__('errors.branch_has_employees_or_shipments')],
            ]);
        }

        return $this->branches->delete($branchId);
    }
}

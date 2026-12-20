<?php

namespace App\Features\Users\Application\UseCases;

use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Repositories\UserRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class ListUsersUseCase
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
    ) {}

    /**
     * @return PaginatedResult<int, UserEntity>
     */
    public function execute(int $perPage = 15): PaginatedResult
    {
        return $this->users->paginate($perPage);
    }
}

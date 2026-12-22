<?php

namespace App\Features\Users\Application\UseCases;

use App\Features\Users\Application\DTOs\CreateUserDTO;
use App\Features\Users\Application\Services\IdentityImageStorage;
use App\Features\Users\Application\Services\StaffEmployeeProfileSynchronizer;
use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Repositories\UserRepositoryInterface;
use Illuminate\Http\UploadedFile;

class CreateUserUseCase
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly IdentityImageStorage $identityImages = new IdentityImageStorage,
    ) {}

    public function execute(CreateUserDTO $dto): UserEntity
    {
        $dto = $dto->withStoredImages(
            $this->storeImage($dto->identityFrontImage),
            $this->storeImage($dto->identityBackImage),
        );

        $created = $this->users->create($dto->toPersistenceArray());
        StaffEmployeeProfileSynchronizer::sync($created);

        return $created;
    }

    private function storeImage(UploadedFile|string $image): string
    {
        if ($image instanceof UploadedFile) {
            return $this->identityImages->store($image);
        }

        return $image;
    }
}

<?php

namespace App\Features\Users\Application\UseCases;

use App\Features\Users\Application\DTOs\UpdateUserDTO;
use App\Features\Users\Application\Services\IdentityImageStorage;
use App\Features\Users\Application\Services\StaffEmployeeProfileSynchronizer;
use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Repositories\UserRepositoryInterface;
use Illuminate\Http\UploadedFile;

class UpdateUserUseCase
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly IdentityImageStorage $identityImages = new IdentityImageStorage,
    ) {}

    public function execute(int $userId, UpdateUserDTO $dto): UserEntity
    {
        $frontImage = $this->resolveImage($dto->identityFrontImage);
        $backImage = $this->resolveImage($dto->identityBackImage);

        $dto = $dto->withStoredImages($frontImage, $backImage);

        $updated = $this->users->update($userId, $dto->toPersistenceArray());
        StaffEmployeeProfileSynchronizer::sync($updated);

        return $updated;
    }

    private function resolveImage(UploadedFile|string|null $image): ?string
    {
        if ($image instanceof UploadedFile) {
            return $this->identityImages->store($image);
        }

        return is_string($image) && $image !== '' ? $image : null;
    }
}

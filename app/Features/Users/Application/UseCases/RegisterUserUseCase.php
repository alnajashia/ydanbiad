<?php

namespace App\Features\Users\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Repositories\CustomerRepositoryInterface;
use App\Features\Users\Application\DTOs\RegisterUserDTO;
use App\Features\Users\Application\Services\IdentityImageStorage;
use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Repositories\UserRepositoryInterface;
use App\Features\Users\Infrastructure\Persistence\Models\PhoneVerification;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class RegisterUserUseCase
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly CustomerRepositoryInterface $customers,
        private readonly ActivityLogger $activity,
        private readonly IdentityImageStorage $identityImages = new IdentityImageStorage,
    ) {}

    /**
     * Register a new customer user and create their linked customer profile.
     * The account starts suspended until an admin activates it.
     *
     * The phone must have been verified first (POST /auth/phone/verify):
     * the DTO carries the verification token, which is checked here and
     * consumed in the same transaction so it cannot be reused.
     */
    public function execute(RegisterUserDTO $dto): UserEntity
    {
        $this->verifyPhoneToken($dto);

        $dto = $dto->withStoredImages(
            $this->storeImage($dto->identityFrontImage),
            $this->storeImage($dto->identityBackImage),
        );

        $entity = DB::transaction(function () use ($dto): UserEntity {
            $user = $this->users->create($dto->toPersistenceArray());
            $this->customers->create($dto->toCustomerPersistenceArray($user->id));

            PhoneVerification::query()
                ->where('phone', $dto->phone->value)
                ->update([
                    'verification_token_hash' => null,
                    'token_expires_at' => null,
                ]);

            return $this->users->findById($user->id) ?? $user;
        });

        $userModel = User::query()->find($entity->id);

        $this->activity->log($userModel, 'auth.register', $userModel, [], [
            'phone' => $dto->phone->value,
            'role' => 'customer',
        ]);

        return $entity;
    }

    private function verifyPhoneToken(RegisterUserDTO $dto): void
    {
        $record = PhoneVerification::query()->where('phone', $dto->phone->value)->first();

        $valid = $record !== null
            && $record->isTokenUsable()
            && $dto->phoneVerificationToken !== null
            && Hash::check($dto->phoneVerificationToken, (string) $record->verification_token_hash);

        if (! $valid) {
            throw ValidationException::withMessages([
                'phone_verification_token' => ['The phone number has not been verified.'],
            ]);
        }
    }

    private function storeImage(UploadedFile|string $image): string
    {
        return $this->identityImages->store($image);
    }
}

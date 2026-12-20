<?php

namespace App\Features\Users\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Customers\Domain\Repositories\CustomerRepositoryInterface;
use App\Features\Users\Application\DTOs\RegisterUserDTO;
use App\Features\Users\Application\Services\AuthError;
use App\Features\Users\Application\Services\IdentityImageStorage;
use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Repositories\UserRepositoryInterface;
use App\Features\Users\Infrastructure\Persistence\Models\PhoneVerification;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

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
        // Re-checked here (not only in request validation) so a
        // duplicate that validation cannot see — a stored phone
        // in international form, or an account created after the
        // code was verified — still gets the plain duplicate
        // reason instead of a database error, and before any
        // identity image is stored.
        if (AuthError::phoneAlreadyRegistered($dto->phone)) {
            AuthError::throwKnown('phone', 'phone_already_registered', 'auth.phone_already_registered');
        }

        if (User::query()->where('identity_number', $dto->identityNumber)->exists()) {
            AuthError::throwKnown('identity_number', 'identity_already_registered', 'auth.identity_already_registered');
        }

        $this->verifyPhoneToken($dto);

        $dto = $dto->withStoredImages(
            $this->storeImage($dto->identityFrontImage),
            $this->storeImage($dto->identityBackImage),
        );

        try {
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
        } catch (UniqueConstraintViolationException $e) {
            // A duplicate the pre-checks could not see (race, or a
            // stored format variant) is a known refusal, never a
            // generic server error.
            $message = strtolower($e->getMessage());
            if (str_contains($message, 'identity')) {
                AuthError::throwKnown('identity_number', 'identity_already_registered', 'auth.identity_already_registered');
            }
            AuthError::throwKnown('phone', 'phone_already_registered', 'auth.phone_already_registered');
        } catch (QueryException $e) {
            $message = strtolower($e->getMessage());
            if (str_contains($message, 'city_id') || str_contains($message, 'district_id')
                || str_contains($message, 'customers_city') || str_contains($message, 'customers_district')) {
                AuthError::throwKnown('district_id', 'address_invalid', 'auth.address_invalid');
            }
            throw $e;
        }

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
            AuthError::throwKnown('phone_verification_token', 'phone_not_verified', 'auth.phone_not_verified');
        }
    }

    private function storeImage(UploadedFile|string $image): string
    {
        return $this->identityImages->store($image);
    }
}

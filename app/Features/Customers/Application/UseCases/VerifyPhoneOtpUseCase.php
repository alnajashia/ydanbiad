<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Customers\Domain\Entities\CustomerEntity;
use App\Features\Customers\Domain\Repositories\CustomerRepositoryInterface;
use App\Features\Users\Infrastructure\Persistence\Models\PhoneVerification;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class VerifyPhoneOtpUseCase
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly CustomerRepositoryInterface $customers,
    ) {}

    public function execute(int $userId, string $code): CustomerEntity
    {
        $userPhone = User::query()->find($userId)?->phone;

        $record = $userPhone !== null
            ? PhoneVerification::query()->where('phone', $userPhone)->first()
            : null;

        if ($record === null || $record->isCodeExpired()) {
            throw ValidationException::withMessages([
                'code' => [__('errors.code_expired_or_not_requested')],
            ]);
        }

        if ($record->attempts >= self::MAX_ATTEMPTS) {
            throw ValidationException::withMessages([
                'code' => [__('errors.code_too_many_attempts')],
            ]);
        }

        if (! Hash::check($code, $record->code_hash)) {
            $record->increment('attempts');

            throw ValidationException::withMessages([
                'code' => [__('errors.code_invalid')],
            ]);
        }

        // Single-use: expire the code immediately and mark the phone verified.
        $record->update([
            'verified_at' => now(),
            'expires_at' => now(),
        ]);

        $customer = $this->customers->findOrCreateForUser($userId);

        return $this->customers->update($customer->id, [
            'phone_verified_at' => now(),
        ]);
    }
}

<?php

namespace App\Features\Users\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Users\Application\Services\AuthError;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Infrastructure\Persistence\Models\PhoneVerification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Pre-registration phone verification (step 2 of 2): check the code the
 * user received. A wrong code is a 422 and the user stays on the same
 * step; after 5 wrong attempts the code is locked until a new one is
 * requested. A correct code marks the phone verified and returns a
 * short-lived verification token the register endpoint accepts.
 */
class VerifyPhoneCodeUseCase
{
    public const MAX_ATTEMPTS = 5;

    public const TOKEN_TTL_SECONDS = 1800;

    public function __construct(
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @return array{verification_token: string, expires_in_seconds: int}
     */
    public function execute(PhoneNumber $phone, string $code): array
    {
        // The number may have been registered after the code was
        // requested (or the code predates the account): refuse
        // with the duplicate reason, not a code error.
        if (AuthError::phoneAlreadyRegistered($phone)) {
            $this->activity->log(null, 'phone.code_verification_failed', null, [], [
                'phone' => $phone->value,
                'reason' => 'already_registered',
            ]);

            AuthError::throwKnown('phone', 'phone_already_registered', 'auth.phone_already_registered');
        }

        $record = PhoneVerification::query()->where('phone', $phone->value)->first();

        if ($record === null || $record->isCodeExpired()) {
            $this->activity->log(null, 'phone.code_verification_failed', null, [], [
                'phone' => $phone->value,
                'reason' => 'invalid_or_expired',
            ]);

            AuthError::throwKnown('code', 'phone_code_expired', 'auth.phone_code_expired');
        }

        if ($record->attempts >= self::MAX_ATTEMPTS) {
            $this->activity->log(null, 'phone.code_verification_failed', null, [], [
                'phone' => $phone->value,
                'reason' => 'too_many_attempts',
            ]);

            AuthError::throwKnown('code', 'phone_code_locked', 'auth.phone_code_locked');
        }

        if (! Hash::check($code, $record->code_hash)) {
            $record->increment('attempts');

            $this->activity->log(null, 'phone.code_verification_failed', null, [], [
                'phone' => $phone->value,
                'reason' => 'wrong_code',
                'attempts' => $record->attempts,
            ]);

            AuthError::throwKnown('code', 'phone_code_wrong', 'auth.phone_code_wrong');
        }

        $token = Str::random(32);

        $record->update([
            'verified_at' => now(),
            'verification_token_hash' => Hash::make($token),
            'token_expires_at' => now()->addSeconds(self::TOKEN_TTL_SECONDS),
        ]);

        $this->activity->log(null, 'phone.code_verified', null, [], [
            'phone' => $phone->value,
        ]);

        return [
            'verification_token' => $token,
            'expires_in_seconds' => self::TOKEN_TTL_SECONDS,
        ];
    }
}

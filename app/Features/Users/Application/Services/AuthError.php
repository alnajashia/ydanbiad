<?php

namespace App\Features\Users\Application\Services;

use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Known auth/registration refusals, in one place.
 *
 * Every refusal a user can cause (duplicate phone/identity, wrong
 * or expired code, unverified phone, ...) must reach the app as a
 * 422 carrying BOTH a plain message in the UI language and a
 * stable machine `code`, so the app shows the exact reason and
 * never flattens a known case into a generic server error.
 */
final class AuthError
{
    /** @throws ValidationException always */
    public static function throwKnown(string $field, string $code, string $messageKey): never
    {
        $message = __($messageKey);
        $exception = ValidationException::withMessages([
            $field => [$message],
        ]);
        $exception->response = response()->json([
            'message' => $message,
            'errors' => [$field => [$message]],
            'code' => $code,
        ], 422);

        throw $exception;
    }

    /**
     * Is this phone already held by a non-deleted account, in any
     * stored format? Older/seeded rows may carry the international
     * (+967...) or national (0...) form while registration always
     * normalizes to the 9-digit local form — an exact-match check
     * would miss those rows, send an OTP, and only fail later with
     * an opaque error. Soft-deleted accounts do not count: their
     * phone is free to register again.
     */
    public static function phoneAlreadyRegistered(PhoneNumber $phone): bool
    {
        $local = $phone->value;

        return User::query()
            ->whereIn('phone', [$local, '0'.$local, '967'.$local, '+967'.$local, '00967'.$local])
            ->exists();
    }
}

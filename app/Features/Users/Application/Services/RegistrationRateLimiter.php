<?php

namespace App\Features\Users\Application\Services;

use Illuminate\Http\JsonResponse;

/**
 * Fair registration throttling (see AuthRateLimiter for the rule).
 *
 * Checked by the controllers AFTER validation succeeds and keyed by
 * the phone number only: validation failures never count, different
 * people on one shared network never block each other, and the same
 * phone cannot escape its limit by switching networks. A generous
 * per-IP ceiling still stops mass account creation from one address.
 * The 429 body carries `code: too_many_attempts` and
 * `retry_after_seconds` (plus the matching `Retry-After` header) so
 * the app can tell the user exactly how long to wait.
 */
class RegistrationRateLimiter
{
    /** Valid registration attempts per phone per window. */
    private const REGISTER_MAX = 5;

    private const REGISTER_WINDOW_SECONDS = 600; // 10 minutes

    /** Valid registrations per IP per hour (shared-network safe). */
    private const REGISTER_IP_MAX = 30;

    private const REGISTER_IP_WINDOW_SECONDS = 3600;

    /** Identity-image presigns per phone per window. */
    private const PRESIGN_MAX = 10;

    private const PRESIGN_WINDOW_SECONDS = 600;

    public function __construct(
        private readonly AuthRateLimiter $limiter,
    ) {}

    /**
     * Returns a 429 response when the caller must wait, or null when
     * the attempt may proceed (recording it in that case).
     */
    public function checkRegister(string $normalizedPhone, ?string $ip): ?JsonResponse
    {
        return $this->limiter->checkAndRecord(
            'register',
            $normalizedPhone,
            self::REGISTER_MAX,
            self::REGISTER_WINDOW_SECONDS,
            'إنشاء الحساب',
            $ip,
            self::REGISTER_IP_MAX,
            self::REGISTER_IP_WINDOW_SECONDS,
        );
    }

    public function checkPresign(string $normalizedPhone, ?string $ip): ?JsonResponse
    {
        return $this->limiter->checkAndRecord(
            'register-presign',
            $normalizedPhone,
            self::PRESIGN_MAX,
            self::PRESIGN_WINDOW_SECONDS,
            'رفع صورة الهوية',
            $ip,
        );
    }
}

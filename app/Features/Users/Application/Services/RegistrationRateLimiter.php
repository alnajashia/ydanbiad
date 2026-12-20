<?php

namespace App\Features\Users\Application\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Fair registration throttling.
 *
 * The old route middleware (`throttle:10,1`) keyed ONLY by IP, so
 * everyone behind one carrier NAT / shared Wi-Fi shared a single
 * 10-per-minute bucket, and every validation failure (duplicate
 * phone, oversized image, ...) burned an attempt. A user fixing a
 * typo a few times — or simply registering after neighbours on the
 * same network — hit "too many attempts" through no fault of theirs.
 *
 * This limiter is therefore checked by the controllers AFTER
 * validation succeeds, and keyed by phone + IP:
 *  - validation failures never count;
 *  - different people on one shared network never block each other;
 *  - a generous per-IP ceiling still stops mass account creation.
 * The 429 body carries `retry_after_seconds` (and the matching
 * `Retry-After` header) so the app can tell the user exactly how
 * long to wait, in plain language.
 */
class RegistrationRateLimiter
{
    /** Valid registration attempts per phone+IP per window. */
    private const REGISTER_MAX = 5;

    private const REGISTER_WINDOW_SECONDS = 600; // 10 minutes

    /** Valid registrations per IP per hour (shared-network safe). */
    private const REGISTER_IP_MAX = 30;

    private const REGISTER_IP_WINDOW_SECONDS = 3600;

    /** Identity-image presigns per phone+IP per window. */
    private const PRESIGN_MAX = 10;

    private const PRESIGN_WINDOW_SECONDS = 600;

    /**
     * Returns a 429 response when the caller must wait, or null when
     * the attempt may proceed (recording it in that case).
     */
    public function checkRegister(string $normalizedPhone, ?string $ip): ?JsonResponse
    {
        return $this->check([
            ['register:phone:'.hash('sha256', $normalizedPhone.'|'.($ip ?? '')), self::REGISTER_MAX, self::REGISTER_WINDOW_SECONDS],
            ['register:ip:'.hash('sha256', $ip ?? ''), self::REGISTER_IP_MAX, self::REGISTER_IP_WINDOW_SECONDS],
        ]);
    }

    public function checkPresign(string $normalizedPhone, ?string $ip): ?JsonResponse
    {
        return $this->check([
            ['register-presign:phone:'.hash('sha256', $normalizedPhone.'|'.($ip ?? '')), self::PRESIGN_MAX, self::PRESIGN_WINDOW_SECONDS],
        ]);
    }

    /**
     * @param  list<array{0: string, 1: int, 2: int}>  $limits  [key, max attempts, window seconds]
     */
    private function check(array $limits): ?JsonResponse
    {
        $retryAfter = 0;
        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $retryAfter = max($retryAfter, RateLimiter::availableIn($key));
            }
        }

        if ($retryAfter > 0) {
            return response()->json([
                'message' => "حاولت إنشاء الحساب مرات كثيرة في وقت قصير. انتظر {$retryAfter} ثانية ثم اضغط «إنشاء الحساب» مجدداً.",
                'code' => 'too_many_registration_attempts',
                'retry_after_seconds' => $retryAfter,
            ], 429)->header('Retry-After', (string) $retryAfter);
        }

        foreach ($limits as [$key, , $window]) {
            RateLimiter::hit($key, $window);
        }

        return null;
    }
}

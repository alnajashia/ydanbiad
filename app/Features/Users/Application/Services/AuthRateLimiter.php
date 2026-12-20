<?php

namespace App\Features\Users\Application\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Fair, per-person throttling for every authentication endpoint.
 *
 * Ahmed's rule: a limit blocks ONE phone number (or, for the SMS
 * sender, one username) for a fixed duration — never the whole
 * system and never everyone who happens to share one network
 * (carrier NAT / shared Wi-Fi). The old per-IP route throttles
 * (`throttle:5,1` etc.) did exactly that: five logins a minute from
 * one shared IP locked out every neighbour, and validation typos
 * burned attempts too.
 *
 * So these limits are checked by the controllers/use cases AFTER
 * form validation succeeds, and keyed by the normalized phone
 * number + action:
 *  - validation errors (missing fields, malformed code, short new
 *    password, ...) never count;
 *  - failed credential attempts (wrong password / wrong code) DO
 *    count, and a success clears that phone's bucket;
 *  - code-sending actions count each code actually issued (or, for
 *    forgot-password, each valid request, so the answer never
 *    reveals whether the phone is registered);
 *  - a very wide per-IP ceiling remains only as an anti-abuse
 *    backstop against mass attacks from one address — far above
 *    anything a shared network of normal users reaches.
 *
 * Every 429 carries the same contract for the apps:
 *   { "message": "…انتظر {seconds} ثانية…",
 *     "code": "too_many_attempts",
 *     "retry_after_seconds": <int> }
 * plus a matching `Retry-After` header, so the user is always told
 * the exact remaining wait in plain Arabic. The window is fixed:
 * it starts at the first counted attempt and is never extended by
 * further attempts while blocked.
 */
class AuthRateLimiter
{
    /** Failed logins per phone before the fixed wait. */
    public const LOGIN_MAX_FAILURES = 5;

    public const LOGIN_WINDOW_SECONDS = 600; // 10 minutes

    /** Failed SMS-device logins per username before the fixed wait. */
    public const SMS_LOGIN_MAX_FAILURES = 5;

    public const SMS_LOGIN_WINDOW_SECONDS = 600;

    /** Codes issued per phone per hour (send / resend). */
    public const OTP_SEND_MAX = 5;

    public const OTP_SEND_WINDOW_SECONDS = 3600; // 1 hour

    /** Wrong OTP codes per phone before the fixed wait. */
    public const OTP_VERIFY_MAX_FAILURES = 5;

    public const OTP_VERIFY_WINDOW_SECONDS = 600;

    /** Forgot-password requests per phone per hour. */
    public const FORGOT_PASSWORD_MAX = 5;

    public const FORGOT_PASSWORD_WINDOW_SECONDS = 3600;

    /** Wrong reset codes per phone before the fixed wait. */
    public const RESET_PASSWORD_MAX_FAILURES = 5;

    public const RESET_PASSWORD_WINDOW_SECONDS = 600;

    /** Wrong current-password attempts per phone (signed-in change). */
    public const CHANGE_PASSWORD_MAX_FAILURES = 5;

    public const CHANGE_PASSWORD_WINDOW_SECONDS = 600;

    /** Failed refresh-token attempts per token before the fixed wait. */
    public const REFRESH_MAX_FAILURES = 10;

    public const REFRESH_WINDOW_SECONDS = 600;

    /**
     * Wide anti-abuse ceiling: counted attempts per IP per window.
     * Deliberately far above shared-network normal use.
     */
    public const IP_CEILING_MAX = 100;

    public const IP_CEILING_WINDOW_SECONDS = 600;

    /**
     * Returns the 429 response when this phone/username (or the wide
     * IP ceiling) is currently blocked, or null when the attempt may
     * proceed. Records nothing — pair with recordFailure() / clear()
     * for credential checks, or record() after a code is issued.
     */
    public function blocked(
        string $action,
        string $identifier,
        int $max,
        string $what,
        ?string $ip = null,
        int $ipMax = self::IP_CEILING_MAX,
    ): ?JsonResponse {
        $retryAfter = 0;

        $key = $this->key($action, $identifier);
        if (RateLimiter::tooManyAttempts($key, $max)) {
            $retryAfter = max($retryAfter, RateLimiter::availableIn($key));
        }

        if ($ip !== null && $ip !== '') {
            $ipKey = $this->ipKey($action, $ip);
            if (RateLimiter::tooManyAttempts($ipKey, $ipMax)) {
                $retryAfter = max($retryAfter, RateLimiter::availableIn($ipKey));
            }
        }

        return $retryAfter > 0 ? $this->tooManyAttempts($retryAfter, $what) : null;
    }

    /**
     * Check-and-record in one step, for actions where every valid
     * request itself is what must be limited (forgot-password,
     * registration). Returns the 429 when blocked (recording
     * nothing in that case), or null after recording the attempt.
     */
    public function checkAndRecord(
        string $action,
        string $identifier,
        int $max,
        int $windowSeconds,
        string $what,
        ?string $ip = null,
        int $ipMax = self::IP_CEILING_MAX,
        int $ipWindowSeconds = self::IP_CEILING_WINDOW_SECONDS,
    ): ?JsonResponse {
        $blocked = $this->blocked($action, $identifier, $max, $what, $ip, $ipMax);
        if ($blocked !== null) {
            return $blocked;
        }

        $this->record($action, $identifier, $windowSeconds, $ip, $ipWindowSeconds);

        return null;
    }

    /** Record one counted attempt (e.g. a code actually issued). */
    public function record(
        string $action,
        string $identifier,
        int $windowSeconds,
        ?string $ip = null,
        int $ipWindowSeconds = self::IP_CEILING_WINDOW_SECONDS,
    ): void {
        RateLimiter::hit($this->key($action, $identifier), $windowSeconds);

        if ($ip !== null && $ip !== '') {
            RateLimiter::hit($this->ipKey($action, $ip), $ipWindowSeconds);
        }
    }

    /** Record one failed credential attempt for this phone/username. */
    public function recordFailure(
        string $action,
        string $identifier,
        int $windowSeconds,
        ?string $ip = null,
    ): void {
        $this->record($action, $identifier, $windowSeconds, $ip);
    }

    /** A success clears only this phone/username's bucket. */
    public function clear(string $action, string $identifier): void
    {
        RateLimiter::clear($this->key($action, $identifier));
    }

    /** The single 429 contract every auth endpoint returns. */
    public function tooManyAttempts(int $retryAfterSeconds, string $what): JsonResponse
    {
        $retryAfterSeconds = max(1, $retryAfterSeconds);

        return response()->json([
            'message' => "حاولت {$what} مرات كثيرة في وقت قصير. انتظر {$retryAfterSeconds} ثانية ثم حاول مجدداً.",
            'code' => 'too_many_attempts',
            'retry_after_seconds' => $retryAfterSeconds,
        ], 429)->header('Retry-After', (string) $retryAfterSeconds);
    }

    private function key(string $action, string $identifier): string
    {
        return 'auth:'.$action.':'.hash('sha256', $identifier);
    }

    private function ipKey(string $action, string $ip): string
    {
        return 'auth:'.$action.':ip:'.hash('sha256', $ip);
    }
}

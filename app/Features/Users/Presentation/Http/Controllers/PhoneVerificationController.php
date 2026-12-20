<?php

namespace App\Features\Users\Presentation\Http\Controllers;

use App\Features\Users\Application\Services\AuthRateLimiter;
use App\Features\Users\Application\UseCases\SendPhoneVerificationCodeUseCase;
use App\Features\Users\Application\UseCases\VerifyPhoneCodeUseCase;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Presentation\Http\Requests\SendPhoneCodeRequest;
use App\Features\Users\Presentation\Http\Requests\VerifyPhoneCodeRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Pre-registration phone verification (public, before any user exists):
 * request a code for a phone number, then verify it to receive the
 * token the register endpoint requires. The code itself is only stored
 * — nothing here sends an SMS.
 *
 * Limits are per phone number only (AuthRateLimiter): codes issued
 * per phone per hour, wrong codes per phone before a fixed wait.
 * Form-validation errors never count, and people sharing one network
 * never block each other.
 */
class PhoneVerificationController extends Controller
{
    public function __construct(
        private readonly SendPhoneVerificationCodeUseCase $sendCode,
        private readonly VerifyPhoneCodeUseCase $verifyCode,
        private readonly AuthRateLimiter $rateLimiter,
    ) {}

    public function sendCode(SendPhoneCodeRequest $request): JsonResponse
    {
        $phone = PhoneNumber::normalize((string) $request->validated('phone'));

        $blocked = $this->rateLimiter->blocked(
            'otp-send', $phone, AuthRateLimiter::OTP_SEND_MAX, 'طلب رمز التحقق', $request->ip(),
        );
        if ($blocked !== null) {
            return $blocked;
        }

        // Throws 422 for an already-registered phone or a resend
        // inside the 60-second interval; neither counts here — only
        // a code actually issued is recorded below.
        $result = $this->sendCode->execute(PhoneNumber::fromString($phone));

        $this->rateLimiter->record(
            'otp-send', $phone, AuthRateLimiter::OTP_SEND_WINDOW_SECONDS,
            $request->ip(), AuthRateLimiter::OTP_SEND_WINDOW_SECONDS,
        );

        return response()->json([
            'message' => __('auth.phone_code_sent'),
            ...$result,
        ]);
    }

    public function verifyCode(VerifyPhoneCodeRequest $request): JsonResponse
    {
        $phone = PhoneNumber::normalize((string) $request->validated('phone'));

        $blocked = $this->rateLimiter->blocked(
            'otp-verify', $phone, AuthRateLimiter::OTP_VERIFY_MAX_FAILURES, 'إدخال رمز التحقق', $request->ip(),
        );
        if ($blocked !== null) {
            return $blocked;
        }

        try {
            $result = $this->verifyCode->execute(
                PhoneNumber::fromString($phone),
                $request->validated('code'),
            );
        } catch (ValidationException $e) {
            $this->rateLimiter->recordFailure(
                'otp-verify', $phone, AuthRateLimiter::OTP_VERIFY_WINDOW_SECONDS, $request->ip(),
            );
            throw $e;
        }
        $this->rateLimiter->clear('otp-verify', $phone);

        return response()->json([
            'message' => 'Phone verified successfully.',
            ...$result,
        ]);
    }
}

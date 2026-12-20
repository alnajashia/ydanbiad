<?php

namespace App\Features\Customers\Presentation\Http\Controllers;

use App\Features\Customers\Application\UseCases\SendPhoneOtpUseCase;
use App\Features\Customers\Application\UseCases\VerifyPhoneOtpUseCase;
use App\Features\Customers\Presentation\Http\Requests\VerifyPhoneOtpRequest;
use App\Features\Customers\Presentation\Http\Resources\CustomerResource;
use App\Features\Users\Application\Services\AuthRateLimiter;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Signed-in customer phone OTP. Limits are per phone number only
 * (AuthRateLimiter), exactly like the pre-registration codes:
 * codes issued per phone per hour, wrong codes per phone before a
 * fixed wait with the exact duration in the 429.
 */
class CustomerOtpController extends Controller
{
    public function __construct(
        private readonly SendPhoneOtpUseCase $sendPhoneOtp,
        private readonly VerifyPhoneOtpUseCase $verifyPhoneOtp,
        private readonly AuthRateLimiter $rateLimiter,
    ) {}

    public function send(Request $request): JsonResponse
    {
        $phone = PhoneNumber::normalize((string) $request->user()->phone);

        $blocked = $this->rateLimiter->blocked(
            'otp-send', $phone, AuthRateLimiter::OTP_SEND_MAX, 'طلب رمز التحقق', $request->ip(),
        );
        if ($blocked !== null) {
            return $blocked;
        }

        // A resend inside the 60-second interval throws 422 and does
        // not count; only a code actually issued is recorded.
        $result = $this->sendPhoneOtp->execute($request->user()->id);

        $this->rateLimiter->record(
            'otp-send', $phone, AuthRateLimiter::OTP_SEND_WINDOW_SECONDS,
            $request->ip(), AuthRateLimiter::OTP_SEND_WINDOW_SECONDS,
        );

        return response()->json([
            'message' => 'Verification code sent.',
            ...$result,
        ]);
    }

    public function verify(VerifyPhoneOtpRequest $request): JsonResponse
    {
        $phone = PhoneNumber::normalize((string) $request->user()->phone);

        $blocked = $this->rateLimiter->blocked(
            'otp-verify', $phone, AuthRateLimiter::OTP_VERIFY_MAX_FAILURES, 'إدخال رمز التحقق', $request->ip(),
        );
        if ($blocked !== null) {
            return $blocked;
        }

        try {
            $customer = $this->verifyPhoneOtp->execute(
                $request->user()->id,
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
            'customer' => new CustomerResource($customer),
        ]);
    }
}

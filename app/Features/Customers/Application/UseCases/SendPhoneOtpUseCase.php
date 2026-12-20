<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Users\Infrastructure\Persistence\Models\PhoneVerification;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class SendPhoneOtpUseCase
{
    public const RESEND_INTERVAL_SECONDS = 60;

    /**
     * @return array{expires_at: string, debug_code?: string}
     */
    public function execute(int $userId): array
    {
        $userPhone = User::query()->find($userId)?->phone;

        if ($userPhone === null || $userPhone === '') {
            throw ValidationException::withMessages([
                'phone' => [__('errors.user_has_no_phone')],
            ]);
        }

        $record = PhoneVerification::query()->firstOrNew(['phone' => $userPhone]);

        if ($record->exists && $record->last_sent_at !== null) {
            $retryAfter = self::RESEND_INTERVAL_SECONDS - (int) $record->last_sent_at->diffInSeconds(now());
            if ($retryAfter > 0) {
                $message = __('auth.phone_code_resend_too_soon');
                $exception = ValidationException::withMessages(['phone' => [$message]]);
                $exception->response = response()->json([
                    'message' => $message,
                    'errors' => ['phone' => [$message]],
                    'retry_after_seconds' => $retryAfter,
                ], 422);

                throw $exception;
            }
        }

        $plainCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now = now();
        $expiresAt = $now->copy()->addMinutes(10);

        DB::transaction(function () use ($record, $userPhone, $plainCode, $expiresAt, $now, $userId): void {
            $record->fill([
                'code_hash' => Hash::make($plainCode),
                'expires_at' => $expiresAt,
                'last_sent_at' => $now,
                'attempts' => 0,
                'verified_at' => null,
                'verification_token_hash' => null,
                'token_expires_at' => null,
            ]);
            $record->save();

            SmsMessage::create([
                'recipient_phone' => $userPhone,
                'body' => "رمز التحقق لرقم هاتفك في يداً بيد هو: {$plainCode}",
                'purpose' => 'customer_phone_otp',
                'user_id' => $userId,
                'status' => 'queued',
            ]);
        });

        $result = ['expires_at' => $expiresAt->toAtomString()];

        if (config('app.debug') || app()->environment(['local', 'testing'])) {
            $result['debug_code'] = $plainCode;
        }

        return $result;
    }
}

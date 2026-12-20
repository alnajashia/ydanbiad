<?php

namespace App\Features\Users\Presentation\Http\Controllers;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Users\Application\Services\TokenService;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Infrastructure\Persistence\Models\PasswordResetCode;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    public function __construct(
        private readonly TokenService $tokens,
    ) {}

    /** Staff may change only their password — never personal data. */
    public function change(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [], ['current_password' => 'كلمة المرور الحالية', 'new_password' => 'كلمة المرور الجديدة']);

        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['كلمة المرور الحالية غير صحيحة.'],
            ]);
        }

        DB::transaction(function () use ($user, $data): void {
            $user->forceFill(['password' => Hash::make($data['new_password'])])->save();

            // SEC-004: Revoke all other access tokens & all refresh tokens on password change.
            $currentTokenId = $user->currentAccessToken()?->id;
            $user->tokens()
                ->when($currentTokenId !== null, fn ($q) => $q->where('id', '!=', $currentTokenId))
                ->delete();

            DB::table('refresh_tokens')
                ->where('user_id', $user->id)
                ->whereNull('revoked_at')
                ->when($currentTokenId !== null, fn ($q) => $q->where('access_token_id', '!=', $currentTokenId))
                ->update(['revoked_at' => now()]);
        });

        return response()->json(['message' => 'تم تغيير كلمة المرور بنجاح.']);
    }

    /**
     * Forgot password: stores a hashed 6-digit code + a queued SMS row
     * (storage only — no sending code, standing rule). Always the same
     * generic response so phone numbers cannot be enumerated.
     */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:32']]);
        $phone = PhoneNumber::normalize($data['phone']);
        $user = User::query()->where('phone', $phone)->first();

        if ($user !== null) {
            $code = (string) random_int(100000, 999999);
            DB::transaction(function () use ($user, $code): void {
                PasswordResetCode::query()->where('user_id', $user->id)->whereNull('used_at')->delete();
                PasswordResetCode::query()->create([
                    'user_id' => $user->id,
                    'code_hash' => Hash::make($code),
                    'expires_at' => now()->addMinutes(15),
                ]);
                SmsMessage::query()->create([
                    'recipient_phone' => $user->phone,
                    'body' => "رمز استرجاع كلمة المرور في خدمة «يد بيد» هو: {$code}. صالح لمدة 15 دقيقة. لا تشاركه مع أحد.",
                    'purpose' => 'password_reset',
                    'user_id' => $user->id,
                    'status' => 'queued',
                ]);
            });
        }

        return response()->json([
            'message' => 'إذا كان رقم الهاتف مسجلاً لدينا، فسيصلك رمز استرجاع كلمة المرور برسالة نصية.',
        ]);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'code' => ['required', 'string', 'size:6'],
            'new_password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);
        $phone = PhoneNumber::normalize($data['phone']);
        $user = User::query()->where('phone', $phone)->first();

        $invalid = fn () => ValidationException::withMessages([
            'code' => ['رمز الاسترجاع غير صحيح أو منتهي الصلاحية.'],
        ]);

        if ($user === null) {
            throw $invalid();
        }

        DB::transaction(function () use ($user, $data, $invalid): void {
            $record = PasswordResetCode::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->latest()
                ->lockForUpdate()
                ->first();

            if ($record === null || $record->expires_at->isPast() || $record->attempts >= 5) {
                throw $invalid();
            }

            if (! Hash::check($data['code'], $record->code_hash)) {
                $record->increment('attempts');
                throw $invalid();
            }

            $record->forceFill(['used_at' => now()])->save();
            $user->forceFill(['password' => Hash::make($data['new_password'])])->save();
            // Revoke BOTH Sanctum access tokens AND refresh_tokens.
            $this->tokens->revokeAllSessions($user->id);
        });

        return response()->json(['message' => 'تم تعيين كلمة مرور جديدة بنجاح. سجّل الدخول الآن.']);
    }
}

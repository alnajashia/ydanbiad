<?php

namespace App\Features\Users\Presentation\Http\Controllers;

use App\Features\Users\Application\Services\AuthError;
use App\Features\Users\Application\Services\RegistrationRateLimiter;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Infrastructure\Persistence\Models\PhoneVerification;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Direct-to-Cloudflare-R2 presigned PUT upload endpoints.
 *
 * The backend NEVER proxies image bytes: it validates the caller and
 * generates a 10-minute S3/R2 presigned PUT URL locally (HMAC-SHA256,
 * zero network calls). The Flutter/Web client uploads the image directly
 * to Cloudflare R2 via HTTP PUT, then submits only the returned `path`
 * string to /register, /users, or /branch-manager/employees.
 */
class DirectUploadController extends Controller
{
    public function __construct(
        private readonly RegistrationRateLimiter $registrationRateLimiter,
    ) {}

    private const PRESIGN_TTL_MINUTES = 10;

    private const MAX_FILE_BYTES = 5_242_880; // 5 MB

    /** @var array<string, string> */
    private const ALLOWED_MIME_TO_EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * Public pre-registration presign: requires the verified phone + token
     * from POST /api/auth/phone/verify so unauthenticated callers cannot
     * abuse presigned upload URLs.
     */
    public function presignRegistration(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'phone_verification_token' => ['required', 'string', 'max:255'],
            'content_type' => ['required', 'string', Rule::in(array_keys(self::ALLOWED_MIME_TO_EXT))],
            'file_size' => ['required', 'integer', 'min:1', 'max:'.self::MAX_FILE_BYTES],
        ], [
            'file_size.max' => 'صورة الهوية كبيرة جداً، اختر صورة أصغر وحاول مجدداً.',
        ]);

        $phone = PhoneNumber::normalize($data['phone']);
        $record = PhoneVerification::query()->where('phone', $phone)->first();

        $valid = $record !== null
            && $record->isTokenUsable()
            && Hash::check($data['phone_verification_token'], (string) $record->verification_token_hash);

        if (! $valid) {
            AuthError::throwKnown('phone_verification_token', 'phone_not_verified', 'auth.phone_not_verified');
        }

        // Same fair per-phone limit as registration itself; the old
        // per-IP route throttle blocked shared networks here too.
        $limited = $this->registrationRateLimiter->checkPresign($phone, $request->ip());
        if ($limited !== null) {
            return $limited;
        }

        return $this->issuePresignedPut($data['content_type'], (int) $data['file_size']);
    }

    /**
     * Authenticated presign for staff/admin/users uploading identity images.
     */
    public function presignAuthenticated(Request $request): JsonResponse
    {
        $data = $request->validate([
            'content_type' => ['required', 'string', Rule::in(array_keys(self::ALLOWED_MIME_TO_EXT))],
            'file_size' => ['required', 'integer', 'min:1', 'max:'.self::MAX_FILE_BYTES],
        ], [
            'file_size.max' => 'صورة الهوية كبيرة جداً، اختر صورة أصغر وحاول مجدداً.',
        ]);

        return $this->issuePresignedPut($data['content_type'], (int) $data['file_size']);
    }

    private function issuePresignedPut(string $contentType, int $fileSize): JsonResponse
    {
        $diskName = (string) config('filesystems.uploads_disk', 'public');

        // A misconfigured cloud disk (missing key/secret/bucket/
        // endpoint) must never surface as a generic 500 at the
        // final registration step: answer direct_upload:false so
        // the client falls back to multipart upload through the
        // backend, exactly as when UPLOADS_DISK is local.
        $diskConfig = (array) config("filesystems.disks.{$diskName}", []);
        $cloudConfigComplete = ($diskConfig['driver'] ?? null) !== 's3'
            || (! empty($diskConfig['key']) && ! empty($diskConfig['secret'])
                && ! empty($diskConfig['bucket']) && ! empty($diskConfig['endpoint']));

        try {
            $disk = Storage::disk($diskName);
            $canPresign = $cloudConfigComplete
                && method_exists($disk, 'temporaryUploadUrl')
                && $diskName !== 'public' && $diskName !== 'local';

            if (! $canPresign) {
                return $this->directUploadUnavailable();
            }

            $ext = self::ALLOWED_MIME_TO_EXT[$contentType];
            $path = sprintf('identity/%s/%s.%s', now()->format('Y/m'), (string) Str::uuid(), $ext);
            $expiresAt = now()->addMinutes(self::PRESIGN_TTL_MINUTES);

            ['url' => $uploadUrl, 'headers' => $headers] = $disk->temporaryUploadUrl(
                $path,
                $expiresAt,
                [
                    'ContentType' => $contentType,
                    'ContentLength' => $fileSize,
                ],
            );
        } catch (Throwable $e) {
            Log::warning('Direct identity upload presign failed; client will fall back to multipart', [
                'disk' => $diskName,
                'error' => $e->getMessage(),
            ]);

            return $this->directUploadUnavailable();
        }

        return response()->json([
            'direct_upload' => true,
            'upload_url' => $uploadUrl,
            'method' => 'PUT',
            'headers' => array_merge(['Content-Type' => $contentType], $headers),
            'path' => $path,
            'expires_in_seconds' => self::PRESIGN_TTL_MINUTES * 60,
        ]);
    }

    private function directUploadUnavailable(): JsonResponse
    {
        return response()->json([
            'direct_upload' => false,
            'message' => 'Direct R2 upload is only available when UPLOADS_DISK is set to r2 or s3. Submit the image as multipart/form-data instead.',
        ], 400);
    }
}

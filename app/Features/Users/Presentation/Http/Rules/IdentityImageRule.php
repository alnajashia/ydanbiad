<?php

namespace App\Features\Users\Presentation\Http\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

/**
 * Validates an identity image field as EITHER:
 *  1. A direct-uploaded Cloudflare R2 object key returned by POST /api/uploads/presign*
 *     (format: identity/YYYY/MM/<uuid>.<jpg|jpeg|png|webp>), OR
 *  2. A traditional UploadedFile image (<= 5MB, png/jpg/jpeg/webp) for local dev/tests.
 */
class IdentityImageRule implements ValidationRule
{
    public const PATH_PATTERN = '/\Aidentity\/[0-9]{4}\/[0-9]{2}\/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\.(jpg|jpeg|png|webp)\z/i';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value)) {
            if (! preg_match(self::PATH_PATTERN, $value)) {
                $fail('صورة الهوية غير صالحة، اختر صورة JPG أو PNG واضحة وحاول مجدداً.');
            }

            return;
        }

        if ($value instanceof UploadedFile) {
            $validator = Validator::make(
                [$attribute => $value],
                [$attribute => ['image', 'max:5120', 'mimes:png,jpg,jpeg,webp']],
            );

            if ($validator->fails()) {
                $fail($value->getSize() > 5120 * 1024
                    ? 'صورة الهوية كبيرة جداً، اختر صورة أصغر وحاول مجدداً.'
                    : 'صورة الهوية غير صالحة، اختر صورة JPG أو PNG واضحة وحاول مجدداً.');
            }

            return;
        }

        $fail('صورة الهوية مطلوبة، اختر صورة JPG أو PNG واضحة.');
    }
}

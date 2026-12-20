<?php

namespace App\Features\Users\Application\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Stores an identity image uploaded as a file.
 *
 * Direct-to-R2 uploads arrive as an object-key string and pass
 * through untouched. A file is stored on the configured uploads
 * disk; if that disk refuses (misconfiguration, outage), it falls
 * back to the public disk instead of surfacing an opaque 500.
 * Only when every disk fails does the caller get a clear Arabic
 * validation error the user can act on.
 */
class IdentityImageStorage
{
    public function store(UploadedFile|string $image): string
    {
        if (is_string($image)) {
            return $image;
        }

        $disks = array_values(array_unique([
            (string) config('filesystems.uploads_disk', 'public'),
            'public',
        ]));

        foreach ($disks as $disk) {
            try {
                $path = $image->store('identity', $disk);
            } catch (Throwable) {
                $path = false;
            }

            if (is_string($path) && $path !== '') {
                return $path;
            }
        }

        throw ValidationException::withMessages([
            'identity_front_image' => ['تعذر حفظ صورة الهوية، تحقق من الصورة وحاول مجدداً.'],
        ]);
    }
}

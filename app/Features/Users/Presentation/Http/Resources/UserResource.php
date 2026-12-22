<?php

namespace App\Features\Users\Presentation\Http\Resources;

use App\Features\Customers\Presentation\Http\Resources\CustomerResource;
use App\Features\Permissions\Application\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class UserResource extends JsonResource
{
    /**
     * Seeded placeholder paths that were never actually uploaded.
     *
     * @var list<string>
     */
    private const PLACEHOLDER_PATHS = [
        'identity/front.jpg',
        'identity/back.jpg',
    ];

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'full_name' => $this->fullName,
            'phone' => $this->phone->value,
            'gender' => $this->gender->value,
            'status' => $this->status->value,
            'identity_type' => $this->identityType->value,
            'identity_number' => $this->identityNumber,
            'identity_front_image' => $this->existingImage($this->identityFrontImage),
            'identity_back_image' => $this->existingImage($this->identityBackImage),
            'identity_expiry_date' => $this->identityExpiryDate->format('Y-m-d'),
            'account_verified_at' => $this->accountVerifiedAt?->format(DATE_ATOM),
            'role' => $this->role->value,
            // Read-only protection visibility (Ahmed, 2026-12-22):
            // staff who can view users (users.view route middleware)
            // receive is_protected in the users list so the UI
            // hides every action — details included — on a
            // protected account (the detail endpoint itself
            // refuses non-owners server-side; the owner still
            // sees his own detail). A system admin with an explicit
            // permissions.manage grant — the only one who may toggle
            // protection — sees it everywhere. Everywhere else
            // (including /me for a non-explicit viewer and
            // unauthenticated login/register responses) the field is
            // omitted entirely, not merely false.
            'is_protected' => $this->when(
                app(PermissionService::class)->canUseUserProtection($request->user())
                    || in_array($request->route()?->getName(), ['users.index', 'users.show'], true),
                (bool) $this->isProtected,
            ),
            'customer' => $this->customer !== null ? new CustomerResource($this->customer) : null,
            'created_at' => $this->createdAt?->format(DATE_ATOM),
            'updated_at' => $this->updatedAt?->format(DATE_ATOM),
        ];
    }

    /**
     * Resolve an identity image path without making synchronous network
     * round-trips to S3/Supabase on every serialized user.
     *
     * - On local "public" disk, checks the local filesystem directly.
     * - On S3/cloud disks, signs a 15-minute temporary URL locally (HMAC,
     *   zero network calls) instead of calling $disk->exists().
     */
    private function existingImage(?string $path): ?string
    {
        if ($path === null || $path === '' || in_array($path, self::PLACEHOLDER_PATHS, true)) {
            return null;
        }

        $diskName = (string) config('filesystems.uploads_disk', 'public');

        try {
            $disk = Storage::disk($diskName);

            if ($diskName === 'public') {
                return $disk->exists($path) ? $path : null;
            }

            return $disk->temporaryUrl($path, now()->addMinutes(15));
        } catch (\Throwable $e) {
            Log::warning('Failed to sign identity image temporary URL', [
                'disk' => $diskName,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}

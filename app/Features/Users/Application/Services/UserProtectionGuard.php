<?php

namespace App\Features\Users\Application\Services;

use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;

/**
 * Protected accounts (users.is_protected, Ahmed 2026-12-21).
 *
 * While protection is on for an account, NOBODY else — not even
 * another admin — may modify it in any way: edit its data, activate
 * or suspend it, delete it, change its permissions, reset its
 * password, or edit/delete its employee or customer profile. The
 * account owner himself keeps full control of his own account,
 * including changing his own password and turning protection off.
 *
 * Turning protection ON is reserved to a full admin — admin role
 * with إدارة الصلاحيات effectively held, not explicitly denied.
 * Otherwise an admin whose permissions were withheld could protect
 * himself and lock the main admin out of ever editing him again,
 * and a non-admin could protect himself.
 * Turning it OFF is reserved to the account owner himself — another
 * admin cannot strip the main admin's protection.
 *
 * Every endpoint that mutates a user (or his employee/customer
 * profile, or his permission overrides) calls this guard before
 * writing. Self-service paths that only ever act on the caller
 * (POST /me/password, customer profile, forgot/reset password with
 * the code sent to the owner's own phone) need no guard: the owner
 * is the only person who can use them on his account.
 */
final class UserProtectionGuard
{
    /**
     * Block any modification of a protected account by someone other
     * than its owner.
     */
    public static function assertActorCanMutate(?User $actor, User $target): void
    {
        if (! $target->is_protected) {
            return;
        }

        if ($actor !== null && (int) $actor->id === (int) $target->id) {
            return;
        }

        abort(403, __('errors.user_protected'));
    }

    /**
     * Same check when only the target's id is at hand. A missing
     * target is left to the caller's own 404 handling.
     */
    public static function assertActorCanMutateUserId(?User $actor, int $targetUserId): void
    {
        $target = User::query()->find($targetUserId);

        if ($target !== null) {
            self::assertActorCanMutate($actor, $target);
        }
    }

    /**
     * Who may flip the protection flag itself:
     * - on:  a full admin only (admin role + permissions.manage not
     *        denied; including on his own account); a non-admin or a
     *        denied admin can never protect himself or anyone else.
     * - off: the account owner himself only; nobody else — not even
     *        another admin — can remove someone's protection.
     * Setting the flag to the value it already has is a no-op and is
     * allowed here; the general mutation guard above still blocks
     * other people from touching a protected account at all.
     */
    public static function assertActorCanSetProtection(?User $actor, User $target, bool $protected): void
    {
        if ($protected === (bool) $target->is_protected) {
            return;
        }

        if ($protected) {
            abort_unless(
                $actor !== null
                    && $actor->role === UserRole::Admin
                    && app(PermissionService::class)->has($actor, 'permissions.manage'),
                403,
                __('errors.user_protect_admin_only'),
            );

            return;
        }

        abort_unless(
            $actor !== null && (int) $actor->id === (int) $target->id,
            403,
            __('errors.user_unprotect_self_only'),
        );
    }
}

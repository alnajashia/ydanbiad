<?php

namespace App\Features\Users\Application\Services;

use App\Features\Permissions\Application\Services\PermissionService;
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
 * Using protection at all is reserved to a system admin who was
 * EXPLICITLY granted إدارة الصلاحيات personally (منح صريح,
 * Ahmed 2026-12-22) — the admin role's effective "everything"
 * default is not enough. A newly created admin, an admin denied
 * إدارة الصلاحيات, and a non-admin holder of it are all blocked
 * from every protection path (toggle, create-born-protected, and
 * the edit form) and do not even see the is_protected field.
 * Otherwise any admin could protect himself and lock the main
 * admin out of ever editing him again.
 * Turning it OFF is reserved to the account owner himself AND
 * still requires that explicit grant — another admin cannot strip
 * the main admin's protection, and an owner who lost the explicit
 * grant cannot stop his own protection either.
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
     * - on:  a system admin with an EXPLICIT permissions.manage
     *        grant only (including on his own account); a plain
     *        admin relying on the role default, a denied admin, and
     *        a non-admin can never protect himself or anyone else.
     * - off: the account owner himself only, and he must still hold
     *        that explicit grant; nobody else — not even another
     *        explicit admin — can remove someone's protection, and
     *        an owner who lost the grant cannot stop it either.
     * Setting the flag to the value it already has is a no-op and is
     * allowed here (edit forms echo the field); the dedicated
     * protection endpoint is stricter and rejects every caller
     * without the explicit grant, so it cannot be used as an oracle
     * for who is protected. The general mutation guard above still
     * blocks other people from touching a protected account at all.
     */
    public static function assertActorCanSetProtection(?User $actor, User $target, bool $protected): void
    {
        if ($protected === (bool) $target->is_protected) {
            return;
        }

        if ($protected) {
            abort_unless(
                app(PermissionService::class)->canUseUserProtection($actor),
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

        abort_unless(
            app(PermissionService::class)->canUseUserProtection($actor),
            403,
            __('errors.user_protect_admin_only'),
        );
    }
}

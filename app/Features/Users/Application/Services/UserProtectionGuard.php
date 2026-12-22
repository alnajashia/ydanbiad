<?php

namespace App\Features\Users\Application\Services;

use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Protected accounts (users.is_protected, Ahmed 2026-12-21).
 *
 * While protection is on for an account, NOBODY else — not even
 * another admin — may do anything with it at all (Ahmed,
 * 2026-12-22, strengthened): not even view/fetch its details
 * (user detail, employee detail, its permissions detail, or any
 * other single-record endpoint returning its details), let alone
 * edit its data, activate or suspend it, delete it, change its
 * permissions, reset its password, or edit/delete its employee
 * or customer profile. The account owner himself keeps full
 * control of his own account, including viewing his own details,
 * changing his own password and turning protection off.
 *
 * Using protection at all is reserved to a system admin who was
 * EXPLICITLY granted إدارة الصلاحيات personally (منح صريح,
 * Ahmed 2026-12-22) — the admin role's effective "everything"
 * default is not enough. A newly created admin, an admin denied
 * إدارة الصلاحيات, and a non-admin holder of it are all blocked
 * from every protection path (toggle, create-born-protected, and
 * the edit form). The only read-only visibility left
 * (2026-12-22) is the is_protected flag itself in the
 * users/employees LISTS, so the UI hides every action — details
 * included — on a protected account; the detail endpoints
 * themselves refuse non-owners server-side, and that flag grants
 * no power to toggle or bypass protection.
 * Otherwise any admin could protect himself and lock the main
 * admin out of ever editing him again.
 * Turning it OFF is reserved to the account owner himself AND
 * still requires that explicit grant — another admin cannot strip
 * the main admin's protection, and an owner who lost the explicit
 * grant cannot stop his own protection either.
 *
 * The PERSON BEING PROTECTED must also hold إدارة الصلاحيات by
 * explicit personal grant (Ahmed, 2026-12-22): enabling protection
 * on an account without that grant — admin role default, job
 * grant, and role grant do not count, and an explicit deny
 * refuses — is rejected with a 422 naming the remedy (grant
 * إدارة الصلاحيات first, then protect). That covers every enabling
 * path: the protection endpoint, the edit form, and born-protected
 * creation (a brand-new account cannot hold the grant yet, so it
 * is created unprotected, granted, then protected). Only the
 * enabling transition is checked: disabling, no-op echoes of an
 * already-protected account, and unrelated edits are not blocked
 * merely because the target later lost the grant.
 *
 * Every endpoint that mutates a user (or his employee/customer
 * profile, or his permission overrides) calls this guard before
 * writing, and every single-record detail endpoint for a user
 * calls the view guard before returning anything. Self-service paths that only ever act on the caller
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
     * Block VIEWING a protected account's details by someone other
     * than its owner (Ahmed, 2026-12-22): protected means protected
     * from everything, literally — a direct request for the user /
     * employee / permissions detail is refused 403, however many
     * permissions the caller holds. Only the owner sees his own
     * details. Lists still carry the is_protected flag so the UI
     * can hide every button, details included.
     */
    public static function assertActorCanView(?User $actor, User $target): void
    {
        self::assertActorCanMutate($actor, $target);
    }

    /**
     * Same view check when only the target's id is at hand.
     */
    public static function assertActorCanViewUserId(?User $actor, int $targetUserId): void
    {
        $target = User::query()->find($targetUserId);

        if ($target !== null) {
            self::assertActorCanView($actor, $target);
        }
    }

    /**
     * Who may flip the protection flag itself:
     * - on:  a system admin with an EXPLICIT permissions.manage
     *        grant only (including on his own account); a plain
     *        admin relying on the role default, a denied admin, and
     *        a non-admin can never protect himself or anyone else.
     *        The target must ALSO hold permissions.manage by
     *        explicit personal grant, or enabling is refused with
     *        a 422 (checked after the actor, so an unqualified
     *        caller still gets the same 403 and learns nothing).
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

            // The person being protected must hold إدارة الصلاحيات
            // by explicit personal grant. A validation error (422,
            // errors.is_protected) so the web form can show the
            // exact remedy next to the protection field.
            if (! app(PermissionService::class)->hasExplicitPermissionsManageGrant($target)) {
                throw ValidationException::withMessages([
                    'is_protected' => [__('errors.user_protect_target_requires_permissions_manage')],
                ]);
            }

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

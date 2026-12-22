<?php

namespace App\Features\Permissions\Presentation\Http\Controllers;

use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Permissions\Domain\PermissionCatalog;
use App\Features\Users\Application\Services\UserProtectionGuard;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PermissionController extends Controller
{
    /**
     * إدارة الصلاحيات itself. Routes require this permission
     * effectively held — an admin explicitly denied it is blocked at
     * the route like anyone else. The guards below stop every holder
     * from escalating by any route:
     * - only a full admin (admin role + permissions.manage not denied)
     *   may grant/revoke permissions.manage, and changing a user's
     *   explicit permissions.manage row at all
     *   requires an explicit holder (below), so a plain admin cannot
     *   mint the explicit grant that unlocks account protection;
     * - nobody may grant (or un-deny) a permission he does not
     *   effectively hold himself, so a denied permission cannot be
     *   handed to a puppet account either;
     * - no edit — own overrides, own job, own role defaults, or any
     *   other — may raise the actor's own effective permissions;
     *   the write is rolled back if it would. Denying himself more
     *   stays allowed.
     * There is no blanket admin-target restriction (Ahmed,
     * 2026-12-22): a permissions.manage holder may change a
     * non-protected admin's ordinary overrides like anyone else's;
     * only the permissions.manage row itself (above) and protected
     * accounts (UserProtectionGuard) stay restricted.
     */
    private const MANAGE_CODE = 'permissions.manage';

    public function __construct(private PermissionService $permissions) {}

    private function actorIsFullAdmin(Request $request): bool
    {
        return $this->permissions->isFullAdmin($request->user());
    }

    /**
     * @param  array<string, bool|null>  $overrides  the requested changes
     * @param  array<string, bool>  $current  the target's current overrides
     * @param  User|null  $targetUser  set for per-user overrides, null for job overrides
     */
    private function guardOverrides(Request $request, array $overrides, array $current, ?User $targetUser = null): void
    {
        abort_if(
            array_key_exists(self::MANAGE_CODE, $overrides) && ! $this->actorIsFullAdmin($request),
            403,
            __('errors.permissions_manage_admin_only'),
        );

        // The explicit permissions.manage row is the key to account
        // protection, so only an explicit holder may change another
        // user's row — grant it, deny it, or clear a deny. Without
        // this, a plain admin (effective everything by role default)
        // could grant it to himself or a puppet, or deny it to the
        // main admin, and walk around the explicit-grant rule.
        // Lowering his own row stays allowed (an owner may give the
        // grant up); raising it never is. No-op repeats stay allowed
        // so permission forms can echo the current value.
        if ($targetUser !== null && array_key_exists(self::MANAGE_CODE, $overrides)) {
            $requested = $overrides[self::MANAGE_CODE];
            $currentValue = $current[self::MANAGE_CODE] ?? null;

            if ($requested !== $currentValue) {
                $isSelf = (int) $request->user()?->id === (int) $targetUser->id;
                $lowersSelf = $isSelf && (
                    ($currentValue === true && $requested !== true)
                    || ($currentValue === null && $requested === false)
                );

                abort_unless(
                    $this->permissions->canUseUserProtection($request->user()) || $lowersSelf,
                    403,
                    __('errors.permissions_manage_admin_only'),
                );
            }
        }

        foreach ($overrides as $code => $granted) {
            // Granting a code, or clearing an explicit deny on it,
            // raises the target — only allowed for a code the actor
            // effectively holds himself. Setting a deny, clearing a
            // grant, and no-op repeats stay allowed.
            $raisesTarget = ($granted === true && ($current[$code] ?? null) !== true)
                || ($granted === null && ($current[$code] ?? null) === false);

            abort_if(
                $raisesTarget && ! $this->permissions->has($request->user(), $code),
                403,
                __('errors.permissions_grant_beyond_own'),
            );
        }
    }

    /**
     * Apply a permission write, rolling it back if it would raise
     * the actor's own effective permissions (self-grant through his
     * own overrides, his job, or his role defaults).
     */
    private function applyWithoutRaisingActor(Request $request, callable $write): void
    {
        $actor = $request->user();
        $before = $this->permissions->effectiveFor($actor);

        DB::transaction(function () use ($write, $actor, $before) {
            $write();

            $after = $this->permissions->effectiveFor($actor->fresh() ?? $actor);

            foreach ($after as $code => $granted) {
                abort_if(
                    $granted && ! ($before[$code] ?? false),
                    403,
                    __('errors.permissions_self_edit_forbidden'),
                );
            }
        });
    }

    /**
     * Catalog + role defaults, for the admin permissions UI.
     */
    public function index(): JsonResponse
    {
        $catalog = [];
        foreach (PermissionCatalog::all() as $code => $meta) {
            $catalog[] = [
                'code' => $code,
                'label_ar' => $meta['label'],
                'group' => $meta['group'],
            ];
        }

        return response()->json([
            'permissions' => $catalog,
            'role_defaults' => $this->permissions->roleDefaults(),
        ]);
    }

    public function showForUser(Request $request, User $user): JsonResponse
    {
        // A protected account's permissions detail is the owner's
        // alone (2026-12-22), like every other detail of his.
        UserProtectionGuard::assertActorCanView($request->user(), $user);

        return response()->json([
            'user_id' => $user->id,
            'role' => $user->role?->value,
            'job_id' => $this->permissions->jobIdFor($user),
            'effective' => $this->permissions->effectiveFor($user),
            'overrides' => $this->permissions->overridesFor($user),
            'job_overrides' => $this->permissions->jobOverridesFor($user),
        ]);
    }

    /**
     * A job title's explicit permission overrides. Jobs are not tied to
     * one role, so `effective` reports the job grant/deny per catalog
     * code, or null where the job sets nothing and each employee's
     * role default applies.
     */
    public function showForJob(Job $job): JsonResponse
    {
        $overrides = $this->permissions->overridesForJob($job);

        $effective = [];
        foreach (array_keys(PermissionCatalog::all()) as $code) {
            $effective[$code] = $overrides[$code] ?? null;
        }

        return response()->json([
            'job_id' => $job->id,
            'job_name' => $job->name,
            'permissions' => array_keys(PermissionCatalog::all()),
            'effective' => $effective,
            'overrides' => $overrides,
        ]);
    }

    /**
     * Body: {overrides: {code: true|false|null}} — null clears the
     * job override back to each employee's role default.
     */
    public function updateForJob(Request $request, Job $job): JsonResponse
    {
        $validated = $request->validate([
            'overrides' => ['required', 'array'],
            'overrides.*' => ['nullable', 'boolean'],
        ]);

        $this->guardOverrides($request, $validated['overrides'], $this->permissions->overridesForJob($job));

        // Job overrides change the effective permissions of every
        // holder of the job — never over a protected account by
        // someone other than its owner.
        abort_if(
            User::query()
                ->where('is_protected', true)
                ->where('id', '!=', $request->user()?->id)
                ->whereHas('employee', fn ($query) => $query->where('job_id', $job->id))
                ->exists(),
            403,
            __('errors.user_protected'),
        );

        $this->applyWithoutRaisingActor(
            $request,
            fn () => $this->permissions->setJobOverrides($job, $validated['overrides']),
        );

        return $this->showForJob($job);
    }

    /**
     * Body: {overrides: {code: true|false|null}} — null clears the
     * override back to the role default.
     */
    public function updateForUser(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'overrides' => ['required', 'array'],
            'overrides.*' => ['nullable', 'boolean'],
        ]);

        $this->guardOverrides($request, $validated['overrides'], $this->permissions->overridesFor($user), $user);

        // A protected account's permissions can only be changed by
        // its owner — not even by another admin.
        UserProtectionGuard::assertActorCanMutate($request->user(), $user);

        $this->applyWithoutRaisingActor(
            $request,
            fn () => $this->permissions->setOverrides($user, $validated['overrides']),
        );

        return $this->showForUser($request, $user);
    }

    /**
     * One role's default grants, for the role-permissions page.
     */
    public function showForRole(string $role): JsonResponse
    {
        $this->ensureEditableRole($role);

        return response()->json([
            'role' => $role,
            'permissions' => $this->permissions->roleDefaults()[$role] ?? [],
        ]);
    }

    /**
     * Body: {permissions: [code, ...]} — the role's complete new
     * default grant list; anything not listed becomes denied by
     * default. Admin is rejected: the admin default is everything
     * minus explicit per-user/per-job denies, so editable role
     * defaults for admins would be a lie.
     */
    public function updateForRole(Request $request, string $role): JsonResponse
    {
        $this->ensureEditableRole($role);

        $validated = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string'],
        ]);

        $currentDefaults = $this->permissions->roleDefaults()[$role] ?? [];

        // Adding or removing permissions.manage from a role's
        // defaults is granting/revoking إدارة الصلاحيات — full
        // admin only.
        abort_if(
            in_array(self::MANAGE_CODE, $currentDefaults, true)
                !== in_array(self::MANAGE_CODE, $validated['permissions'], true)
                && ! $this->actorIsFullAdmin($request),
            403,
            __('errors.permissions_manage_admin_only'),
        );

        // Nobody may add a default grant he does not hold himself.
        foreach (array_diff($validated['permissions'], $currentDefaults) as $addedCode) {
            abort_if(
                is_string($addedCode) && PermissionCatalog::exists($addedCode)
                    && ! $this->permissions->has($request->user(), $addedCode),
                403,
                __('errors.permissions_grant_beyond_own'),
            );
        }

        // Role defaults change the effective permissions of every
        // account with that role — never over a protected account
        // by someone other than its owner.
        abort_if(
            User::query()
                ->where('is_protected', true)
                ->where('id', '!=', $request->user()?->id)
                ->where('role', $role)
                ->exists(),
            403,
            __('errors.user_protected'),
        );

        $this->applyWithoutRaisingActor(
            $request,
            fn () => $this->permissions->setRoleDefaults($role, $validated['permissions']),
        );

        return $this->showForRole($role);
    }

    private function ensureEditableRole(string $role): void
    {
        abort_unless(array_key_exists($role, PermissionCatalog::roleDefaults()), 404);
    }

    /**
     * The caller's own effective permissions, so frontends can hide
     * UI the user cannot use.
     */
    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'role' => $user->role?->value,
            'permissions' => $this->permissions->effectiveFor($user),
            // Account protection needs more than the effective
            // permissions.manage above: a system admin with an
            // explicit personal grant. Frontends show the protection
            // control only when this is true.
            'can_manage_user_protection' => $this->permissions->canUseUserProtection($user),
        ]);
    }
}

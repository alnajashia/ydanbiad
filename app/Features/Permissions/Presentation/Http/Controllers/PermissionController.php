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

class PermissionController extends Controller
{
    /**
     * إدارة الصلاحيات itself. Routes require this permission (admin
     * bypasses); the guards below stop a non-admin holder from
     * escalating: he cannot grant/revoke permissions.manage (that is
     * the admin's call), cannot edit his own overrides, his own
     * job's overrides, or his own role's defaults (each would let
     * him grant himself everything), and cannot touch an admin.
     */
    private const MANAGE_CODE = 'permissions.manage';

    public function __construct(private PermissionService $permissions) {}

    private function actorIsAdmin(Request $request): bool
    {
        return $request->user()?->role?->value === 'admin';
    }

    /**
     * @param  array<string, bool|null>  $overrides
     */
    private function guardOverrides(Request $request, array $overrides): void
    {
        if ($this->actorIsAdmin($request)) {
            return;
        }

        abort_if(
            array_key_exists(self::MANAGE_CODE, $overrides),
            403,
            __('errors.permissions_manage_admin_only'),
        );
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

    public function showForUser(User $user): JsonResponse
    {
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

        $this->guardOverrides($request, $validated['overrides']);

        abort_if(
            ! $this->actorIsAdmin($request)
                && $this->permissions->jobIdFor($request->user()) === $job->id,
            403,
            __('errors.permissions_self_edit_forbidden'),
        );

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

        $this->permissions->setJobOverrides($job, $validated['overrides']);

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

        $this->guardOverrides($request, $validated['overrides']);

        if (! $this->actorIsAdmin($request)) {
            abort_if(
                $user->role?->value === 'admin',
                403,
                __('errors.permissions_admin_target'),
            );
            abort_if(
                $request->user()?->id === $user->id,
                403,
                __('errors.permissions_self_edit_forbidden'),
            );
        }

        // A protected account's permissions can only be changed by
        // its owner — not even by another admin.
        UserProtectionGuard::assertActorCanMutate($request->user(), $user);

        $this->permissions->setOverrides($user, $validated['overrides']);

        return $this->showForUser($user);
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
     * default. Admin is rejected: admins bypass every check, so
     * editable defaults for them would be a lie.
     */
    public function updateForRole(Request $request, string $role): JsonResponse
    {
        $this->ensureEditableRole($role);

        $validated = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string'],
        ]);

        if (! $this->actorIsAdmin($request)) {
            abort_if(
                $request->user()?->role?->value === $role,
                403,
                __('errors.permissions_self_edit_forbidden'),
            );

            // Adding or removing permissions.manage from a role's
            // defaults is granting/revoking إدارة الصلاحيات — admin only.
            $currentlyGranted = in_array(
                self::MANAGE_CODE,
                $this->permissions->roleDefaults()[$role] ?? [],
                true,
            );
            $willBeGranted = in_array(self::MANAGE_CODE, $validated['permissions'], true);

            abort_if(
                $currentlyGranted !== $willBeGranted,
                403,
                __('errors.permissions_manage_admin_only'),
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

        $this->permissions->setRoleDefaults($role, $validated['permissions']);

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
        ]);
    }
}

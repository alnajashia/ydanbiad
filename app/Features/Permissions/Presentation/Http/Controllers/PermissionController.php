<?php

namespace App\Features\Permissions\Presentation\Http\Controllers;

use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Permissions\Domain\PermissionCatalog;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PermissionController extends Controller
{
    public function __construct(private PermissionService $permissions) {}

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

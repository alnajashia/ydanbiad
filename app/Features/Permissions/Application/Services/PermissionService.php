<?php

namespace App\Features\Permissions\Application\Services;

use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Permissions\Domain\PermissionCatalog;
use App\Features\Permissions\Infrastructure\Persistence\Models\JobPermission;
use App\Features\Permissions\Infrastructure\Persistence\Models\UserPermission;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Effective permission = per-user override ?? job grant/deny (via the
 * employee's job title) ?? role default.
 *
 * An admin's role default is "everything", but an EXPLICIT deny always
 * wins over that default: if the main admin withholds إدارة الإعدادات
 * or إدارة الصلاحيات from another admin (per-user override, or a deny
 * on that admin's job), the denied admin is blocked exactly like any
 * other user. There is no admin bypass around an explicit deny —
 * has()/effectiveFor() are the single server-side authority and every
 * route, controller guard and frontend menu reads from them.
 *
 * Results are cached per-request in memory and in Laravel's Cache store
 * (5 minutes, version-keyed) so protected routes don't hit the database
 * up to 4 times on every API call.
 */
class PermissionService
{
    private const CACHE_TTL_SECONDS = 300;

    private const VERSION_KEY = 'permissions:cache_version';

    /** @var array<int, array{version: int, effective: array<string, bool>}> */
    private array $requestEffectiveCache = [];

    /**
     * Explicit-grant answers, keyed "version:user:code" — static so
     * serializing a page of users checks the caller once, not once
     * per row. Permission writes bump the version, which orphans
     * every memoized answer.
     *
     * @var array<string, bool>
     */
    private static array $explicitGrantMemo = [];

    public function has(?User $user, string $code): bool
    {
        if ($user === null) {
            return false;
        }

        $effective = $this->effectiveFor($user);

        return (bool) ($effective[$code] ?? false);
    }

    /**
     * A "full" admin: admin role AND إدارة الصلاحيات effectively his
     * (not explicitly denied). Only a full admin may create or promote
     * an admin or grant إدارة الصلاحيات. Editing, activating,
     * suspending or deleting a non-protected admin needs only the
     * matching users.* permission (Ahmed, 2026-12-22) — there is no
     * blanket admin-target restriction. A denied admin keeps only
     * the permissions that were not withheld from him.
     */
    public function isFullAdmin(?User $user): bool
    {
        return $user !== null
            && $user->role?->value === 'admin'
            && $this->has($user, 'permissions.manage');
    }

    /**
     * An EXPLICIT per-user grant row (منح صريح) for $code — not the
     * admin default, not a job grant, not a role default. This is
     * the difference between an admin who merely inherits everything
     * from his role and an admin the main admin personally granted
     * the permission to.
     */
    public function hasExplicitGrant(?User $user, string $code): bool
    {
        if ($user === null) {
            return false;
        }

        $version = (int) Cache::get(self::VERSION_KEY, 1);
        $memoKey = "{$version}:{$user->id}:{$code}";

        if (! app()->environment('testing') && array_key_exists($memoKey, self::$explicitGrantMemo)) {
            return self::$explicitGrantMemo[$memoKey];
        }

        $granted = DB::table('user_permissions')
            ->where('user_id', $user->id)
            ->where('permission_code', $code)
            ->where('granted', true)
            ->exists();

        if (! app()->environment('testing')) {
            self::$explicitGrantMemo[$memoKey] = $granted;
        }

        return $granted;
    }

    /**
     * Who may use account protection at all (Ahmed, 2026-12-22):
     * a system admin who was EXPLICITLY granted إدارة الصلاحيات
     * (permissions.manage) personally. The admin role's effective
     * "everything" default is NOT enough — a newly created admin
     * cannot protect himself or anyone and cannot stop protection
     * until an explicit holder grants him permissions.manage by
     * name. (The only wider visibility is the is_protected flag in
     * the users/employees lists so the UI can hide every action,
     * details included; the detail endpoints refuse non-owners
     * server-side, and operating protection stays explicit-grant
     * only.) An explicit
     * deny removes the grant row's effect entirely (deny wins): a
     * denied admin has no explicit grant and is blocked like anyone
     * else. A non-admin holder of permissions.manage is also not
     * enough — protection belongs to system admins only.
     */
    public function canUseUserProtection(?User $user): bool
    {
        return $user !== null
            && $user->role?->value === 'admin'
            && $this->hasExplicitGrant($user, 'permissions.manage')
            && $this->has($user, 'permissions.manage');
    }

    /**
     * Whether this account itself was EXPLICITLY granted
     * إدارة الصلاحيات personally (منح صريح) and still effectively
     * holds it — the precondition for an account to be protected at
     * all (Ahmed, 2026-12-22). The admin role's "everything"
     * default, a job grant, and a role grant are all NOT enough:
     * only the per-user grant row counts, and an explicit deny
     * (granted = false) refuses. An unsaved account (born-protected
     * creation) can never hold the grant yet, so it always fails —
     * create it unprotected, grant إدارة الصلاحيات, then protect.
     * Unlike canUseUserProtection() this does not require the admin
     * role: it answers "may this person be protected", not "may
     * this person operate protection".
     */
    public function hasExplicitPermissionsManageGrant(?User $user): bool
    {
        return $user !== null
            && $user->exists
            && $this->hasExplicitGrant($user, 'permissions.manage')
            && $this->has($user, 'permissions.manage');
    }

    /**
     * @return array<string, bool> every catalog code => effective grant
     */
    public function effectiveFor(User $user): array
    {
        $codes = array_keys(PermissionCatalog::all());

        $version = (int) Cache::get(self::VERSION_KEY, 1);

        // Version-checked, not just per-instance: a long-lived
        // instance (or a second instance in the same process) must
        // never answer with a set computed before a deny was written.
        if (($this->requestEffectiveCache[$user->id]['version'] ?? null) === $version) {
            return $this->requestEffectiveCache[$user->id]['effective'];
        }
        // The job id is part of the key: moving an employee to another
        // job changes his job overrides, and a cached set from the old
        // job must never answer for the new one. Permission writes
        // bump the version, so a deny applies on the very next request
        // even with a token issued before the deny.
        $cacheKey = "permissions:v{$version}:user:{$user->id}:role:".($user->role?->value ?? 'none')
            .':job:'.($this->jobIdFor($user) ?? 'none');

        $resolve = function () use ($user, $codes): array {
            $roleGrants = array_flip(
                DB::table('role_permissions')
                    ->where('role', $user->role?->value)
                    ->pluck('permission_code')
                    ->all()
            );

            $overrides = UserPermission::query()
                ->where('user_id', $user->id)
                ->pluck('granted', 'permission_code');

            $jobOverrides = $this->jobOverridesFor($user);

            $resolved = [];
            foreach ($codes as $code) {
                if ($overrides->has($code)) {
                    $resolved[$code] = (bool) $overrides[$code];
                } elseif (array_key_exists($code, $jobOverrides)) {
                    $resolved[$code] = (bool) $jobOverrides[$code];
                } elseif ($user->role?->value === 'admin') {
                    // Admin default: everything — reached only when no
                    // explicit per-user or per-job deny exists above.
                    $resolved[$code] = true;
                } else {
                    $resolved[$code] = isset($roleGrants[$code]);
                }
            }

            return $resolved;
        };

        $effective = app()->environment('testing')
            ? $resolve()
            : Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, $resolve);

        $this->requestEffectiveCache[$user->id] = ['version' => $version, 'effective' => $effective];

        return $effective;
    }

    /**
     * Default grants per role as stored in the database — the single
     * source of truth the admin role-permissions page edits. Roles
     * with no grants still appear with an empty list; admin is absent
     * because the admin default is everything (minus explicit denies,
     * which live in the per-user / per-job overrides, not here).
     *
     * @return array<string, list<string>>
     */
    public function roleDefaults(): array
    {
        $defaults = [];
        foreach (array_keys(PermissionCatalog::roleDefaults()) as $role) {
            $defaults[$role] = [];
        }

        foreach (DB::table('role_permissions')->orderBy('permission_code')->get() as $row) {
            if (isset($defaults[$row->role]) && PermissionCatalog::exists($row->permission_code)) {
                $defaults[$row->role][] = $row->permission_code;
            }
        }

        return $defaults;
    }

    /**
     * Replace one role's default grants with exactly $codes.
     * Per-employee and per-job overrides are untouched and still win
     * over these defaults.
     *
     * @param  list<string>  $codes
     */
    public function setRoleDefaults(string $role, array $codes): void
    {
        $codes = array_values(array_unique(array_filter(
            $codes,
            fn ($code) => is_string($code) && PermissionCatalog::exists($code),
        )));

        DB::transaction(function () use ($role, $codes) {
            DB::table('role_permissions')->where('role', $role)->delete();

            if ($codes !== []) {
                DB::table('role_permissions')->insertOrIgnore(array_map(fn ($code) => [
                    'role' => $role,
                    'permission_code' => $code,
                ], $codes));
            }
        });

        $this->bumpCacheVersion();
    }

    /**
     * The job title held by the user's employee profile, if any.
     */
    public function jobIdFor(User $user): ?int
    {
        if ($user->relationLoaded('employee')) {
            return $user->employee?->job_id !== null ? (int) $user->employee->job_id : null;
        }

        $jobId = $user->employee()->value('job_id');

        return $jobId === null ? null : (int) $jobId;
    }

    /**
     * @return array<string, bool> the explicit overrides of the user's job
     */
    public function jobOverridesFor(User $user): array
    {
        $jobId = $this->jobIdFor($user);

        if ($jobId === null) {
            return [];
        }

        return JobPermission::query()
            ->where('job_id', $jobId)
            ->pluck('granted', 'permission_code')
            ->map(fn ($granted) => (bool) $granted)
            ->all();
    }

    /**
     * @return array<string, bool> only the explicit overrides of a job
     */
    public function overridesForJob(Job $job): array
    {
        return JobPermission::query()
            ->where('job_id', $job->id)
            ->pluck('granted', 'permission_code')
            ->map(fn ($granted) => (bool) $granted)
            ->all();
    }

    /**
     * @param  array<string, bool|null>  $overrides  null removes the override
     */
    public function setJobOverrides(Job $job, array $overrides): void
    {
        $this->writeOverrides('job_permissions', 'job_id', $job->id, $overrides);
    }

    /**
     * @return array<string, bool> only the explicit overrides
     */
    public function overridesFor(User $user): array
    {
        return UserPermission::query()
            ->where('user_id', $user->id)
            ->pluck('granted', 'permission_code')
            ->map(fn ($granted) => (bool) $granted)
            ->all();
    }

    /**
     * @param  array<string, bool|null>  $overrides  null removes the override
     */
    public function setOverrides(User $user, array $overrides): void
    {
        $this->writeOverrides('user_permissions', 'user_id', $user->id, $overrides);
    }

    /**
     * Persist grant/deny overrides; null removes the override.
     *
     * Written with a table upsert on the composite primary key, not
     * Eloquent updateOrCreate: these tables have no id column, and
     * Eloquent's insert on PostgreSQL asks for RETURNING "id", which
     * made every grant/deny save fail with a 500 in production while
     * SQLite tests passed. The whole batch is one transaction so a
     * failure never leaves half the permissions saved.
     *
     * @param  array<string, bool|null>  $overrides
     */
    private function writeOverrides(string $table, string $ownerColumn, int $ownerId, array $overrides): void
    {
        DB::transaction(function () use ($table, $ownerColumn, $ownerId, $overrides) {
            $now = now();

            foreach ($overrides as $code => $granted) {
                if (! PermissionCatalog::exists($code)) {
                    continue;
                }

                if ($granted === null) {
                    DB::table($table)
                        ->where($ownerColumn, $ownerId)
                        ->where('permission_code', $code)
                        ->delete();
                } else {
                    DB::table($table)->upsert(
                        [[
                            $ownerColumn => $ownerId,
                            'permission_code' => $code,
                            'granted' => $granted,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]],
                        [$ownerColumn, 'permission_code'],
                        ['granted', 'updated_at'],
                    );
                }
            }
        });

        $this->bumpCacheVersion();
    }

    private function bumpCacheVersion(): void
    {
        $this->requestEffectiveCache = [];
        self::$explicitGrantMemo = [];
        $current = (int) Cache::get(self::VERSION_KEY, 1);
        Cache::forever(self::VERSION_KEY, $current + 1);
    }
}

<?php

use App\Features\Permissions\Domain\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two changes (Ahmed, 2026-12-21):
 *
 * 1. Split activation from editing: users.edit used to cover both
 *    editing a user and activating/suspending him. Activation is now
 *    its own permission, users.activate. Backward compatibility:
 *    everyone who held the old combined permission keeps exactly the
 *    access they had — a role default, per-user override, or per-job
 *    override of users.edit is mirrored into users.activate with the
 *    same grant/deny value, so an explicit deny of editing also
 *    denies activation until an admin separates them deliberately.
 *
 * 2. Protected accounts: users.is_protected. While it is on, no
 *    other user — not even another admin — can edit, activate,
 *    suspend, delete, re-permission, or reset the password of that
 *    account; only the account owner himself can modify it or turn
 *    the protection off (see UserProtectionGuard). There is
 *    deliberately NO grantable "users.protect" permission: only the
 *    admin role may turn protection on, and only the owner may turn
 *    it off, so protection can never become an escalation path.
 *
 * Idempotent: safe on fresh installs (where the permissions-table
 * migration already seeded the new catalog row) and on databases
 * seeded before this code existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'is_protected')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_protected')->default(false);
            });
        }

        if (! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();

        $meta = PermissionCatalog::all()['users.activate'];
        DB::table('permissions')->insertOrIgnore([
            'code' => 'users.activate',
            'label_ar' => $meta['label'],
            'group_name' => $meta['group'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // users.edit no longer includes activation; its label says so.
        $edit = PermissionCatalog::all()['users.edit'];
        DB::table('permissions')
            ->where('code', 'users.edit')
            ->update([
                'label_ar' => $edit['label'],
                'group_name' => $edit['group'],
                'updated_at' => $now,
            ]);

        // Mirror the old combined grant into the new permission.
        if (Schema::hasTable('role_permissions')) {
            $rows = DB::table('role_permissions')
                ->where('permission_code', 'users.edit')
                ->pluck('role')
                ->map(fn ($role) => [
                    'role' => $role,
                    'permission_code' => 'users.activate',
                ])
                ->all();

            if ($rows !== []) {
                DB::table('role_permissions')->insertOrIgnore($rows);
            }
        }

        foreach (['user_permissions' => 'user_id', 'job_permissions' => 'job_id'] as $table => $ownerColumn) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $rows = DB::table($table)
                ->where('permission_code', 'users.edit')
                ->get([$ownerColumn, 'granted'])
                ->map(fn ($row) => [
                    $ownerColumn => $row->{$ownerColumn},
                    'permission_code' => 'users.activate',
                    'granted' => (bool) $row->granted,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->all();

            if ($rows !== []) {
                DB::table($table)->insertOrIgnore($rows);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            // FK cascade removes any role/user/job rows for the code.
            DB::table('permissions')->where('code', 'users.activate')->delete();
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'is_protected')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('is_protected');
            });
        }
    }
};

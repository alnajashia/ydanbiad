<?php

use App\Features\Permissions\Domain\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Account protection now requires an EXPLICIT permissions.manage
 * grant (منح صريح, Ahmed 2026-12-22): a system admin who merely
 * inherits إدارة الصلاحيات from the admin role default can no
 * longer protect accounts, stop protection, or even see the
 * is_protected field.
 *
 * So that the current admins — above all the main admin — keep the
 * protection they already had, every existing admin who was not
 * explicitly denied permissions.manage receives the explicit
 * per-user grant here. An admin with an explicit per-user deny, or
 * a deny on his job, is skipped: deny wins, and this migration must
 * never resurrect a permission the main admin withheld. Admins
 * created after this migration start without the grant and receive
 * it only when an explicit holder grants it by name.
 *
 * Idempotent: admins who already hold the explicit grant keep
 * exactly one row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('user_permissions')) {
            return;
        }

        $now = now();

        if (Schema::hasTable('permissions')) {
            $meta = PermissionCatalog::all()['permissions.manage'];
            DB::table('permissions')->insertOrIgnore([
                'code' => 'permissions.manage',
                'label_ar' => $meta['label'],
                'group_name' => $meta['group'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $admins = DB::table('users')
            ->where('role', 'admin')
            ->when(
                Schema::hasColumn('users', 'deleted_at'),
                fn ($query) => $query->whereNull('deleted_at'),
            )
            ->pluck('id');

        foreach ($admins as $adminId) {
            $existing = DB::table('user_permissions')
                ->where('user_id', $adminId)
                ->where('permission_code', 'permissions.manage')
                ->value('granted');

            // Already explicit (grant or deny): leave it exactly as
            // it is. A deny must never be overwritten by a grant.
            if ($existing !== null) {
                continue;
            }

            // A deny on the admin's job is also an explicit deny.
            if (Schema::hasTable('employees') && Schema::hasTable('job_permissions')) {
                $jobId = DB::table('employees')->where('user_id', $adminId)->value('job_id');

                if ($jobId !== null && DB::table('job_permissions')
                    ->where('job_id', $jobId)
                    ->where('permission_code', 'permissions.manage')
                    ->where('granted', false)
                    ->exists()) {
                    continue;
                }
            }

            DB::table('user_permissions')->insertOrIgnore([
                'user_id' => $adminId,
                'permission_code' => 'permissions.manage',
                'granted' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Deliberately a no-op: the explicit grants written here are
        // indistinguishable from grants an admin later gave by name,
        // and revoking them on rollback could lock the main admin
        // out of account protection. Revoke per user through the
        // permissions API instead.
    }
};

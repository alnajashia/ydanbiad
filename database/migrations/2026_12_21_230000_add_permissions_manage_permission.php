<?php

use App\Features\Permissions\Domain\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * إدارة الصلاحيات (permissions.manage): the dedicated permission for
 * viewing/editing role defaults and per-employee / per-job overrides.
 * It replaces settings.manage on those endpoints. Granted to NO role
 * by default — the admin grants it to a specific employee (per-user
 * override) or withholds it; admins bypass every check. This only
 * inserts the catalog row on databases seeded before the code
 * existed (user/job/role permission rows reference it by FK);
 * fresh installs get it from the catalog seeder. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $meta = PermissionCatalog::all()['permissions.manage'];
        $now = now();

        DB::table('permissions')->insertOrIgnore([
            'code' => 'permissions.manage',
            'label_ar' => $meta['label'],
            'group_name' => $meta['group'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // settings.manage no longer covers permission management;
        // its label now says settings only.
        $settings = PermissionCatalog::all()['settings.manage'];
        DB::table('permissions')
            ->where('code', 'settings.manage')
            ->update([
                'label_ar' => $settings['label'],
                'group_name' => $settings['group'],
                'updated_at' => $now,
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        // FK cascade removes any role/user/job rows for the code.
        DB::table('permissions')->where('code', 'permissions.manage')->delete();
    }
};

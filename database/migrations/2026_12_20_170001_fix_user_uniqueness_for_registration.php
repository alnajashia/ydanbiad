<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registration fixes (Ahmed, 2026-12-20):
 *  - full_name is NOT unique: two people may share a name.
 *  - phone / identity_number are unique only among non-deleted
 *    users, so a deleted account no longer blocks re-registration
 *    with the same phone or identity number.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        foreach (['users_full_name_unique', 'users_phone_unique', 'users_identity_number_unique'] as $index) {
            $this->dropIndex($driver, $index);
        }

        foreach (['phone', 'identity_number'] as $column) {
            $index = "users_{$column}_active_unique";
            if ($driver === 'pgsql' || $driver === 'sqlite') {
                DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS {$index} ON users ({$column}) WHERE deleted_at IS NULL");
            } elseif ($driver === 'mysql') {
                // MySQL has no partial indexes; keep a plain unique index.
                DB::statement("ALTER TABLE users ADD UNIQUE INDEX {$index} ({$column})");
            }
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        foreach (['users_phone_active_unique', 'users_identity_number_active_unique'] as $index) {
            $this->dropIndex($driver, $index);
        }

        Schema::table('users', function ($table) {
            $table->unique('full_name');
            $table->unique('phone');
            $table->unique('identity_number');
        });
    }

    private function dropIndex(string $driver, string $index): void
    {
        if ($driver === 'pgsql') {
            // On PostgreSQL Laravel creates unique() as a CONSTRAINT
            // backed by an index, and DROP INDEX on it fails with
            // "cannot drop index ... because constraint ... requires
            // it" — which aborted migrate (and therefore the whole
            // container boot on CranL, since the entrypoint runs
            // migrate before nginx). Drop the constraint first,
            // then any plain index left behind.
            DB::statement("ALTER TABLE users DROP CONSTRAINT IF EXISTS {$index}");
            DB::statement("DROP INDEX IF EXISTS {$index}");
        } elseif ($driver === 'sqlite') {
            DB::statement("DROP INDEX IF EXISTS {$index}");
        } elseif ($driver === 'mysql') {
            $exists = DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
                ['users', $index],
            );
            if ((int) ($exists->c ?? 0) > 0) {
                DB::statement("ALTER TABLE users DROP INDEX {$index}");
            }
        }
    }
};

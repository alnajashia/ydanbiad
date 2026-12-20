<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * SQLite table rebuilds below toggle PRAGMA foreign_keys, which is a
     * no-op inside a transaction. Every step here is idempotent, so a
     * re-run after a partial failure is safe.
     */
    public $withinTransaction = false;

    /**
     * DB-003 (P1) + DB-004 (P1) audit remainder:
     *
     * - Soft deletes for users, customers and shipments, so deleting an
     *   account/profile/shipment no longer destroys the row (and its
     *   history) outright.
     * - shipments.customer_id and customers.user_id foreign keys change
     *   from ON DELETE CASCADE to ON DELETE RESTRICT: a customer with
     *   shipments (or a user with a customer profile) can no longer be
     *   hard-deleted out from under those rows.
     * - trips.otp_code stores only a Hash::make() hash: the column is
     *   widened to 255 and any existing plain-text codes are hashed in
     *   place, so in-flight trips keep verifying with the same code.
     * - shipping_prices.price_per_kg becomes NOT NULL; legacy NULL rows
     *   are backfilled with 500, the same default the pricing service
     *   and the 2026_12_12 migration already use for a missing rate.
     */
    public function up(): void
    {
        foreach (['users', 'customers', 'shipments'] as $table) {
            if (! Schema::hasColumn($table, 'deleted_at')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->softDeletes();
                });
            }
        }

        $this->replaceForeignKeyOnDelete('shipments', 'customer_id', 'customers', 'restrict');
        $this->replaceForeignKeyOnDelete('customers', 'user_id', 'users', 'restrict');

        Schema::table('trips', function (Blueprint $table): void {
            $table->string('otp_code', 255)->nullable()->change();
        });

        DB::table('trips')
            ->whereNotNull('otp_code')
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    if (! Hash::isHashed($row->otp_code)) {
                        DB::table('trips')
                            ->where('id', $row->id)
                            ->update(['otp_code' => Hash::make($row->otp_code)]);
                    }
                }
            });

        DB::table('shipping_prices')
            ->whereNull('price_per_kg')
            ->update(['price_per_kg' => 500]);

        Schema::table('shipping_prices', function (Blueprint $table): void {
            $table->decimal('price_per_kg', 10, 2)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('shipping_prices', function (Blueprint $table): void {
            $table->decimal('price_per_kg', 10, 2)->nullable()->change();
        });

        // OTP hashes cannot be reversed to the plain code; clear them
        // before narrowing the column back to its original width.
        DB::table('trips')->update(['otp_code' => null]);

        Schema::table('trips', function (Blueprint $table): void {
            $table->string('otp_code', 16)->nullable()->change();
        });

        $this->replaceForeignKeyOnDelete('shipments', 'customer_id', 'customers', 'cascade');
        $this->replaceForeignKeyOnDelete('customers', 'user_id', 'users', 'cascade');

        foreach (['users', 'customers', 'shipments'] as $table) {
            if (Schema::hasColumn($table, 'deleted_at')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->dropSoftDeletes();
                });
            }
        }
    }

    private function replaceForeignKeyOnDelete(
        string $table,
        string $column,
        string $referencedTable,
        string $onDelete,
    ): void {
        if (DB::getDriverName() === 'sqlite') {
            $this->rebuildSqliteTableWithOnDelete($table, $column, $referencedTable, $onDelete);

            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column): void {
            $blueprint->dropForeign([$column]);
        });

        Schema::table($table, function (Blueprint $blueprint) use ($column, $referencedTable, $onDelete): void {
            $foreign = $blueprint->foreign($column)->references('id')->on($referencedTable);

            if ($onDelete === 'restrict') {
                $foreign->restrictOnDelete();
            } else {
                $foreign->cascadeOnDelete();
            }
        });
    }

    /**
     * SQLite cannot alter a foreign key in place, so rebuild the table
     * from its own CREATE TABLE statement with only the ON DELETE action
     * of the target foreign key changed, then recreate its indexes and
     * triggers. Column order and every other constraint are preserved
     * verbatim because the original DDL is reused.
     */
    private function rebuildSqliteTableWithOnDelete(
        string $table,
        string $column,
        string $referencedTable,
        string $onDelete,
    ): void {
        $row = DB::selectOne(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$table],
        );

        if ($row === null || $row->sql === null) {
            throw new RuntimeException("Cannot rebuild missing SQLite table [{$table}].");
        }

        $pattern = '/(foreign\s+key\s*\(\s*"?'.preg_quote($column, '/').'"?\s*\)'
            .'\s*references\s+"?'.preg_quote($referencedTable, '/').'"?\s*\(\s*"?id"?\s*\)'
            .'\s+on\s+delete\s+)(cascade|restrict|set\s+null|set\s+default|no\s+action)/i';

        $rebuiltSql = preg_replace($pattern, '${1}'.$onDelete, $row->sql, 1, $replacements);

        if ($rebuiltSql === null || $replacements !== 1) {
            throw new RuntimeException(
                "Foreign key [{$table}.{$column}] not found in SQLite DDL; refusing to guess.",
            );
        }

        $newTable = $table.'_audit_rebuild';
        $rebuiltSql = preg_replace(
            '/^CREATE TABLE\s+"?'.preg_quote($table, '/').'"?/i',
            'CREATE TABLE "'.$newTable.'"',
            $rebuiltSql,
            1,
        );

        $indexes = DB::select(
            "SELECT sql FROM sqlite_master WHERE tbl_name = ? AND type IN ('index', 'trigger') AND sql IS NOT NULL",
            [$table],
        );

        DB::statement('PRAGMA foreign_keys = OFF');

        try {
            DB::statement('DROP TABLE IF EXISTS "'.$newTable.'"');
            DB::statement($rebuiltSql);
            DB::statement('INSERT INTO "'.$newTable.'" SELECT * FROM "'.$table.'"');
            DB::statement('DROP TABLE "'.$table.'"');
            DB::statement('ALTER TABLE "'.$newTable.'" RENAME TO "'.$table.'"');

            foreach ($indexes as $index) {
                DB::statement($index->sql);
            }
        } finally {
            DB::statement('PRAGMA foreign_keys = ON');
        }
    }
};

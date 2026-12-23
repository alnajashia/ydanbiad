<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ahmed (2026-12-23): «اضف القفل على قاعدة البيانات بحيث انها
 * تسمح فرع واحد فقط في المديرية» — one branch per district,
 * enforced by the database itself, not only by validation. He
 * confirmed he never added two branches in one district, so the
 * index can be created on existing data.
 *
 * Branches have NO soft delete, so a plain unique index is exact:
 * deleting a branch frees its district for a new one. Multiple
 * NULL district_id rows remain allowed by both PostgreSQL and
 * SQLite — that is deliberate for now: district is mandatory in
 * validation from today, but production may still hold legacy
 * branches with no district, and forcing NOT NULL here would
 * fail the deploy until each is assigned one by hand. city_id is
 * already NOT NULL since the table was created. Add NOT NULL on
 * district_id in a later migration once production is confirmed
 * to hold no district-less branch.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('branches') || ! Schema::hasColumn('branches', 'district_id')) {
            return;
        }

        Schema::table('branches', function (Blueprint $table): void {
            $table->unique('district_id', 'branches_district_id_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('branches')) {
            return;
        }

        Schema::table('branches', function (Blueprint $table): void {
            $table->dropUnique('branches_district_id_unique');
        });
    }
};

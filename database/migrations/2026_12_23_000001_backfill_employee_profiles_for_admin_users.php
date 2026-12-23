<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ahmed (2026-12-23): «دار حسابات النظام في واجهة الموظفين باعتبار
 * ان مدير النظام يعتبر احد الموظفين» — every existing system admin
 * account without an employee record gets one with the «مدير نظام»
 * job and branch_id = null (an admin needs no branch to log in).
 * Idempotent; creates records only — it never touches customers,
 * existing employee records, or a protected admin's own data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('employees') || ! Schema::hasTable('jobs')) {
            return;
        }

        $orphanAdmins = DB::table('users')
            ->select(['id'])
            ->where('role', 'admin')
            ->whereNull('deleted_at')
            ->whereNotExists(function ($q): void {
                $q->select(DB::raw(1))
                    ->from('employees')
                    ->whereColumn('employees.user_id', 'users.id');
            })
            ->get();

        if ($orphanAdmins->isEmpty()) {
            return;
        }

        // Reuse the existing «مدير نظام» job (spelling variants
        // included) instead of creating a duplicate; created lazily
        // only when an orphan admin actually exists.
        $normalize = static fn (?string $name): string => str_replace(
            ['أ', 'إ', 'آ', 'ة', 'ى'],
            ['ا', 'ا', 'ا', 'ه', 'ي'],
            preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', trim((string) $name)) ?? '',
        );

        $now = now();
        $jobId = DB::table('jobs')->get(['id', 'name'])
            ->first(fn ($job): bool => $normalize($job->name) === $normalize('مدير نظام'))
            ?->id;

        if ($jobId === null) {
            $jobId = DB::table('jobs')->insertGetId([
                'name' => 'مدير نظام',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ($orphanAdmins as $admin) {
            DB::table('employees')->insert([
                'user_id' => $admin->id,
                'job_id' => (int) $jobId,
                'branch_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Non-destructive data backfill; intentionally no-op on rollback.
    }
};

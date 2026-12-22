<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('employees') || ! Schema::hasTable('jobs')) {
            return;
        }

        $roleToJob = [
            'branch_manager' => 'مدير فرع',
            'warehouse_keeper' => 'أمين مخزن',
            'courier' => 'موصل',
            'driver' => 'سائق',
            'employee' => 'موظف',
        ];

        // Reuse the existing job that means the role («موصّل» is
        // «موصل») instead of creating a spelling-variant duplicate.
        $normalize = static fn (?string $name): string => str_replace(
            ['أ', 'إ', 'آ', 'ة', 'ى'],
            ['ا', 'ا', 'ا', 'ه', 'ي'],
            preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', trim((string) $name)) ?? '',
        );
        $acceptedNames = [
            'branch_manager' => ['مدير فرع'],
            'warehouse_keeper' => ['امين مخزن'],
            'courier' => ['موصل', 'مندوب توصيل', 'مندوب'],
            'driver' => ['سائق'],
            'employee' => ['موظف'],
        ];

        $now = now();

        $staffUsers = DB::table('users')
            ->select(['id', 'role'])
            ->whereIn('role', array_keys($roleToJob))
            ->whereNull('deleted_at')
            ->whereNotExists(function ($q): void {
                $q->select(DB::raw(1))
                    ->from('employees')
                    ->whereColumn('employees.user_id', 'users.id');
            })
            ->get();

        // Jobs are created lazily, only for a role that actually has
        // an orphan account — a fresh database gains no new jobs.
        $jobIds = [];
        foreach ($staffUsers->pluck('role')->unique() as $role) {
            $jobName = $roleToJob[$role];
            $id = DB::table('jobs')->get(['id', 'name'])
                ->first(fn ($job): bool => in_array($normalize($job->name), $acceptedNames[$role], true))
                ?->id;
            if ($id === null) {
                $id = DB::table('jobs')->insertGetId([
                    'name' => $jobName,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $jobIds[$role] = (int) $id;
        }

        foreach ($staffUsers as $u) {
            $jobId = $jobIds[$u->role] ?? null;
            if ($jobId === null) {
                continue;
            }
            DB::table('employees')->insert([
                'user_id' => $u->id,
                'job_id' => $jobId,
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

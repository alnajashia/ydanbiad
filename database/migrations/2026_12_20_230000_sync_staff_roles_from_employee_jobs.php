<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One source of truth for staff kind: the employee's job decides
     * the account role.
     *
     * Employee creation used to map only «مدير فرع»/«أمين مخزن» to a
     * role, so a «موصل» (or «سائق») added from the employees page got
     * the plain employee role and never appeared in the courier
     * assignment roster. Heal every existing staff account from its
     * job so those people become assignable (and can use their
     * courier/driver app) without being re-created. Admins and
     * customers are untouched. Self-contained on purpose: migrations
     * must not depend on application classes that may change later.
     */
    public function up(): void
    {
        if (! Schema::hasTable('employees') || ! Schema::hasTable('jobs') || ! Schema::hasTable('users')) {
            return;
        }

        $roleByJob = [
            'مدير فرع' => 'branch_manager',
            'امين مخزن' => 'warehouse_keeper',
            'موصل' => 'courier',
            'مندوب توصيل' => 'courier',
            'مندوب' => 'courier',
            'سائق' => 'driver',
        ];
        $staffRoles = ['employee', 'branch_manager', 'warehouse_keeper', 'courier', 'driver'];

        $rows = DB::table('employees')
            ->join('jobs', 'jobs.id', '=', 'employees.job_id')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->whereIn('users.role', $staffRoles)
            ->select('users.id as user_id', 'users.role as role', 'jobs.name as job_name')
            ->get();

        foreach ($rows as $row) {
            $expected = $roleByJob[$this->normalize($row->job_name)] ?? 'employee';

            if ($row->role !== $expected) {
                DB::table('users')->where('id', $row->user_id)->update(['role' => $expected]);
            }
        }
    }

    public function down(): void
    {
        // Data heal only; the previous (wrong) roles are not restored.
    }

    private function normalize(?string $name): string
    {
        $name = trim((string) $name);
        $name = (string) preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', $name);
        $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']);

        return (string) preg_replace('/\s+/u', ' ', $name);
    }
};

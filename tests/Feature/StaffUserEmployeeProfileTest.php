<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Regression (Ahmed, 2026-12-22): he created a branch manager from
 * the users page, then found him neither in the employees list nor
 * in the branch-manager picker of the branch form (which offered a
 * courier instead). The account existed; the employee record —
 * what both surfaces read — was never created.
 */
function staffProfilePayload(string $phone, string $role): array
{
    return [
        'full_name' => 'شخص للاختبار',
        'phone' => $phone,
        'password' => 'password123',
        'gender' => 'male',
        'identity_type' => 'national_id',
        'identity_number' => '9876543210',
        'identity_front_image' => UploadedFile::fake()->image('front.jpg'),
        'identity_back_image' => UploadedFile::fake()->image('back.jpg'),
        'identity_expiry_date' => '2030-01-01',
        'status' => 'active',
        'role' => $role,
    ];
}

test('a branch manager created from the users page gets an employee record and appears in the employees list', function () {
    Storage::fake('public');
    Sanctum::actingAs(User::factory()->admin()->create());

    $created = $this->post('/api/users', staffProfilePayload('777111222', 'branch_manager'))
        ->assertCreated()->json('user');

    $employee = Employee::query()->where('user_id', $created['id'])->with('job')->first();
    expect($employee)->not->toBeNull()
        ->and($employee->job->name)->toBe('مدير فرع')
        ->and($employee->branch_id)->toBeNull();

    $names = collect($this->getJson('/api/employees')->assertOk()->json('data'))
        ->pluck('user.phone')->all();
    expect($names)->toContain('777111222');
});

test('every staff role and the system admin created from the users page gets its job record, customers get none', function (string $role, ?string $jobName) {
    Storage::fake('public');
    Sanctum::actingAs(User::factory()->admin()->create());

    $created = $this->post('/api/users', staffProfilePayload('777111333', $role))
        ->assertCreated()->json('user');

    $employee = Employee::query()->where('user_id', $created['id'])->with('job')->first();
    if ($jobName === null) {
        expect($employee)->toBeNull();
    } else {
        expect($employee?->job?->name)->toBe($jobName);
    }
})->with([
    ['branch_manager', 'مدير فرع'],
    ['warehouse_keeper', 'أمين مخزن'],
    ['courier', 'موصل'],
    ['driver', 'سائق'],
    ['employee', 'موظف'],
    ['customer', null],
    ['admin', 'مدير نظام'],
]);

test('promoting an account to branch manager moves his employee job, demoting moves it back', function () {
    Storage::fake('public');
    Sanctum::actingAs(User::factory()->admin()->create());

    $created = $this->post('/api/users', staffProfilePayload('777111444', 'employee'))
        ->assertCreated()->json('user');
    expect(Employee::query()->where('user_id', $created['id'])->first()?->job?->name)->toBe('موظف');

    $this->putJson("/api/users/{$created['id']}", ['role' => 'branch_manager'])->assertOk();
    $employee = Employee::query()->where('user_id', $created['id'])->with('job')->first();
    expect($employee->job->name)->toBe('مدير فرع')
        ->and(Employee::query()->where('user_id', $created['id'])->count())->toBe(1);

    $this->putJson("/api/users/{$created['id']}", ['role' => 'courier'])->assertOk();
    expect(Employee::query()->where('user_id', $created['id'])->first()?->job?->name)->toBe('موصل');
});

test('promoting a legacy staff account without a record creates it', function () {
    $legacy = User::factory()->create(['role' => UserRole::Employee]);
    expect(Employee::query()->where('user_id', $legacy->id)->exists())->toBeFalse();

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->putJson("/api/users/{$legacy->id}", ['role' => 'branch_manager'])->assertOk();

    expect(Employee::query()->where('user_id', $legacy->id)->first()?->job?->name)->toBe('مدير فرع');
});

test('the healing migration creates records for orphan staff accounts only', function () {
    $manager = User::factory()->create(['role' => UserRole::BranchManager]);
    $courier = User::factory()->create(['role' => UserRole::Courier]);
    $customer = User::factory()->create(['role' => UserRole::Customer]);
    $admin = User::factory()->admin()->create();
    $existingJob = Job::query()->firstOrCreate(['name' => 'موصّل']);
    $withRecord = User::factory()->create(['role' => UserRole::Courier]);
    Employee::factory()->create(['user_id' => $withRecord->id, 'branch_id' => null, 'job_id' => $existingJob->id]);

    $migration = require database_path('migrations/2026_12_22_000001_backfill_employee_profiles_for_staff_users.php');
    $migration->up();
    // Idempotent: a second run creates nothing new.
    $migration->up();

    expect(Employee::query()->where('user_id', $manager->id)->first()?->job?->name)->toBe('مدير فرع')
        ->and(Employee::query()->where('user_id', $manager->id)->count())->toBe(1)
        ->and(str_replace('ّ', '', (string) Employee::query()->where('user_id', $courier->id)->first()?->job?->name))->toBe('موصل')
        ->and(Employee::query()->where('user_id', $customer->id)->exists())->toBeFalse()
        // The 2026-12-22 staff migration alone does not heal admins;
        // the 2026-12-23 admin migration below does.
        ->and(Employee::query()->where('user_id', $admin->id)->exists())->toBeFalse();
});

<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function bmEmployeePayload(array $overrides = []): array
{
    return array_merge([
        'full_name' => 'موظف جديد للاختبار',
        'phone' => '777555111',
        'password' => 'password123',
        'gender' => 'male',
        'identity_type' => 'national_id',
        'identity_number' => '9876543210',
        'identity_front_image' => UploadedFile::fake()->image('front.jpg'),
        'identity_back_image' => UploadedFile::fake()->image('back.jpg'),
        'identity_expiry_date' => '2030-01-01',
    ], $overrides);
}

test('a branch manager creates an employee account and profile in one step in their own branch', function () {
    Storage::fake('public');
    $own = tripsSourceBranch();
    $job = Job::query()->firstOrCreate(['name' => 'موظف استقبال']);
    Sanctum::actingAs(tripsManagerFor($own));

    $response = $this->post('/api/branch-manager/employees', bmEmployeePayload(['job_id' => $job->id]));

    $response->assertCreated()
        ->assertJsonPath('employee.branch_id', $own->id)
        ->assertJsonPath('employee.job_id', $job->id)
        ->assertJsonPath('user.phone', '777555111')
        ->assertJsonPath('user.role', 'employee')
        ->assertJsonPath('user.status', 'active');

    $user = User::query()->where('phone', '777555111')->firstOrFail();
    $this->assertDatabaseHas('employees', [
        'user_id' => $user->id,
        'branch_id' => $own->id,
        'job_id' => $job->id,
    ]);
});

test('the warehouse keeper job derives the warehouse_keeper role', function () {
    Storage::fake('public');
    $own = tripsSourceBranch();
    Job::query()->firstOrCreate(['name' => 'أمين مخزن']);
    Sanctum::actingAs(tripsManagerFor($own));

    $this->post('/api/branch-manager/employees', bmEmployeePayload(['job_name' => 'أمين مخزن']))
        ->assertCreated()
        ->assertJsonPath('user.role', 'warehouse_keeper')
        ->assertJsonPath('employee.branch_id', $own->id);
});

test('a branch manager cannot create another branch manager, an admin, or a customer', function () {
    Storage::fake('public');
    $own = tripsSourceBranch();
    $managerJob = Job::query()->firstOrCreate(['name' => 'مدير فرع']);
    $job = Job::query()->firstOrCreate(['name' => 'موظف استقبال']);
    Sanctum::actingAs(tripsManagerFor($own));

    $this->post('/api/branch-manager/employees', bmEmployeePayload(['job_id' => $managerJob->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('job_id');

    foreach (['admin', 'branch_manager', 'customer'] as $role) {
        $this->post('/api/branch-manager/employees', bmEmployeePayload([
            'job_id' => $job->id,
            'role' => $role,
        ]))->assertUnprocessable()->assertJsonValidationErrors('role');
    }

    expect(User::query()->where('phone', '777555111')->exists())->toBeFalse();
});

test('a branch manager cannot target another branch', function () {
    Storage::fake('public');
    $own = tripsSourceBranch();
    $other = tripsDestinationBranch();
    $job = Job::query()->firstOrCreate(['name' => 'موظف استقبال']);
    Sanctum::actingAs(tripsManagerFor($own));

    $this->post('/api/branch-manager/employees', bmEmployeePayload([
        'job_id' => $job->id,
        'branch_id' => $other->id,
    ]))->assertForbidden();

    expect(Employee::query()->where('branch_id', $other->id)->exists())->toBeFalse()
        ->and(User::query()->where('phone', '777555111')->exists())->toBeFalse();
});

test('a duplicate phone number is rejected and nothing is created', function () {
    Storage::fake('public');
    $own = tripsSourceBranch();
    $job = Job::query()->firstOrCreate(['name' => 'موظف استقبال']);
    User::factory()->create(['phone' => '777555111']);
    Sanctum::actingAs(tripsManagerFor($own));

    $this->post('/api/branch-manager/employees', bmEmployeePayload(['job_id' => $job->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('phone');

    expect(Employee::query()->where('branch_id', $own->id)->count())->toBe(1); // the manager only
});

test('a plain employee cannot create employees in one step', function () {
    Storage::fake('public');
    $own = tripsSourceBranch();
    $job = Job::query()->firstOrCreate(['name' => 'موظف استقبال']);
    Sanctum::actingAs(tripsEmployeeFor($own));

    $this->post('/api/branch-manager/employees', bmEmployeePayload(['job_id' => $job->id]))
        ->assertForbidden();
});

test('the branch manager job catalog excludes the branch manager job', function () {
    $own = tripsSourceBranch();
    Job::query()->firstOrCreate(['name' => 'موظف استقبال']);
    Job::query()->firstOrCreate(['name' => 'أمين مخزن']);
    Job::query()->firstOrCreate(['name' => 'مدير فرع']);
    Sanctum::actingAs(tripsManagerFor($own));

    $names = collect($this->getJson('/api/branch-manager/jobs')->assertOk()->json('jobs'))
        ->pluck('name')->all();

    expect($names)->toContain('موظف استقبال')
        ->and($names)->toContain('أمين مخزن')
        ->and($names)->not->toContain('مدير فرع');
});

test('a branch manager assigns an existing account as an employee of his own branch', function () {
    $own = tripsSourceBranch();
    $job = Job::query()->firstOrCreate(['name' => 'موظف استقبال']);
    $existing = User::factory()->employee(withProfile: false)->create();
    Sanctum::actingAs(tripsManagerFor($own));

    $this->getJson('/api/branch-manager/available-users')
        ->assertOk()
        ->assertJsonFragment(['id' => $existing->id]);

    $this->postJson('/api/branch-manager/employees/existing', [
        'user_id' => $existing->id,
        'job_id' => $job->id,
    ])->assertCreated()
        ->assertJsonPath('employee.branch_id', $own->id)
        ->assertJsonPath('employee.user_id', $existing->id);
});

test('a branch manager cannot assign an existing account as branch manager or assign a customer', function () {
    $own = tripsSourceBranch();
    $managerJob = Job::query()->firstOrCreate(['name' => 'مدير فرع']);
    $job = Job::query()->firstOrCreate(['name' => 'موظف استقبال']);
    $existing = User::factory()->employee(withProfile: false)->create();
    $customer = User::factory()->create(['role' => 'customer']);
    Sanctum::actingAs(tripsManagerFor($own));

    $this->postJson('/api/branch-manager/employees/existing', [
        'user_id' => $existing->id,
        'job_id' => $managerJob->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('job_id');

    $this->postJson('/api/branch-manager/employees/existing', [
        'user_id' => $customer->id,
        'job_id' => $job->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('user_id');
});

test('the system admin creates an employee account and profile in one step, including a branch manager', function () {
    Storage::fake('public');
    $branch = tripsSourceBranch();
    $managerJob = Job::query()->firstOrCreate(['name' => 'مدير فرع']);
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->post('/api/admin/employees/with-account', bmEmployeePayload([
        'branch_id' => $branch->id,
        'job_id' => $managerJob->id,
    ]))->assertCreated()
        ->assertJsonPath('employee.branch_id', $branch->id)
        ->assertJsonPath('user.role', 'branch_manager');
});

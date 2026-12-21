<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Database\Seeders\CustomerReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(CustomerReferenceSeeder::class);
    $this->taizBranch = Branch::query()->where('name', 'فرع تعز - المدينة')->firstOrFail();
    $this->sanaaBranch = Branch::query()->where('name', 'فرع صنعاء - حدة')->firstOrFail();
    $this->receptionistJob = Job::query()->where('name', 'موظف استقبال')->firstOrFail();
});

test('an admin can create an employee profile linked to an employee user', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $employeeUser = User::factory()->employee(withProfile: false)->create();

    $this->postJson('/api/employees', [
        'user_id' => $employeeUser->id,
        'branch_id' => $this->taizBranch->id,
        'job_id' => $this->receptionistJob->id,
        'employee_number' => 'EMP-1001',
    ])->assertCreated()
        ->assertJsonPath('employee.user_id', $employeeUser->id)
        ->assertJsonPath('employee.branch_id', $this->taizBranch->id)
        ->assertJsonPath('employee.job_id', $this->receptionistJob->id)
        ->assertJsonPath('employee.job.id', $this->receptionistJob->id)
        ->assertJsonPath('employee.job.name', 'موظف استقبال')
        ->assertJsonPath('employee.employee_number', 'EMP-1001');

    $this->assertDatabaseHas('employees', [
        'user_id' => $employeeUser->id,
        'branch_id' => $this->taizBranch->id,
        'job_id' => $this->receptionistJob->id,
    ]);
});

test('an employee profile is unique per user', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $employee = Employee::factory()->create();

    $this->postJson('/api/employees', [
        'user_id' => $employee->user_id,
        'branch_id' => $this->taizBranch->id,
        'job_id' => $this->receptionistJob->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('user_id');
});

test('creating an employee profile validates branch and job', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $employeeUser = User::factory()->employee()->create();

    $this->postJson('/api/employees', [
        'user_id' => $employeeUser->id,
        'branch_id' => 99999,
        'job_id' => 99999,
    ])->assertUnprocessable()->assertJsonValidationErrors(['branch_id', 'job_id']);
});

test('a non-admin cannot manage employee profiles', function () {
    Sanctum::actingAs(User::factory()->employee()->create());
    $employeeUser = User::factory()->employee()->create();

    $this->postJson('/api/employees', [
        'user_id' => $employeeUser->id,
        'branch_id' => $this->taizBranch->id,
        'job_id' => $this->receptionistJob->id,
    ])->assertForbidden();

    $this->getJson('/api/employees')->assertForbidden();
});

test('an admin can list employees and filter by branch', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $named = Employee::factory()->create(['branch_id' => $this->taizBranch->id]);
    Employee::factory()->create(['branch_id' => $this->taizBranch->id]);
    Employee::factory()->create(['branch_id' => $this->sanaaBranch->id]);

    // The list carries the employee's name + phone and branch name so
    // consoles can display them without a second users lookup.
    $this->getJson('/api/employees')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonFragment([
            'full_name' => $named->user->full_name,
            'phone' => $named->user->phone,
        ])
        ->assertJsonFragment(['name' => $this->taizBranch->name]);

    $this->getJson("/api/employees?branch_id={$this->taizBranch->id}")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.branch_id', $this->taizBranch->id);
});

test('an admin can update and delete an employee profile', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $employee = Employee::factory()->create(['branch_id' => $this->taizBranch->id]);
    $supervisorJob = Job::query()->where('name', 'مدير فرع')->firstOrFail();

    $this->putJson("/api/employees/{$employee->id}", [
        'branch_id' => $this->sanaaBranch->id,
        'job_id' => $supervisorJob->id,
    ])->assertOk()
        ->assertJsonPath('employee.branch_id', $this->sanaaBranch->id)
        ->assertJsonPath('employee.job_id', $supervisorJob->id)
        ->assertJsonPath('employee.job.id', $supervisorJob->id)
        ->assertJsonPath('employee.job.name', 'مدير فرع');

    $this->deleteJson("/api/employees/{$employee->id}")->assertOk();
    $this->assertDatabaseMissing('employees', ['id' => $employee->id]);
});

test('an employee can read their own profile', function () {
    $employee = Employee::factory()->create(['branch_id' => $this->taizBranch->id]);
    Sanctum::actingAs($employee->user);

    $this->getJson('/api/employee/profile')
        ->assertOk()
        ->assertJsonPath('employee.id', $employee->id)
        ->assertJsonPath('employee.user_id', $employee->user_id)
        ->assertJsonPath('employee.branch_id', $this->taizBranch->id)
        ->assertJsonPath('employee.job_id', $employee->job_id)
        ->assertJsonPath('employee.job.name', $employee->job->name);
});

test('an employee without a profile/branch is refused before self read', function () {
    // No branch assigned: staff cannot log in or use the API at all
    // (admin exempt), so the branch refusal fires before the profile
    // endpoint's own 404.
    Sanctum::actingAs(User::factory()->employee(withProfile: false)->create());

    $this->getJson('/api/employee/profile')
        ->assertForbidden()
        ->assertJsonPath('code', 'staff_without_branch');
});

test('a customer cannot read an employee profile', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/employee/profile')->assertForbidden();
});

test('every employee profile requires a branch, branch managers included', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $managerUser = User::factory()->branchManager(withProfile: false)->create();

    $this->postJson('/api/employees', [
        'user_id' => $managerUser->id,
        'job_id' => $this->receptionistJob->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('branch_id');

    $this->postJson('/api/employees', [
        'user_id' => $managerUser->id,
        'branch_id' => $this->taizBranch->id,
        'job_id' => $this->receptionistJob->id,
    ])->assertCreated()
        ->assertJsonPath('employee.branch_id', $this->taizBranch->id);
});

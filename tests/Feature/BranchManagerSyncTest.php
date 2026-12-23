<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->city = City::create(['name_ar' => 'تعز', 'name_en' => 'Taiz']);
    $this->district = District::create(['city_id' => $this->city->id, 'name_ar' => 'القاهرة']);
    $this->managerJob = Job::firstOrCreate(['name' => 'مدير فرع']);
    $this->receptionistJob = Job::firstOrCreate(['name' => 'موظف استقبال']);
    Sanctum::actingAs($this->admin);
});

test('employee-first assignment: manager job + branch shows in branch list', function () {
    // Ahmed's report: branch created without a manager, then an
    // employee created with job «مدير فرع» for that branch.
    $branch = $this->postJson('/api/branches', [
        'name' => 'فرع تعز',
        'city_id' => $this->city->id,
        'district_id' => $this->district->id,
    ])->assertCreated()->json('branch');

    expect($branch['manager_employee_id'])->toBeNull();

    $employee = $this->postJson('/api/employees', [
        'user_id' => User::factory()->employee(withProfile: false)->create()->id,
        'branch_id' => $branch['id'],
        'job_id' => $this->managerJob->id,
    ])->assertCreated()->json('employee');

    $this->getJson('/api/branches')
        ->assertOk()
        ->assertJsonPath('data.0.manager_employee_id', $employee['id']);

    $this->getJson("/api/branches/{$branch['id']}")
        ->assertOk()
        ->assertJsonPath('branch.manager_employee_id', $employee['id']);
});

test('branch-first assignment syncs the employee branch and job', function () {
    $employee = Employee::factory()->create([
        'branch_id' => Branch::create(['name' => 'فرع آخر', 'status' => 'active', 'city_id' => $this->city->id])->id,
        'job_id' => $this->receptionistJob->id,
    ]);

    $branch = $this->postJson('/api/branches', [
        'name' => 'فرع جديد',
        'city_id' => $this->city->id,
        'district_id' => $this->district->id,
        'manager_employee_id' => $employee->id,
    ])->assertCreated()
        ->assertJsonPath('branch.manager_employee_id', $employee->id)
        ->json('branch');

    $employee->refresh();
    expect($employee->branch_id)->toBe($branch['id'])
        ->and($employee->job_id)->toBe($this->managerJob->id);
});

test('changing the manager from the employee screen replaces the branch manager', function () {
    $branch = Branch::create(['name' => 'فرع', 'status' => 'active', 'city_id' => $this->city->id]);
    $first = Employee::factory()->create(['branch_id' => $branch->id, 'job_id' => $this->managerJob->id]);
    $branch->update(['manager_employee_id' => $first->id]);

    $second = $this->postJson('/api/employees', [
        'user_id' => User::factory()->employee(withProfile: false)->create()->id,
        'branch_id' => $branch->id,
        'job_id' => $this->managerJob->id,
    ])->assertCreated()->json('employee');

    // Exactly one manager: the latest assignment.
    $this->getJson("/api/branches/{$branch->id}")
        ->assertJsonPath('branch.manager_employee_id', $second['id']);
});

test('changing the manager from the branch screen syncs both employees', function () {
    $branch = Branch::create(['name' => 'فرع', 'status' => 'active', 'city_id' => $this->city->id, 'district_id' => $this->district->id]);
    $first = Employee::factory()->create(['branch_id' => $branch->id, 'job_id' => $this->managerJob->id]);
    $branch->update(['manager_employee_id' => $first->id]);
    $second = Employee::factory()->create(['branch_id' => $branch->id, 'job_id' => $this->receptionistJob->id]);

    $this->patchJson("/api/branches/{$branch->id}", [
        'manager_employee_id' => $second->id,
    ])->assertOk()->assertJsonPath('branch.manager_employee_id', $second->id);

    expect($second->refresh()->job_id)->toBe($this->managerJob->id)
        ->and($second->branch_id)->toBe($branch->id);
});

test('manager leaving the job or branch clears or promotes a successor', function () {
    $branch = Branch::create(['name' => 'فرع', 'status' => 'active', 'city_id' => $this->city->id]);
    $manager = Employee::factory()->create(['branch_id' => $branch->id, 'job_id' => $this->managerJob->id]);
    $branch->update(['manager_employee_id' => $manager->id]);

    // Demoted to receptionist: no successor, manager cleared.
    $this->patchJson("/api/employees/{$manager->id}", [
        'job_id' => $this->receptionistJob->id,
    ])->assertOk();

    $this->getJson("/api/branches/{$branch->id}")
        ->assertJsonPath('branch.manager_employee_id', null);
});

test('legacy branch without cached manager resolves from employee records', function () {
    $branch = Branch::create(['name' => 'فرع قديم', 'status' => 'active', 'city_id' => $this->city->id]);
    $manager = Employee::factory()->create(['branch_id' => $branch->id, 'job_id' => $this->managerJob->id]);

    expect($branch->refresh()->manager_employee_id)->toBeNull();

    $this->getJson('/api/branches')
        ->assertOk()
        ->assertJsonPath('data.0.manager_employee_id', $manager->id);
});

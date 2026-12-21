<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('an admin can assign the branch_manager and warehouse_keeper roles via users', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    foreach (['branch_manager', 'warehouse_keeper'] as $role) {
        $user = User::factory()->create();

        $this->patchJson("/api/users/{$user->id}", ['role' => $role])
            ->assertOk()
            ->assertJsonPath('user.role', $role);
    }
});

test('a branch manager lists only the employees of their own branch', function () {
    $own = tripsSourceBranch();
    $other = tripsDestinationBranch();
    $job = Job::factory()->create();
    $ownEmployee = Employee::factory()->create(['branch_id' => $own->id, 'job_id' => $job->id]);
    $foreignEmployee = Employee::factory()->create(['branch_id' => $other->id, 'job_id' => $job->id]);
    $manager = tripsManagerFor($own);

    Sanctum::actingAs($manager);

    // The manager's own profile is also an employee of the branch, so
    // the list holds two rows — but never the foreign branch's employee.
    $response = $this->getJson('/api/employees')->assertOk();
    $ids = collect($response->json('data'))->pluck('id')->all();
    expect($ids)->toContain($ownEmployee->id)
        ->and($ids)->not->toContain($foreignEmployee->id);

    // A branch filter for another branch is ignored — the manager only
    // ever sees their own branch.
    $filtered = $this->getJson("/api/employees?branch_id={$other->id}")->assertOk();
    expect(collect($filtered->json('data'))->pluck('id')->all())->not->toContain($foreignEmployee->id);
});

test('a branch manager cannot view or move an employee of another branch', function () {
    $own = tripsSourceBranch();
    $other = tripsDestinationBranch();
    $job = Job::factory()->create();
    $foreign = Employee::factory()->create(['branch_id' => $other->id, 'job_id' => $job->id]);

    Sanctum::actingAs(tripsManagerFor($own));

    $this->getJson("/api/employees/{$foreign->id}")->assertForbidden();

    $this->patchJson("/api/employees/{$foreign->id}", ['job_id' => $job->id])
        ->assertForbidden();
});

test('a branch manager creates employees at their own branch only', function () {
    $own = tripsSourceBranch();
    $other = tripsDestinationBranch();
    $job = Job::factory()->create();
    $employeeUser = User::factory()->employee(withProfile: false)->create();

    Sanctum::actingAs(tripsManagerFor($own));

    // The requested branch is overridden with the manager's own branch.
    $this->postJson('/api/employees', [
        'user_id' => $employeeUser->id,
        'branch_id' => $other->id,
        'job_id' => $job->id,
    ])->assertCreated()
        ->assertJsonPath('employee.branch_id', $own->id);
});

test('a branch manager cannot delete an employee', function () {
    $own = tripsSourceBranch();
    $employee = Employee::factory()->create(['branch_id' => $own->id]);

    Sanctum::actingAs(tripsManagerFor($own));

    $this->deleteJson("/api/employees/{$employee->id}")->assertForbidden();
});

test('a plain employee cannot manage employees', function () {
    Sanctum::actingAs(tripsEmployeeFor(tripsSourceBranch()));

    $this->getJson('/api/employees')->assertForbidden();
});

test('a branch manager assigns a pickup courier for their own branch only', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $courier = User::factory()->courier()->create();
    $ownShipment = tripsShipment($source, $destination, 'awaiting_pickup');
    $foreignShipment = tripsShipment($destination, $source, 'awaiting_pickup');

    Sanctum::actingAs(tripsManagerFor($source));

    $this->postJson("/api/shipments/{$ownShipment->id}/assign-pickup-courier", [
        'user_id' => $courier->id,
    ])->assertOk();

    $this->postJson("/api/shipments/{$foreignShipment->id}/assign-pickup-courier", [
        'user_id' => $courier->id,
    ])->assertForbidden();
});

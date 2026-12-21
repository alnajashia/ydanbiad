<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Permissions\Domain\PermissionCatalog;
use App\Features\Permissions\Infrastructure\Persistence\Models\JobPermission;
use App\Features\Permissions\Infrastructure\Persistence\Models\UserPermission;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('role defaults preserve previous access', function () {
    $employee = User::factory()->employee()->create();
    Employee::factory()->create(['user_id' => $employee->id]);
    Sanctum::actingAs($employee);
    // Employee could search branch shipments, never manage users/prices.
    $this->getJson('/api/employee/profile')->assertOk();
    $this->getJson('/api/users')->assertForbidden();
    $this->getJson('/api/prices')->assertForbidden();

    $manager = User::factory()->branchManager()->create();
    Employee::factory()->create(['user_id' => $manager->id]);
    Sanctum::actingAs($manager);
    $this->getJson('/api/employees')->assertOk();
    $this->getJson('/api/users')->assertForbidden();

    $keeper = User::factory()->warehouseKeeper()->create();
    Sanctum::actingAs($keeper);
    $this->getJson('/api/warehouse/transfers')->assertOk();
    $this->getJson('/api/employees')->assertForbidden();
});

test('branch manager defaults include shipments.view', function () {
    expect(PermissionCatalog::roleDefaults()['branch_manager'])
        ->toContain('shipments.view');

    $manager = User::factory()->branchManager()->create();
    expect(app(PermissionService::class)->has($manager, 'shipments.view'))->toBeTrue();

    $this->assertDatabaseHas('role_permissions', [
        'role' => 'branch_manager',
        'permission_code' => 'shipments.view',
    ]);
});

test('shipments.view grant migration backfills an already-seeded database idempotently', function () {
    // Simulate a database seeded before the grant existed.
    DB::table('role_permissions')
        ->where('role', 'branch_manager')
        ->where('permission_code', 'shipments.view')
        ->delete();

    $migration = require database_path('migrations/2026_12_17_011000_grant_shipments_view_to_branch_manager_role.php');

    $migration->up();
    $migration->up();

    expect(DB::table('role_permissions')
        ->where('role', 'branch_manager')
        ->where('permission_code', 'shipments.view')
        ->count())->toBe(1);

    $migration->down();

    $this->assertDatabaseMissing('role_permissions', [
        'role' => 'branch_manager',
        'permission_code' => 'shipments.view',
    ]);
});

test('admin bypasses every permission', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->getJson('/api/users')->assertOk();
    $this->getJson('/api/admin/permissions')
        ->assertOk()
        ->assertJsonStructure(['permissions' => [['code', 'label_ar', 'group']], 'role_defaults']);
});

test('revoking a permission from an employee is enforced', function () {
    $admin = User::factory()->admin()->create();
    $employee = User::factory()->employee()->create();
    Employee::factory()->create(['user_id' => $employee->id]);

    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/users/{$employee->id}/permissions", [
        'overrides' => ['employee.self' => false],
    ])->assertOk();
    expect($this->getJson("/api/admin/users/{$employee->id}/permissions")->json('effective')['employee.self'])->toBeFalse();

    Sanctum::actingAs($employee);
    $this->getJson('/api/employee/profile')->assertForbidden();
});

test('granting a permission beyond the role default is enforced', function () {
    $admin = User::factory()->admin()->create();
    $employee = User::factory()->employee()->create();
    Employee::factory()->create(['user_id' => $employee->id]);

    Sanctum::actingAs($employee);
    $this->getJson('/api/prices')->assertForbidden();

    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/users/{$employee->id}/permissions", [
        'overrides' => ['prices.manage' => true],
    ])->assertOk();

    Sanctum::actingAs($employee);
    $this->getJson('/api/prices')->assertOk();
});

test('clearing an override restores the role default', function () {
    $admin = User::factory()->admin()->create();
    $employee = User::factory()->employee()->create();
    Employee::factory()->create(['user_id' => $employee->id]);

    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/users/{$employee->id}/permissions", [
        'overrides' => ['employee.self' => false],
    ])->assertOk();
    $this->putJson("/api/admin/users/{$employee->id}/permissions", [
        'overrides' => ['employee.self' => null],
    ])->assertOk();
    $state = $this->getJson("/api/admin/users/{$employee->id}/permissions")->json();
    expect($state['effective']['employee.self'])->toBeTrue()
        ->and($state['overrides'])->toBe([]);

    Sanctum::actingAs($employee);
    $this->getJson('/api/employee/profile')->assertOk();
});

test('only admins manage permissions and me endpoint reports effective set', function () {
    $employee = User::factory()->employee()->create();
    Employee::factory()->create(['user_id' => $employee->id]);
    Sanctum::actingAs($employee);

    $this->getJson('/api/admin/permissions')->assertForbidden();
    $this->putJson("/api/admin/users/{$employee->id}/permissions", [
        'overrides' => ['prices.manage' => true],
    ])->assertForbidden();

    $mine = $this->getJson('/api/me/permissions')->assertOk()->json();
    expect($mine['role'])->toBe('employee')
        ->and($mine['permissions']['shipments.view'])->toBeTrue()
        ->and($mine['permissions']['prices.manage'])->toBeFalse();
});

test('permission service resolves override over role default', function () {
    $service = app(PermissionService::class);
    $manager = User::factory()->branchManager()->create();

    expect($service->has($manager, 'employees.view'))->toBeTrue()
        ->and($service->has($manager, 'users.view'))->toBeFalse()
        ->and($service->has(null, 'employees.view'))->toBeFalse();
});

test('granting a permission to a job applies to its employees', function () {
    $admin = User::factory()->admin()->create();
    $employee = User::factory()->employee()->create();
    $profile = Employee::factory()->create(['user_id' => $employee->id]);

    Sanctum::actingAs($employee);
    $this->getJson('/api/prices')->assertForbidden();

    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/jobs/{$profile->job_id}/permissions", [
        'overrides' => ['prices.manage' => true],
    ])->assertOk()
        ->assertJsonPath('job_id', $profile->job_id)
        ->assertJsonPath('overrides', ['prices.manage' => true]);
    $state = $this->getJson("/api/admin/users/{$employee->id}/permissions")->json();
    expect($state['job_id'])->toBe($profile->job_id)
        ->and($state['job_overrides'])->toBe(['prices.manage' => true])
        ->and($state['effective']['prices.manage'])->toBeTrue();

    Sanctum::actingAs($employee);
    $this->getJson('/api/prices')->assertOk();
});

test('revoking a permission from a job is enforced for its employees', function () {
    $admin = User::factory()->admin()->create();
    $employee = User::factory()->employee()->create();
    $profile = Employee::factory()->create(['user_id' => $employee->id]);

    Sanctum::actingAs($employee);
    $this->getJson('/api/employee/profile')->assertOk();

    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/jobs/{$profile->job_id}/permissions", [
        'overrides' => ['employee.self' => false],
    ])->assertOk();

    Sanctum::actingAs($employee);
    $this->getJson('/api/employee/profile')->assertForbidden();
});

test('per-user override beats the job override', function () {
    $admin = User::factory()->admin()->create();
    $employee = User::factory()->employee()->create();
    $profile = Employee::factory()->create(['user_id' => $employee->id]);

    Sanctum::actingAs($admin);
    // Job denies, user grants: the user wins.
    $this->putJson("/api/admin/jobs/{$profile->job_id}/permissions", [
        'overrides' => ['employee.self' => false, 'prices.manage' => true],
    ])->assertOk();
    $this->putJson("/api/admin/users/{$employee->id}/permissions", [
        'overrides' => ['employee.self' => true, 'prices.manage' => false],
    ])->assertOk();

    Sanctum::actingAs($employee);
    $this->getJson('/api/employee/profile')->assertOk();
    $this->getJson('/api/prices')->assertForbidden();
});

test('clearing a job override restores role defaults and defaults are unchanged without job rows', function () {
    $admin = User::factory()->admin()->create();
    $employee = User::factory()->employee()->create();
    $profile = Employee::factory()->create(['user_id' => $employee->id]);

    // No job rows yet: exactly the role defaults.
    $service = app(PermissionService::class);
    expect($service->has($employee, 'employee.self'))->toBeTrue()
        ->and($service->has($employee, 'prices.manage'))->toBeFalse();

    Sanctum::actingAs($admin);
    $jobState = $this->getJson("/api/admin/jobs/{$profile->job_id}/permissions")
        ->assertOk()
        ->assertJsonStructure(['job_id', 'job_name', 'permissions', 'effective', 'overrides'])
        ->json();
    expect($jobState['overrides'])->toBe([])
        ->and($jobState['effective']['prices.manage'])->toBeNull();

    $this->putJson("/api/admin/jobs/{$profile->job_id}/permissions", [
        'overrides' => ['employee.self' => false],
    ])->assertOk();
    $this->putJson("/api/admin/jobs/{$profile->job_id}/permissions", [
        'overrides' => ['employee.self' => null],
    ])->assertOk()
        ->assertJsonPath('overrides', []);

    Sanctum::actingAs($employee);
    $this->getJson('/api/employee/profile')->assertOk();
});

test('only admins manage job permissions', function () {
    $employee = User::factory()->employee()->create();
    $profile = Employee::factory()->create(['user_id' => $employee->id]);
    Sanctum::actingAs($employee);

    $this->getJson("/api/admin/jobs/{$profile->job_id}/permissions")->assertForbidden();
    $this->putJson("/api/admin/jobs/{$profile->job_id}/permissions", [
        'overrides' => ['prices.manage' => true],
    ])->assertForbidden();
});

test('saving the full catalog state like the web modal grants, denies and clears', function () {
    // Regression: the web modal always sends every catalog code
    // (true/false/null). On PostgreSQL this returned 500 because the
    // composite-key tables have no id column for Eloquent to return.
    $admin = User::factory()->admin()->create();
    // Granting permissions.manage itself (part of منح الكل) needs
    // an explicit holder since 2026-12-22.
    DB::table('user_permissions')->insert([
        'user_id' => $admin->id,
        'permission_code' => 'permissions.manage',
        'granted' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $employee = User::factory()->employee()->create();
    $profile = Employee::factory()->create(['user_id' => $employee->id]);
    $codes = array_keys(PermissionCatalog::all());

    Sanctum::actingAs($admin);

    // Grant everything (منح الكل), for the user and for the job.
    $allGranted = array_fill_keys($codes, true);
    $this->putJson("/api/admin/users/{$employee->id}/permissions", ['overrides' => $allGranted])
        ->assertOk();
    expect(DB::table('user_permissions')->where('user_id', $employee->id)->count())
        ->toBe(count($codes));

    $this->putJson("/api/admin/jobs/{$profile->job_id}/permissions", ['overrides' => $allGranted])
        ->assertOk();
    expect(DB::table('job_permissions')->where('job_id', $profile->job_id)->count())
        ->toBe(count($codes));

    // Saving again with a deny updates the existing row, no duplicate.
    $mixed = $allGranted;
    $mixed['prices.manage'] = false;
    $mixedResponse = $this->putJson("/api/admin/users/{$employee->id}/permissions", ['overrides' => $mixed])
        ->assertOk();
    expect($mixedResponse->json('overrides')['prices.manage'])->toBeFalse();
    expect(DB::table('user_permissions')->where('user_id', $employee->id)->count())
        ->toBe(count($codes));

    // Clearing everything removes all override rows.
    $allDefault = array_fill_keys($codes, null);
    $this->putJson("/api/admin/users/{$employee->id}/permissions", ['overrides' => $allDefault])
        ->assertOk()
        ->assertJsonPath('overrides', []);
    $this->putJson("/api/admin/jobs/{$profile->job_id}/permissions", ['overrides' => $allDefault])
        ->assertOk()
        ->assertJsonPath('overrides', []);
});

test('permission override models do not expect an auto-incrementing id', function () {
    expect((new UserPermission)->incrementing)->toBeFalse()
        ->and((new JobPermission)->incrementing)->toBeFalse();
});

test('admin edits role default permissions and they take effect', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->getJson('/api/admin/roles/employee/permissions')
        ->assertOk()
        ->assertJsonPath('role', 'employee')
        ->assertJsonFragment(['shipments.view']);

    // Replace employee defaults: only shipments.view stays.
    $this->putJson('/api/admin/roles/employee/permissions', [
        'permissions' => ['shipments.view', 'not.a.real.code'],
    ])->assertOk()->assertJsonPath('permissions', ['shipments.view']);

    // Catalog endpoint now reports the edited defaults, not the seed.
    $defaults = $this->getJson('/api/admin/permissions')->assertOk()->json('role_defaults');
    expect($defaults['employee'])->toBe(['shipments.view']);

    // A fresh employee's effective permissions follow the new defaults.
    $employee = User::factory()->employee()->create();
    $service = app(PermissionService::class);
    expect($service->has($employee, 'shipments.view'))->toBeTrue()
        ->and($service->has($employee, 'shipments.create'))->toBeFalse();

    // Empty list is a valid edit (deny everything by default).
    $this->putJson('/api/admin/roles/employee/permissions', ['permissions' => []])
        ->assertOk()->assertJsonPath('permissions', []);
});

test('role defaults are not editable for admin or unknown roles, nor by non-admins', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $this->putJson('/api/admin/roles/admin/permissions', ['permissions' => []])->assertNotFound();
    $this->getJson('/api/admin/roles/nope/permissions')->assertNotFound();

    Sanctum::actingAs(User::factory()->employee()->create());
    $this->getJson('/api/admin/roles/employee/permissions')->assertForbidden();
    $this->putJson('/api/admin/roles/employee/permissions', ['permissions' => []])->assertForbidden();
});

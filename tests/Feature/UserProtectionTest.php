<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function grantUserPermission(User $user, string $code, bool $granted = true): void
{
    DB::table('user_permissions')->insert([
        'user_id' => $user->id,
        'permission_code' => $code,
        'granted' => $granted,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

test('users.edit alone can edit but cannot activate, suspend, or change status', function () {
    $actor = User::factory()->employee()->create();
    grantUserPermission($actor, 'users.edit');
    // An employee target: a customer may be edited by nobody but
    // himself, and only before confirmation (2026-12-23).
    $target = User::factory()->employee()->suspended()->create();
    Sanctum::actingAs($actor);

    $this->putJson("/api/users/{$target->id}", ['full_name' => 'اسم معدّل'])
        ->assertOk()
        ->assertJsonPath('user.full_name', 'اسم معدّل')
        // Protection is hidden from everyone but a system admin
        // with an explicit permissions.manage grant.
        ->assertJsonMissingPath('user.is_protected');

    // Sending the unchanged status with the edit form stays an edit.
    $this->putJson("/api/users/{$target->id}", ['full_name' => 'اسم آخر', 'status' => 'suspended'])
        ->assertOk();

    $this->patchJson("/api/users/{$target->id}/activate")->assertForbidden();
    $this->putJson("/api/users/{$target->id}", ['status' => 'active'])->assertForbidden();

    expect($target->fresh()->status->value)->toBe('suspended');

    $active = User::factory()->create();
    $this->patchJson("/api/users/{$active->id}/suspend")->assertForbidden();
    expect($active->fresh()->status->value)->toBe('active');
});

test('users.activate alone can activate and suspend but cannot edit', function () {
    $actor = User::factory()->employee()->create();
    grantUserPermission($actor, 'users.activate');
    $target = User::factory()->suspended()->create(['full_name' => 'الاسم الأصلي']);
    Sanctum::actingAs($actor);

    $this->patchJson("/api/users/{$target->id}/activate")
        ->assertOk()
        ->assertJsonPath('user.status', 'active');

    $this->putJson("/api/users/{$target->id}", ['full_name' => 'اسم معدّل'])
        ->assertForbidden();
    expect($target->fresh()->full_name)->toBe('الاسم الأصلي');

    $this->patchJson("/api/users/{$target->id}/suspend")
        ->assertOk()
        ->assertJsonPath('user.status', 'suspended');
});

test('split migration mirrors the old combined users.edit grant into users.activate', function () {
    $grantedUser = User::factory()->employee()->create();
    $deniedUser = User::factory()->employee()->create();
    $jobId = Employee::query()->where('user_id', $grantedUser->id)->value('job_id');

    // Simulate a database from before the split: no users.activate
    // catalog row (FK cascade clears any mirrored rows), and the old
    // combined permission held at role, user, and job level.
    DB::table('permissions')->where('code', 'users.activate')->delete();
    DB::table('role_permissions')->insertOrIgnore([
        'role' => 'employee',
        'permission_code' => 'users.edit',
    ]);
    grantUserPermission($grantedUser, 'users.edit', true);
    grantUserPermission($deniedUser, 'users.edit', false);
    DB::table('job_permissions')->insert([
        'job_id' => $jobId,
        'permission_code' => 'users.edit',
        'granted' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $migration = require database_path('migrations/2026_12_21_235000_add_user_protection_and_split_activate_permission.php');
    $migration->up();
    $migration->up(); // idempotent

    $this->assertDatabaseHas('role_permissions', [
        'role' => 'employee',
        'permission_code' => 'users.activate',
    ]);
    $this->assertDatabaseHas('user_permissions', [
        'user_id' => $grantedUser->id,
        'permission_code' => 'users.activate',
        'granted' => true,
    ]);
    // An explicit deny of the old combined permission also denies
    // activation, preserving the exact previous access.
    $this->assertDatabaseHas('user_permissions', [
        'user_id' => $deniedUser->id,
        'permission_code' => 'users.activate',
        'granted' => false,
    ]);
    $this->assertDatabaseHas('job_permissions', [
        'job_id' => $jobId,
        'permission_code' => 'users.activate',
        'granted' => true,
    ]);
    expect(DB::table('role_permissions')
        ->where('role', 'employee')
        ->where('permission_code', 'users.activate')
        ->count())->toBe(1);
});

test('another admin cannot view, edit, suspend, delete, re-permission, reset password, or unprotect a protected admin', function () {
    $mainAdmin = User::factory()->admin()->create([
        'full_name' => 'المدير الرئيسي',
        'is_protected' => true,
    ]);
    $otherAdmin = User::factory()->admin()->create();
    // Even an explicit permissions.manage holder cannot even VIEW
    // the protected account's details (2026-12-22: protected from
    // everything), let alone touch it or strip its protection.
    // Only the is_protected flag in the list stays visible.
    grantUserPermission($otherAdmin, 'permissions.manage');
    $passwordHash = $mainAdmin->password;
    Sanctum::actingAs($otherAdmin);

    $this->getJson("/api/users/{$mainAdmin->id}")->assertForbidden();
    $this->getJson("/api/admin/users/{$mainAdmin->id}/permissions")->assertForbidden();
    $list = $this->getJson('/api/users?per_page=100')->assertOk();
    expect(collect($list->json('data'))->firstWhere('id', $mainAdmin->id)['is_protected'])->toBeTrue();

    $this->putJson("/api/users/{$mainAdmin->id}", ['full_name' => 'اسم مخترق'])
        ->assertForbidden();
    $this->putJson("/api/users/{$mainAdmin->id}", ['password' => 'hacked-password-1'])
        ->assertForbidden();
    $this->patchJson("/api/users/{$mainAdmin->id}/suspend")->assertForbidden();
    $this->patchJson("/api/users/{$mainAdmin->id}/activate")->assertForbidden();
    $this->deleteJson("/api/users/{$mainAdmin->id}")->assertForbidden();
    $this->putJson("/api/admin/users/{$mainAdmin->id}/permissions", [
        'overrides' => ['users.edit' => false],
    ])->assertForbidden();
    $this->patchJson("/api/users/{$mainAdmin->id}/protection", ['is_protected' => false])
        ->assertForbidden();
    $this->putJson("/api/users/{$mainAdmin->id}", ['is_protected' => false])
        ->assertForbidden();

    $fresh = $mainAdmin->fresh();
    expect($fresh->full_name)->toBe('المدير الرئيسي')
        ->and($fresh->status->value)->toBe('active')
        ->and($fresh->is_protected)->toBeTrue()
        ->and($fresh->password)->toBe($passwordHash)
        ->and($fresh->deleted_at)->toBeNull();
});

test('the protected owner can edit himself, change his password, and remove and restore his own protection', function () {
    $mainAdmin = User::factory()->admin()->create(['is_protected' => true]);
    grantUserPermission($mainAdmin, 'permissions.manage');
    Sanctum::actingAs($mainAdmin);

    $this->getJson('/api/me')->assertOk()->assertJsonPath('user.is_protected', true);

    $this->putJson("/api/users/{$mainAdmin->id}", ['full_name' => 'اسمي الجديد'])
        ->assertOk()
        ->assertJsonPath('user.full_name', 'اسمي الجديد');

    $this->postJson('/api/me/password', [
        'current_password' => 'password',
        'new_password' => 'my-new-password-1',
        'new_password_confirmation' => 'my-new-password-1',
    ])->assertOk();
    expect(Hash::check('my-new-password-1', $mainAdmin->fresh()->password))->toBeTrue();

    $this->patchJson("/api/users/{$mainAdmin->id}/protection", ['is_protected' => false])
        ->assertOk()
        ->assertJsonPath('user.is_protected', false);

    $this->patchJson("/api/users/{$mainAdmin->id}/protection", ['is_protected' => true])
        ->assertOk()
        ->assertJsonPath('user.is_protected', true);
});

test('only an explicitly granted system admin can turn protection on, and a non-admin cannot protect himself or stop it', function () {
    $admin = User::factory()->admin()->create();
    grantUserPermission($admin, 'permissions.manage');
    $employee = User::factory()->employee()->create();
    $other = User::factory()->create();

    Sanctum::actingAs($employee);
    $this->patchJson("/api/users/{$employee->id}/protection", ['is_protected' => true])
        ->assertForbidden();
    $this->patchJson("/api/users/{$other->id}/protection", ['is_protected' => true])
        ->assertForbidden();
    expect($employee->fresh()->is_protected)->toBeFalse()
        ->and($other->fresh()->is_protected)->toBeFalse();

    // Even holding users.edit does not let a non-admin protect anyone.
    grantUserPermission($employee, 'users.edit');
    $this->putJson("/api/users/{$other->id}", ['is_protected' => true])->assertForbidden();
    expect($other->fresh()->is_protected)->toBeFalse();

    // The person being protected must hold إدارة الصلاحيات by
    // explicit personal grant before protection can be enabled.
    grantUserPermission($employee, 'permissions.manage');

    Sanctum::actingAs($admin);
    $this->patchJson("/api/users/{$employee->id}/protection", ['is_protected' => true])
        ->assertOk()
        ->assertJsonPath('user.is_protected', true);

    // Now even the admin cannot edit or unprotect that employee,
    // and the employee cannot release his own account either:
    // stopping protection requires being a system admin with the
    // explicit grant, and he is not an admin.
    $this->putJson("/api/users/{$employee->id}", ['full_name' => 'اسم آخر'])->assertForbidden();
    $this->patchJson("/api/users/{$employee->id}/protection", ['is_protected' => false])
        ->assertForbidden();

    Sanctum::actingAs($employee);
    $this->postJson('/api/me/password', [
        'current_password' => 'password',
        'new_password' => 'employee-new-pass-1',
        'new_password_confirmation' => 'employee-new-pass-1',
    ])->assertOk();
    $this->patchJson("/api/users/{$employee->id}/protection", ['is_protected' => false])
        ->assertForbidden();
    $this->getJson('/api/me')->assertOk()->assertJsonMissingPath('user.is_protected');
    expect($employee->fresh()->is_protected)->toBeTrue();
});

test('a protected employee profile and his job and role permissions cannot be changed by another admin', function () {
    $admin = User::factory()->admin()->create();
    $employee = User::factory()->employee()->create(['is_protected' => true]);
    $profile = Employee::query()->where('user_id', $employee->id)->firstOrFail();
    Sanctum::actingAs($admin);

    $this->getJson('/api/employees')->assertOk();

    $this->putJson("/api/employees/{$profile->id}", ['employee_number' => 'EMP-999'])
        ->assertForbidden();
    $this->deleteJson("/api/employees/{$profile->id}")->assertForbidden();
    $this->putJson("/api/admin/jobs/{$profile->job_id}/permissions", [
        'overrides' => ['shipments.view' => false],
    ])->assertForbidden();
    $this->putJson('/api/admin/roles/employee/permissions', [
        'permissions' => ['employee.self'],
    ])->assertForbidden();

    expect($profile->fresh())->not->toBeNull()
        ->and($profile->fresh()->employee_number)->not->toBe('EMP-999');
});

test('is_protected is accepted as 1/0 in the PATCH user payload, as multipart forms send it', function () {
    $admin = User::factory()->admin()->create();
    grantUserPermission($admin, 'permissions.manage');
    $target = User::factory()->admin()->create();
    grantUserPermission($target, 'permissions.manage');
    Sanctum::actingAs($admin);

    $this->patchJson("/api/users/{$target->id}", ['is_protected' => '1'])
        ->assertOk()
        ->assertJsonPath('user.is_protected', true);

    // The admin who protected him still cannot turn it off for him.
    $this->patchJson("/api/users/{$target->id}", ['is_protected' => '0'])
        ->assertForbidden();
    expect($target->fresh()->is_protected)->toBeTrue();

    Sanctum::actingAs($target);
    $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => '0'])
        ->assertOk()
        ->assertJsonPath('user.is_protected', false);
});

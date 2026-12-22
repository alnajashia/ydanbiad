<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function atSetOverride(User $user, string $code, bool $granted): void
{
    DB::table('user_permissions')->updateOrInsert(
        ['user_id' => $user->id, 'permission_code' => $code],
        ['granted' => $granted, 'created_at' => now(), 'updated_at' => now()],
    );
}

test('users.edit alone edits a non-protected admin and branch manager, without permissions.manage', function () {
    $actor = User::factory()->employee()->create();
    atSetOverride($actor, 'users.edit', true);
    $admin = User::factory()->admin()->create(['full_name' => 'مدير قبل التعديل']);
    $manager = User::factory()->branchManager()->create();
    Sanctum::actingAs($actor);

    expect($this->getJson('/api/me/permissions')->json('permissions')['permissions.manage'])->toBeFalse();

    $this->putJson("/api/users/{$admin->id}", ['full_name' => 'مدير بعد التعديل'])
        ->assertOk()
        ->assertJsonPath('user.full_name', 'مدير بعد التعديل')
        ->assertJsonPath('user.role', 'admin');
    $this->putJson("/api/users/{$manager->id}", ['full_name' => 'مدير فرع معدّل'])
        ->assertOk()
        ->assertJsonPath('user.role', 'branch_manager');

    // The sensitive sub-actions keep their own guard: no role,
    // password or phone change without إدارة الصلاحيات.
    $this->putJson("/api/users/{$admin->id}", ['role' => 'employee'])->assertForbidden();
    $this->putJson("/api/users/{$admin->id}", ['password' => 'hacked12345'])->assertForbidden();
    $this->putJson("/api/users/{$admin->id}", ['phone' => '777000333'])->assertForbidden();
    expect($admin->fresh()->role->value)->toBe('admin');
});

test('users.activate alone suspends and activates a non-protected admin, and another admin denied permissions.manage can too', function () {
    $actor = User::factory()->employee()->create();
    atSetOverride($actor, 'users.activate', true);
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($actor);

    // Ahmed's exact complaint: suspending a non-protected admin
    // must not demand إدارة الصلاحيات.
    $this->patchJson("/api/users/{$admin->id}/suspend")
        ->assertOk()
        ->assertJsonPath('user.status', 'suspended');
    $this->patchJson("/api/users/{$admin->id}/activate")
        ->assertOk()
        ->assertJsonPath('user.status', 'active');

    // Another system admin whose إدارة الصلاحيات was withheld
    // still holds users.activate by default, so he can suspend a
    // non-protected admin as well.
    $otherAdmin = User::factory()->admin()->create();
    atSetOverride($otherAdmin, 'permissions.manage', false);
    Sanctum::actingAs($otherAdmin->fresh());
    $this->patchJson("/api/users/{$admin->id}/suspend")->assertOk();
    expect($admin->fresh()->status->value)->toBe('suspended');
});

test('users.delete and employees.edit/delete act on a non-protected admin and his profile', function () {
    // Employee profiles stay branch-scoped (admin any branch,
    // branch manager his own), so the actor is a branch manager
    // granted employees.delete on top of his defaults, and the
    // admin's profile sits in his branch.
    $actor = User::factory()->branchManager()->create();
    atSetOverride($actor, 'users.delete', true);
    atSetOverride($actor, 'employees.delete', true);
    $admin = User::factory()->admin()->create();
    $branchId = Employee::query()->where('user_id', $actor->id)->value('branch_id');
    $profile = Employee::factory()->create(['user_id' => $admin->id, 'branch_id' => $branchId]);
    $doomedAdmin = User::factory()->admin()->create();
    Sanctum::actingAs($actor);

    $this->putJson("/api/employees/{$profile->id}", ['employee_number' => 'EMP-ADMIN-1'])
        ->assertOk();
    expect($profile->fresh()->employee_number)->toBe('EMP-ADMIN-1');

    $this->deleteJson("/api/employees/{$profile->id}")->assertOk();
    expect(Employee::query()->find($profile->id))->toBeNull();

    $this->deleteJson("/api/users/{$doomedAdmin->id}")->assertOk();
    expect($doomedAdmin->fresh()->deleted_at)->not->toBeNull();
});

test('an explicit deny of the matching permission blocks the action on a non-protected admin', function () {
    $actor = User::factory()->admin()->create();
    atSetOverride($actor, 'users.edit', false);
    atSetOverride($actor, 'users.activate', false);
    atSetOverride($actor, 'users.delete', false);
    atSetOverride($actor, 'employees.edit', false);
    atSetOverride($actor, 'employees.delete', false);
    $admin = User::factory()->admin()->create(['full_name' => 'الاسم الأصلي']);
    $profile = Employee::factory()->create(['user_id' => $admin->id]);
    Sanctum::actingAs($actor->fresh());

    // Deny wins over the admin default, exactly as for any target.
    $this->putJson("/api/users/{$admin->id}", ['full_name' => 'معدّل'])->assertForbidden();
    $this->patchJson("/api/users/{$admin->id}/suspend")->assertForbidden();
    $this->patchJson("/api/users/{$admin->id}/activate")->assertForbidden();
    $this->deleteJson("/api/users/{$admin->id}")->assertForbidden();
    $this->putJson("/api/employees/{$profile->id}", ['employee_number' => 'EMP-X'])->assertForbidden();
    $this->deleteJson("/api/employees/{$profile->id}")->assertForbidden();

    $fresh = $admin->fresh();
    expect($fresh->full_name)->toBe('الاسم الأصلي')
        ->and($fresh->status->value)->toBe('active')
        ->and($fresh->deleted_at)->toBeNull()
        ->and($profile->fresh())->not->toBeNull();

});

test('a protected admin is blocked from every action by another holder of all the matching permissions', function () {
    $actor = User::factory()->branchManager()->create();
    foreach (['users.view', 'users.edit', 'users.activate', 'users.delete', 'employees.delete', 'permissions.manage'] as $code) {
        atSetOverride($actor, $code, true);
    }
    $admin = User::factory()->admin()->create([
        'full_name' => 'المدير المحمي',
        'is_protected' => true,
    ]);
    $branchId = Employee::query()->where('user_id', $actor->id)->value('branch_id');
    $profile = Employee::factory()->create(['user_id' => $admin->id, 'branch_id' => $branchId]);
    $passwordHash = $admin->password;
    $phone = $admin->phone;
    Sanctum::actingAs($actor);

    // Protected means protected from everything (2026-12-22):
    // even VIEWING the details is refused server-side on a direct
    // request, however many permissions he holds — user detail,
    // employee detail and permissions detail alike. Only the
    // is_protected flag in the lists stays visible, so the UI can
    // hide every button, details included.
    $this->getJson("/api/users/{$admin->id}")->assertForbidden();
    $this->getJson("/api/employees/{$profile->id}")->assertForbidden();
    $this->getJson("/api/admin/users/{$admin->id}/permissions")->assertForbidden();
    $employees = $this->getJson('/api/employees?per_page=100')->assertOk();
    $row = collect($employees->json('data'))->firstWhere('user_id', $admin->id);
    expect($row['user']['is_protected'])->toBeTrue();
    $users = $this->getJson('/api/users?per_page=100')->assertOk();
    expect(collect($users->json('data'))->firstWhere('id', $admin->id)['is_protected'])->toBeTrue();

    // Every mutation is refused too, including the protection
    // toggle itself (he is not an explicit-grant system admin).
    $this->putJson("/api/users/{$admin->id}", ['full_name' => 'مخترق'])->assertForbidden();
    $this->putJson("/api/users/{$admin->id}", ['password' => 'hacked12345'])->assertForbidden();
    $this->putJson("/api/users/{$admin->id}", ['phone' => '777000444'])->assertForbidden();
    $this->putJson("/api/users/{$admin->id}", ['role' => 'employee'])->assertForbidden();
    $this->putJson("/api/users/{$admin->id}", ['is_protected' => false])->assertForbidden();
    $this->patchJson("/api/users/{$admin->id}/suspend")->assertForbidden();
    $this->patchJson("/api/users/{$admin->id}/activate")->assertForbidden();
    $this->deleteJson("/api/users/{$admin->id}")->assertForbidden();
    $this->putJson("/api/admin/users/{$admin->id}/permissions", [
        'overrides' => ['users.edit' => false],
    ])->assertForbidden();
    $this->putJson("/api/employees/{$profile->id}", ['employee_number' => 'EMP-X'])->assertForbidden();
    $this->deleteJson("/api/employees/{$profile->id}")->assertForbidden();
    $this->patchJson("/api/users/{$admin->id}/protection", ['is_protected' => false])->assertForbidden();
    $this->patchJson("/api/users/{$admin->id}/protection", ['is_protected' => true])->assertForbidden();

    $fresh = $admin->fresh();
    expect($fresh->full_name)->toBe('المدير المحمي')
        ->and($fresh->status->value)->toBe('active')
        ->and($fresh->role->value)->toBe('admin')
        ->and($fresh->is_protected)->toBeTrue()
        ->and($fresh->password)->toBe($passwordHash)
        ->and($fresh->phone)->toBe($phone)
        ->and($fresh->deleted_at)->toBeNull()
        ->and($profile->fresh())->not->toBeNull();
    // The owner himself still sees all of his own details.
    Sanctum::actingAs($admin->fresh());
    $this->getJson("/api/users/{$admin->id}")->assertOk()
        ->assertJsonPath('user.is_protected', true);
    $this->getJson("/api/employees/{$profile->id}")->assertOk();
    $this->getJson("/api/admin/users/{$admin->id}/permissions")->assertOk();
});

test('is_protected flag is visible in lists to users.view and employees.view staff, details are owner-only, and toggle eligibility is unchanged', function () {
    $protected = User::factory()->admin()->create(['is_protected' => true]);
    $plain = User::factory()->admin()->create();

    // users.view only: the LIST carries the boolean (so the UI
    // hides every button), but the protected detail itself is
    // refused server-side; a non-protected detail opens normally.
    $viewer = User::factory()->employee()->create();
    atSetOverride($viewer, 'users.view', true);
    Sanctum::actingAs($viewer);

    $list = $this->getJson('/api/users?per_page=100')->assertOk();
    $rows = collect($list->json('data'))->keyBy('id');
    expect($rows[$protected->id]['is_protected'])->toBeTrue()
        ->and($rows[$plain->id]['is_protected'])->toBeFalse();
    $this->getJson("/api/users/{$protected->id}")->assertForbidden();
    $this->getJson("/api/users/{$plain->id}")->assertOk()
        ->assertJsonPath('user.is_protected', false);

    // The owner sees his own protected detail.
    Sanctum::actingAs($protected->fresh());
    $this->getJson("/api/users/{$protected->id}")->assertOk()
        ->assertJsonPath('user.is_protected', true);
    Sanctum::actingAs($viewer);

    // Visibility is not power: no toggle, and the eligibility
    // flag the UI uses for the protection control stays false.
    expect($this->getJson('/api/me/permissions')->json('can_manage_user_protection'))->toBeFalse();
    $this->patchJson("/api/users/{$plain->id}/protection", ['is_protected' => true])->assertForbidden();
    $this->getJson('/api/me')->assertOk()->assertJsonMissingPath('user.is_protected');

    // employees.view only (branch manager default): the employee
    // list carries it, the users list stays closed to him.
    $manager = User::factory()->branchManager()->create();
    $protectedProfile = Employee::factory()->create(['user_id' => $protected->id]);
    Sanctum::actingAs($manager);
    $employees = $this->getJson('/api/employees?per_page=100')->assertOk();
    $row = collect($employees->json('data'))->firstWhere('id', $protectedProfile->id);
    expect($row['user']['is_protected'])->toBeTrue();
    $this->getJson('/api/users')->assertForbidden();

    // A customer never receives the field.
    $customer = User::factory()->create();
    Sanctum::actingAs($customer);
    $this->getJson('/api/me')->assertOk()->assertJsonMissingPath('user.is_protected');
});

test('protection does not freeze its owner: a protected admin with grants works on others normally, deny still applies to him', function () {
    // Ahmed, 2026-12-22: the protected system admin himself can
    // edit and do anything on OTHER users when he holds the
    // explicit إدارة الصلاحيات grant and the other permissions.
    // Protection only blocks others from him; his own powers over
    // others follow his grants/denies like anyone else's.
    $protected = User::factory()->admin()->create(['is_protected' => true]);
    foreach (['permissions.manage', 'users.view', 'users.edit', 'users.activate'] as $code) {
        atSetOverride($protected, $code, true);
    }
    $other = User::factory()->admin()->create(['full_name' => 'قبل تعديل المحمي']);
    Sanctum::actingAs($protected->fresh());

    $this->getJson("/api/users/{$other->id}")->assertOk();
    $this->putJson("/api/users/{$other->id}", ['full_name' => 'بعد تعديل المحمي'])
        ->assertOk()
        ->assertJsonPath('user.full_name', 'بعد تعديل المحمي');
    $this->patchJson("/api/users/{$other->id}/suspend")->assertOk()
        ->assertJsonPath('user.status', 'suspended');
    $this->patchJson("/api/users/{$other->id}/activate")->assertOk()
        ->assertJsonPath('user.status', 'active');
    $this->getJson("/api/admin/users/{$other->id}/permissions")->assertOk();

    // His explicit deny still binds him like anyone: protection
    // gives him no bypass over his own denies.
    atSetOverride($protected, 'users.delete', false);
    Sanctum::actingAs($protected->fresh());
    $this->deleteJson("/api/users/{$other->id}")->assertForbidden();
    expect($other->fresh()->deleted_at)->toBeNull()
        ->and($protected->fresh()->is_protected)->toBeTrue();
});

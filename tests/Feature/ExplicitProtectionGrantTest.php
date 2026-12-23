<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function epSetManageOverride(User $user, ?bool $granted): void
{
    if ($granted === null) {
        DB::table('user_permissions')
            ->where('user_id', $user->id)
            ->where('permission_code', 'permissions.manage')
            ->delete();

        return;
    }

    DB::table('user_permissions')->updateOrInsert(
        ['user_id' => $user->id, 'permission_code' => 'permissions.manage'],
        ['granted' => $granted, 'created_at' => now(), 'updated_at' => now()],
    );
}

function epCreateUserPayload(array $overrides = []): array
{
    return array_merge([
        'full_name' => 'مستخدم جديد',
        'phone' => '777'.random_int(100000, 999999),
        'password' => 'password123',
        'gender' => 'male',
        'identity_type' => 'national_id',
        'identity_number' => (string) random_int(1000000000, 1999999999),
        'identity_front_image' => 'identity/2026/12/'.Str::uuid().'.jpg',
        'identity_back_image' => 'identity/2026/12/'.Str::uuid().'.jpg',
        'identity_expiry_date' => '2030-01-01',
        'role' => 'customer',
        'status' => 'active',
    ], $overrides);
}

test('a plain admin with only the role default cannot use protection, sees the flag in the users list, and cannot view a protected detail', function () {
    $plainAdmin = User::factory()->admin()->create();
    $protectedAdmin = User::factory()->admin()->create(['is_protected' => true]);
    $target = User::factory()->create();

    // Effective إدارة الصلاحيات is his by admin default — and that
    // is explicitly NOT enough for protection.
    expect(app(PermissionService::class)->has($plainAdmin, 'permissions.manage'))->toBeTrue()
        ->and(app(PermissionService::class)->canUseUserProtection($plainAdmin))->toBeFalse();

    Sanctum::actingAs($plainAdmin);

    $mine = $this->getJson('/api/me/permissions')->assertOk();
    expect($mine->json('permissions')['permissions.manage'])->toBeTrue()
        ->and($mine->json('can_manage_user_protection'))->toBeFalse();

    // The flag stays visible in the users LIST (2026-12-22) so
    // the UI hides every button, details included — but the
    // protected detail itself is refused server-side to anyone
    // but its owner. His own profile (/me) still omits the flag,
    // and visibility grants no toggle power (below).
    $this->getJson('/api/me')->assertOk()->assertJsonMissingPath('user.is_protected');
    $this->getJson("/api/users/{$protectedAdmin->id}")->assertForbidden();
    $this->getJson("/api/users/{$plainAdmin->id}")->assertOk()
        ->assertJsonPath('user.is_protected', false);
    $list = $this->getJson('/api/users?per_page=100')->assertOk();
    foreach ($list->json('data') as $row) {
        expect($row)->toHaveKey('is_protected')
            ->and($row['is_protected'])->toBeBool();
    }
    expect(collect($list->json('data'))->firstWhere('id', $protectedAdmin->id)['is_protected'])->toBeTrue();

    // Every toggle path blocked — including no-op toggles, so the
    // endpoint cannot be used as an oracle for who is protected:
    // the answer is the same 403 for protected and unprotected.
    $this->patchJson("/api/users/{$plainAdmin->id}/protection", ['is_protected' => true])->assertForbidden();
    $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => true])->assertForbidden();
    $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => false])->assertForbidden();
    $this->patchJson("/api/users/{$protectedAdmin->id}/protection", ['is_protected' => true])->assertForbidden();
    $this->patchJson("/api/users/{$protectedAdmin->id}/protection", ['is_protected' => false])->assertForbidden();

    // Edit-form and create-born-protected paths blocked too.
    $this->putJson("/api/users/{$plainAdmin->id}", ['is_protected' => true])->assertForbidden();
    $this->putJson("/api/users/{$target->id}", ['is_protected' => true])->assertForbidden();
    $this->postJson('/api/users', epCreateUserPayload(['is_protected' => true]))->assertForbidden();

    expect($plainAdmin->fresh()->is_protected)->toBeFalse()
        ->and($target->fresh()->is_protected)->toBeFalse()
        ->and($protectedAdmin->fresh()->is_protected)->toBeTrue()
        ->and(User::query()->where('is_protected', true)->count())->toBe(1);

    // Ordinary admin work is untouched: he can still edit an
    // EMPLOYEE and activate/suspend (split permissions preserved).
    // Editing this customer's personal data is refused since
    // 2026-12-23 (customer privacy), which is a different guard.
    // Mutation responses still omit the field for a non-explicit
    // viewer.
    $this->putJson("/api/users/{$target->id}", ['full_name' => 'اسم معدّل'])
        ->assertForbidden();
    $employee = User::factory()->employee()->create();
    $this->putJson("/api/users/{$employee->id}", ['full_name' => 'اسم معدّل'])
        ->assertOk()->assertJsonMissingPath('user.is_protected');
    $this->patchJson("/api/users/{$target->id}/suspend")
        ->assertOk()->assertJsonMissingPath('user.is_protected');
    $this->patchJson("/api/users/{$target->id}/activate")->assertOk();
});

test('an explicitly granted system admin can use and see protection, and born-protected creation is refused until the grant exists', function () {
    $mainAdmin = User::factory()->admin()->create();
    epSetManageOverride($mainAdmin, true);
    $target = User::factory()->create();
    // The person being protected must hold إدارة الصلاحيات by
    // explicit personal grant too.
    epSetManageOverride($target, true);

    expect(app(PermissionService::class)->canUseUserProtection($mainAdmin))->toBeTrue();

    Sanctum::actingAs($mainAdmin);
    expect($this->getJson('/api/me/permissions')->assertOk()->json('can_manage_user_protection'))->toBeTrue();
    $this->getJson('/api/me')->assertOk()->assertJsonPath('user.is_protected', false);
    $this->getJson("/api/users/{$target->id}")->assertOk()
        ->assertJsonPath('user.is_protected', false);

    $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => true])
        ->assertOk()->assertJsonPath('user.is_protected', true);

    // A brand-new account cannot hold the explicit grant yet, so
    // born-protected creation is refused and nobody is created:
    // create unprotected, grant إدارة الصلاحيات, then protect.
    $countBefore = User::query()->count();
    $this->postJson('/api/users', epCreateUserPayload(['is_protected' => true]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('is_protected');
    expect(User::query()->count())->toBe($countBefore);

    $created = $this->postJson('/api/users', epCreateUserPayload())
        ->assertCreated()->assertJsonPath('user.is_protected', false);
    $createdUser = User::query()->find($created->json('user.id'));
    epSetManageOverride($createdUser, true);
    $this->patchJson("/api/users/{$createdUser->id}/protection", ['is_protected' => true])
        ->assertOk()->assertJsonPath('user.is_protected', true);

    // Protecting himself, then stopping it himself, still works.
    $this->patchJson("/api/users/{$mainAdmin->id}/protection", ['is_protected' => true])
        ->assertOk()->assertJsonPath('user.is_protected', true);
    $this->patchJson("/api/users/{$mainAdmin->id}/protection", ['is_protected' => false])
        ->assertOk()->assertJsonPath('user.is_protected', false);
});

test('a non-admin explicit holder and a job-granted admin still cannot use or see protection', function () {
    $holder = User::factory()->employee()->create();
    epSetManageOverride($holder, true);

    $jobAdmin = User::factory()->admin()->create();
    $profile = Employee::factory()->create(['user_id' => $jobAdmin->id]);
    DB::table('job_permissions')->insert([
        'job_id' => $profile->job_id,
        'permission_code' => 'permissions.manage',
        'granted' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $target = User::factory()->create();

    foreach ([$holder, $jobAdmin] as $actor) {
        expect(app(PermissionService::class)->has($actor->fresh(), 'permissions.manage'))->toBeTrue()
            ->and(app(PermissionService::class)->canUseUserProtection($actor->fresh()))->toBeFalse();

        Sanctum::actingAs($actor->fresh());
        expect($this->getJson('/api/me/permissions')->assertOk()->json('can_manage_user_protection'))->toBeFalse();
        $this->getJson('/api/me')->assertOk()->assertJsonMissingPath('user.is_protected');
        $this->patchJson("/api/users/{$actor->id}/protection", ['is_protected' => true])->assertForbidden();
        $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => true])->assertForbidden();
    }

    expect($target->fresh()->is_protected)->toBeFalse();
});

test('a plain admin cannot mint the explicit grant for himself or a puppet, nor deny it to the main admin', function () {
    $mainAdmin = User::factory()->admin()->create();
    epSetManageOverride($mainAdmin, true);
    $plainAdmin = User::factory()->admin()->create();
    $puppetAdmin = User::factory()->admin()->create();
    $deniedAdmin = User::factory()->admin()->create();
    epSetManageOverride($deniedAdmin, false);

    Sanctum::actingAs($plainAdmin);

    // Self-grant: effective permissions would not rise (admin
    // default), so the no-self-raise rule alone would allow this.
    $this->putJson("/api/admin/users/{$plainAdmin->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertForbidden();
    // Grant a puppet, deny the main admin, clear another's deny.
    $this->putJson("/api/admin/users/{$puppetAdmin->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertForbidden();
    $this->putJson("/api/admin/users/{$mainAdmin->id}/permissions", [
        'overrides' => ['permissions.manage' => false],
    ])->assertForbidden();
    $this->putJson("/api/admin/users/{$deniedAdmin->id}/permissions", [
        'overrides' => ['permissions.manage' => null],
    ])->assertForbidden();

    expect(app(PermissionService::class)->canUseUserProtection($plainAdmin->fresh()))->toBeFalse()
        ->and(app(PermissionService::class)->canUseUserProtection($puppetAdmin->fresh()))->toBeFalse()
        ->and(app(PermissionService::class)->canUseUserProtection($mainAdmin->fresh()))->toBeTrue()
        ->and(app(PermissionService::class)->has($deniedAdmin->fresh(), 'permissions.manage'))->toBeFalse();

    // The explicit holder can grant it by name — and only then does
    // the new admin gain protection.
    Sanctum::actingAs($mainAdmin);
    $this->putJson("/api/admin/users/{$plainAdmin->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertOk();

    Sanctum::actingAs($plainAdmin->fresh());
    expect($this->getJson('/api/me/permissions')->assertOk()->json('can_manage_user_protection'))->toBeTrue();
    $this->patchJson("/api/users/{$plainAdmin->id}/protection", ['is_protected' => true])->assertOk();
});

test('an owner who lost the explicit grant cannot stop protection, and nobody else can either', function () {
    $owner = User::factory()->admin()->create(['is_protected' => true]);
    epSetManageOverride($owner, true);
    $otherExplicit = User::factory()->admin()->create();
    epSetManageOverride($otherExplicit, true);

    // The owner gives the grant up himself (lowering his own row).
    Sanctum::actingAs($owner);
    $this->putJson("/api/admin/users/{$owner->id}/permissions", [
        'overrides' => ['permissions.manage' => null],
    ])->assertOk();

    // Now he cannot stop his own protection on any path, cannot
    // see the field, and cannot re-grant himself the explicit row.
    $this->patchJson("/api/users/{$owner->id}/protection", ['is_protected' => false])->assertForbidden();
    $this->putJson("/api/users/{$owner->id}", ['is_protected' => false])->assertForbidden();
    $this->getJson('/api/me')->assertOk()->assertJsonMissingPath('user.is_protected');
    $this->putJson("/api/admin/users/{$owner->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertForbidden();

    // Another explicit admin still cannot strip it or edit him:
    // protected-account immutability is preserved.
    Sanctum::actingAs($otherExplicit);
    $this->patchJson("/api/users/{$owner->id}/protection", ['is_protected' => false])->assertForbidden();
    $this->putJson("/api/users/{$owner->id}", ['is_protected' => false])->assertForbidden();
    $this->putJson("/api/users/{$owner->id}", ['full_name' => 'اسم مخترق'])->assertForbidden();
    $this->putJson("/api/admin/users/{$owner->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertForbidden();

    expect($owner->fresh()->is_protected)->toBeTrue();
});

test('an explicit deny removes protection power and visibility, and a job deny cannot strip an explicit holder', function () {
    $admin = User::factory()->admin()->create();
    epSetManageOverride($admin, true);
    $profile = Employee::factory()->create(['user_id' => $admin->id]);
    $target = User::factory()->create();
    epSetManageOverride($target, true);

    // Job deny vs personal explicit grant: the personal grant wins
    // (existing precedence), so protection stays his.
    DB::table('job_permissions')->insert([
        'job_id' => $profile->job_id,
        'permission_code' => 'permissions.manage',
        'granted' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(app(PermissionService::class)->canUseUserProtection($admin->fresh()))->toBeTrue();

    Sanctum::actingAs($admin->fresh());
    $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => true])->assertOk();

    // Explicit per-user deny: deny wins over everything.
    epSetManageOverride($admin, false);
    expect(app(PermissionService::class)->has($admin->fresh(), 'permissions.manage'))->toBeFalse()
        ->and(app(PermissionService::class)->canUseUserProtection($admin->fresh()))->toBeFalse();

    Sanctum::actingAs($admin->fresh());
    $this->getJson('/api/me')->assertOk()->assertJsonMissingPath('user.is_protected');
    $this->patchJson("/api/users/{$admin->id}/protection", ['is_protected' => true])->assertForbidden();
    $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => false])->assertForbidden();
    expect($target->fresh()->is_protected)->toBeTrue();
});

test('is_protected is visible read-only in the employee list for employees.view staff, and stays hidden in activity logs for non-explicit viewers', function () {
    $mainAdmin = User::factory()->admin()->create();
    epSetManageOverride($mainAdmin, true);
    $plainAdmin = User::factory()->admin()->create();
    $employee = User::factory()->employee()->create();
    epSetManageOverride($employee, true);

    Sanctum::actingAs($mainAdmin);
    $this->patchJson("/api/users/{$employee->id}/protection", ['is_protected' => true])->assertOk();

    // Explicit holder sees it in both surfaces.
    $employees = $this->getJson('/api/employees?per_page=100')->assertOk();
    $row = collect($employees->json('data'))->firstWhere('user_id', $employee->id);
    expect($row['user']['is_protected'])->toBeTrue();

    $logs = $this->getJson('/api/admin/activity-logs?action=admin.user_protection_changed')->assertOk();
    expect(collect($logs->json('data'))->pluck('new_values.is_protected'))->toContain(true);

    // Plain admin (employees.view by default) sees the read-only
    // flag in the employee list, but not the audit values.
    Sanctum::actingAs($plainAdmin);
    $employees = $this->getJson('/api/employees?per_page=100')->assertOk();
    $plainRow = collect($employees->json('data'))->firstWhere('user_id', $employee->id);
    expect($plainRow['user']['is_protected'])->toBeTrue();
    foreach ($employees->json('data') as $employeeRow) {
        if (is_array($employeeRow['user'] ?? null)) {
            expect($employeeRow['user'])->toHaveKey('is_protected');
        }
    }

    $logs = $this->getJson('/api/admin/activity-logs?per_page=100')->assertOk();
    foreach ($logs->json('data') as $log) {
        expect($log['old_values'] ?? [])->not->toHaveKey('is_protected')
            ->and($log['new_values'] ?? [])->not->toHaveKey('is_protected');
    }
});

test('migration grants the explicit row to current admins who were not explicitly denied', function () {
    $plainAdmin = User::factory()->admin()->create();
    $explicitAdmin = User::factory()->admin()->create();
    epSetManageOverride($explicitAdmin, true);
    $deniedAdmin = User::factory()->admin()->create();
    epSetManageOverride($deniedAdmin, false);
    $jobDeniedAdmin = User::factory()->admin()->create();
    $profile = Employee::factory()->create(['user_id' => $jobDeniedAdmin->id]);
    DB::table('job_permissions')->insert([
        'job_id' => $profile->job_id,
        'permission_code' => 'permissions.manage',
        'granted' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $employee = User::factory()->employee()->create();
    $deletedAdmin = User::factory()->admin()->create();
    $deletedAdmin->delete();

    $migration = require database_path('migrations/2026_12_22_000001_grant_permissions_manage_explicitly_to_current_admins.php');
    $migration->up();
    $migration->up(); // idempotent

    $grantOf = fn (User $user) => DB::table('user_permissions')
        ->where('user_id', $user->id)
        ->where('permission_code', 'permissions.manage')
        ->value('granted');

    expect((bool) $grantOf($plainAdmin))->toBeTrue()
        ->and((bool) $grantOf($explicitAdmin))->toBeTrue()
        ->and((bool) $grantOf($deniedAdmin))->toBeFalse()
        ->and($grantOf($jobDeniedAdmin))->toBeNull()
        ->and($grantOf($employee))->toBeNull()
        ->and($grantOf($deletedAdmin))->toBeNull()
        ->and(DB::table('user_permissions')
            ->where('user_id', $explicitAdmin->id)
            ->where('permission_code', 'permissions.manage')
            ->count())->toBe(1);

    // After the migration the previously plain admin retains
    // protection; the denied admin still has none.
    expect(app(PermissionService::class)->canUseUserProtection($plainAdmin->fresh()))->toBeTrue()
        ->and(app(PermissionService::class)->canUseUserProtection($deniedAdmin->fresh()))->toBeFalse()
        ->and(app(PermissionService::class)->canUseUserProtection($jobDeniedAdmin->fresh()))->toBeFalse();

    Sanctum::actingAs($plainAdmin->fresh());
    $this->patchJson("/api/users/{$plainAdmin->id}/protection", ['is_protected' => true])->assertOk();
});

<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Permissions\Domain\PermissionCatalog;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function grantExplicitManageTo(User $user): void
{
    DB::table('user_permissions')->updateOrInsert(
        ['user_id' => $user->id, 'permission_code' => 'permissions.manage'],
        ['granted' => true, 'created_at' => now(), 'updated_at' => now()],
    );
}

function staffWithBranch(string $state = 'employee'): User
{
    $user = User::factory()->{$state}()->create();
    Employee::factory()->create(['user_id' => $user->id]);

    return $user;
}

test('permissions.manage is in the catalog and granted to no role by default', function () {
    expect(PermissionCatalog::all()['permissions.manage']['label'])->toBe('إدارة الصلاحيات');

    foreach (PermissionCatalog::roleDefaults() as $role => $codes) {
        expect($codes)->not->toContain('permissions.manage');
    }

    $this->assertDatabaseHas('permissions', [
        'code' => 'permissions.manage',
        'label_ar' => 'إدارة الصلاحيات',
    ]);
    expect(DB::table('role_permissions')->where('permission_code', 'permissions.manage')->count())->toBe(0);
});

test('non-holder staff cannot view or edit any permission surface', function () {
    $employee = staffWithBranch();
    $target = staffWithBranch();
    Sanctum::actingAs($employee);

    $this->getJson('/api/admin/permissions')->assertForbidden();
    $this->getJson("/api/admin/users/{$target->id}/permissions")->assertForbidden();
    $this->putJson("/api/admin/users/{$target->id}/permissions", [
        'overrides' => ['shipments.view' => false],
    ])->assertForbidden();
    $this->getJson('/api/admin/roles/employee/permissions')->assertForbidden();
    $this->putJson('/api/admin/roles/employee/permissions', [
        'permissions' => ['employee.self'],
    ])->assertForbidden();
    $jobId = Employee::query()->where('user_id', $target->id)->value('job_id');
    $this->getJson("/api/admin/jobs/{$jobId}/permissions")->assertForbidden();
    $this->putJson("/api/admin/jobs/{$jobId}/permissions", [
        'overrides' => ['shipments.view' => false],
    ])->assertForbidden();
});

test('settings.manage alone no longer opens permission management', function () {
    $admin = User::factory()->admin()->create();
    $employee = staffWithBranch();

    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/users/{$employee->id}/permissions", [
        'overrides' => ['settings.manage' => true],
    ])->assertOk();

    Sanctum::actingAs($employee->fresh());
    $this->getJson('/api/admin/permissions')->assertForbidden();
});

test('admin grants permissions.manage to an employee who can then manage others, and revoking closes it', function () {
    $admin = User::factory()->admin()->create();
    grantExplicitManageTo($admin);
    $holder = staffWithBranch();
    $target = staffWithBranch();

    Sanctum::actingAs($admin);
    $this->getJson('/api/admin/permissions')->assertOk()
        ->assertJsonFragment(['code' => 'permissions.manage', 'label_ar' => 'إدارة الصلاحيات', 'group' => 'الإشراف']);

    $granted = $this->putJson("/api/admin/users/{$holder->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertOk();
    expect($granted->json('effective')['permissions.manage'])->toBeTrue();

    Sanctum::actingAs($holder->fresh());
    $this->getJson('/api/admin/permissions')->assertOk();
    $this->getJson("/api/admin/users/{$target->id}/permissions")->assertOk();
    $edited = $this->putJson("/api/admin/users/{$target->id}/permissions", [
        'overrides' => ['shipments.view' => false],
    ])->assertOk();
    expect($edited->json('effective')['shipments.view'])->toBeFalse();
    $this->getJson('/api/admin/roles/courier/permissions')->assertOk();
    $this->putJson('/api/admin/roles/courier/permissions', [
        'permissions' => ['courier.self', 'shipments.deliver', 'shipments.view'],
    ])->assertOk();

    // Admin withholds it again: every surface closes.
    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/users/{$holder->id}/permissions", [
        'overrides' => ['permissions.manage' => false],
    ])->assertOk();

    Sanctum::actingAs($holder->fresh());
    $this->getJson('/api/admin/permissions')->assertForbidden();
    $this->putJson("/api/admin/users/{$target->id}/permissions", [
        'overrides' => ['shipments.view' => true],
    ])->assertForbidden();
});

test('a non-admin holder cannot escalate: no granting permissions.manage and no self/job/own-role edits, but ordinary overrides of a non-protected admin are his to deny', function () {
    $admin = User::factory()->admin()->create();
    grantExplicitManageTo($admin);
    $holder = staffWithBranch();
    $target = staffWithBranch();

    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/users/{$holder->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertOk();

    Sanctum::actingAs($holder->fresh());

    // Cannot spread or revoke إدارة الصلاحيات itself.
    $this->putJson("/api/admin/users/{$target->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertForbidden();
    $targetJobId = Employee::query()->where('user_id', $target->id)->value('job_id');
    $this->putJson("/api/admin/jobs/{$targetJobId}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertForbidden();
    $this->putJson('/api/admin/roles/courier/permissions', [
        'permissions' => ['courier.self', 'permissions.manage'],
    ])->assertForbidden();

    // Cannot edit himself, his own job, or his own role defaults.
    $this->putJson("/api/admin/users/{$holder->id}/permissions", [
        'overrides' => ['prices.manage' => true],
    ])->assertForbidden();
    $holderJobId = Employee::query()->where('user_id', $holder->id)->value('job_id');
    $this->putJson("/api/admin/jobs/{$holderJobId}/permissions", [
        'overrides' => ['prices.manage' => true],
    ])->assertForbidden();
    $this->putJson('/api/admin/roles/employee/permissions', [
        'permissions' => ['employee.self', 'prices.manage'],
    ])->assertForbidden();

    // No blanket admin-target restriction (Ahmed, 2026-12-22): a
    // non-protected admin's ordinary overrides can be denied by a
    // permissions.manage holder like anyone else's. The
    // permissions.manage row itself stays explicit-holder only.
    $denied = $this->putJson("/api/admin/users/{$admin->id}/permissions", [
        'overrides' => ['shipments.view' => false],
    ])->assertOk();
    expect($denied->json('effective')['shipments.view'])->toBeFalse();
    $this->putJson("/api/admin/users/{$admin->id}/permissions", [
        'overrides' => ['permissions.manage' => false],
    ])->assertForbidden();

    // Nothing was written by the refused attempts.
    expect(DB::table('user_permissions')
        ->where('user_id', $target->id)
        ->where('permission_code', 'permissions.manage')
        ->exists())->toBeFalse()
        ->and(DB::table('role_permissions')
            ->where('permission_code', 'permissions.manage')
            ->exists())->toBeFalse();
});

test('permissions.manage migration backfills the catalog row idempotently', function () {
    DB::table('permissions')->where('code', 'permissions.manage')->delete();

    $migration = require database_path('migrations/2026_12_21_230000_add_permissions_manage_permission.php');
    $migration->up();
    $migration->up();

    $this->assertDatabaseHas('permissions', [
        'code' => 'permissions.manage',
        'label_ar' => 'إدارة الصلاحيات',
    ]);
    expect(DB::table('permissions')->where('code', 'permissions.manage')->count())->toBe(1);
});

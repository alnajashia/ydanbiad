<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const PTG_MESSAGE = 'لا يمكن حماية هذا المستخدم لأنه لا يملك صلاحية إدارة الصلاحيات. فعّل له صلاحية إدارة الصلاحيات أولاً، ثم حاول حماية حسابه مجدداً.';

function ptgSetManageOverride(User $user, ?bool $granted): void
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

function ptgQualifiedAdmin(): User
{
    $admin = User::factory()->admin()->create();
    ptgSetManageOverride($admin, true);

    return $admin;
}

function ptgCreateUserPayload(array $overrides = []): array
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

/**
 * Every enabling path must refuse with the same 422 contract:
 * message + errors.is_protected[0], both the exact Arabic text.
 */
function ptgAssertTargetRefused($response): void
{
    $response->assertUnprocessable()
        ->assertJsonPath('message', PTG_MESSAGE)
        ->assertJsonPath('errors.is_protected.0', PTG_MESSAGE);
}

test('a qualified admin cannot protect a target without the explicit grant on any write path', function () {
    $admin = ptgQualifiedAdmin();
    // Admin target: إدارة الصلاحيات is effectively his by the admin
    // role default, but he was never granted it personally.
    $target = User::factory()->admin()->create();
    expect(app(PermissionService::class)->has($target, 'permissions.manage'))->toBeTrue()
        ->and(app(PermissionService::class)->hasExplicitPermissionsManageGrant($target))->toBeFalse();

    Sanctum::actingAs($admin);

    ptgAssertTargetRefused(
        $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => true])
    );
    ptgAssertTargetRefused(
        $this->putJson("/api/users/{$target->id}", ['is_protected' => true])
    );
    ptgAssertTargetRefused(
        $this->patchJson("/api/users/{$target->id}", ['is_protected' => '1'])
    );

    // Born-protected creation: a new account cannot hold the grant
    // yet, so it is refused and nobody is created.
    $payload = ptgCreateUserPayload(['is_protected' => true]);
    ptgAssertTargetRefused($this->postJson('/api/users', $payload));
    expect(User::query()->where('phone', $payload['phone'])->exists())->toBeFalse()
        ->and($target->fresh()->is_protected)->toBeFalse();

    // Unrelated edits of the same unprotected target still work.
    $this->putJson("/api/users/{$target->id}", ['full_name' => 'اسم معدّل'])->assertOk();
});

test('after granting the target إدارة الصلاحيات explicitly, protection succeeds on every path', function () {
    $admin = ptgQualifiedAdmin();
    $target = User::factory()->admin()->create();
    $editTarget = User::factory()->employee()->create();

    Sanctum::actingAs($admin);

    ptgAssertTargetRefused(
        $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => true])
    );

    // Grant by name through the real permissions endpoint, exactly
    // as the error message instructs, then retry.
    $this->putJson("/api/admin/users/{$target->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertOk();
    $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => true])
        ->assertOk()->assertJsonPath('user.is_protected', true);

    // Edit-form path with a non-admin target: the explicit personal
    // grant is the requirement, not the admin role.
    ptgAssertTargetRefused(
        $this->putJson("/api/users/{$editTarget->id}", ['is_protected' => true])
    );
    $this->putJson("/api/admin/users/{$editTarget->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertOk();
    $this->putJson("/api/users/{$editTarget->id}", ['is_protected' => true])
        ->assertOk()->assertJsonPath('user.is_protected', true);

    // Creation remedy: create unprotected, grant, then protect.
    $created = $this->postJson('/api/users', ptgCreateUserPayload())
        ->assertCreated()->assertJsonPath('user.is_protected', false);
    $createdId = $created->json('user.id');
    ptgAssertTargetRefused(
        $this->patchJson("/api/users/{$createdId}/protection", ['is_protected' => true])
    );
    $this->putJson("/api/admin/users/{$createdId}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertOk();
    $this->patchJson("/api/users/{$createdId}/protection", ['is_protected' => true])
        ->assertOk()->assertJsonPath('user.is_protected', true);
});

test('job-only and role-only grants do not qualify the target', function () {
    $admin = ptgQualifiedAdmin();

    // Job grant: effective, but not personal.
    $jobTarget = User::factory()->employee()->create();
    $profile = Employee::factory()->create(['user_id' => $jobTarget->id]);
    DB::table('job_permissions')->insert([
        'job_id' => $profile->job_id,
        'permission_code' => 'permissions.manage',
        'granted' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Role grant written straight to the table (the API refuses to
    // put permissions.manage on a role): effective, not personal.
    DB::table('role_permissions')->insertOrIgnore([
        'role' => 'employee',
        'permission_code' => 'permissions.manage',
    ]);
    $roleTarget = User::factory()->employee()->create();

    foreach ([$jobTarget, $roleTarget] as $target) {
        expect(app(PermissionService::class)->has($target->fresh(), 'permissions.manage'))->toBeTrue()
            ->and(app(PermissionService::class)->hasExplicitPermissionsManageGrant($target->fresh()))->toBeFalse();
    }

    Sanctum::actingAs($admin);
    foreach ([$jobTarget, $roleTarget] as $target) {
        ptgAssertTargetRefused(
            $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => true])
        );
        ptgAssertTargetRefused(
            $this->putJson("/api/users/{$target->id}", ['is_protected' => true])
        );
        expect($target->fresh()->is_protected)->toBeFalse();
    }
});

test('an explicitly denied target is refused, and denying a granted target revokes eligibility', function () {
    $admin = ptgQualifiedAdmin();
    $denied = User::factory()->admin()->create();
    ptgSetManageOverride($denied, false);
    $grantedThenDenied = User::factory()->admin()->create();
    ptgSetManageOverride($grantedThenDenied, true);

    Sanctum::actingAs($admin);

    ptgAssertTargetRefused(
        $this->patchJson("/api/users/{$denied->id}/protection", ['is_protected' => true])
    );
    ptgAssertTargetRefused(
        $this->putJson("/api/users/{$denied->id}", ['is_protected' => true])
    );

    // Deny wins: once the explicit row becomes a deny, the same
    // target who was eligible a moment ago is refused.
    $this->putJson("/api/admin/users/{$grantedThenDenied->id}/permissions", [
        'overrides' => ['permissions.manage' => false],
    ])->assertOk();
    ptgAssertTargetRefused(
        $this->patchJson("/api/users/{$grantedThenDenied->id}/protection", ['is_protected' => true])
    );

    expect($denied->fresh()->is_protected)->toBeFalse()
        ->and($grantedThenDenied->fresh()->is_protected)->toBeFalse();
});

test('an unqualified actor still gets 403, never the 422 target message', function () {
    $plainAdmin = User::factory()->admin()->create();
    $target = User::factory()->create();

    Sanctum::actingAs($plainAdmin);
    $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => true])
        ->assertForbidden()
        ->assertJsonMissingPath('errors.is_protected');
    $this->putJson("/api/users/{$target->id}", ['is_protected' => true])->assertForbidden();
    $this->postJson('/api/users', ptgCreateUserPayload(['is_protected' => true]))
        ->assertForbidden();
    expect($target->fresh()->is_protected)->toBeFalse();
});

test('losing the grant after protection does not block no-op echoes, own edits, or disabling by the qualified owner', function () {
    $owner = ptgQualifiedAdmin();
    Sanctum::actingAs($owner);
    $this->patchJson("/api/users/{$owner->id}/protection", ['is_protected' => true])
        ->assertOk()->assertJsonPath('user.is_protected', true);

    // Disabling by the qualified owner is untouched by the target
    // rule, and re-enabling works while he holds the grant.
    $this->patchJson("/api/users/{$owner->id}/protection", ['is_protected' => false])
        ->assertOk()->assertJsonPath('user.is_protected', false);
    $this->patchJson("/api/users/{$owner->id}/protection", ['is_protected' => true])
        ->assertOk();

    // Simulate the grant disappearing while protection is on
    // (direct row removal; the API paths for that are guarded
    // elsewhere). Only the enabling transition is checked, so the
    // owner's unrelated edit and an echoed is_protected=true are
    // not blocked merely because he no longer holds the grant.
    ptgSetManageOverride($owner, null);
    $this->putJson("/api/users/{$owner->id}", ['full_name' => 'اسمي', 'is_protected' => true])
        ->assertOk()
        ->assertJsonPath('user.full_name', 'اسمي');
    expect($owner->fresh()->is_protected)->toBeTrue();

    // But a fresh enabling transition for someone else without the
    // grant is still refused for a qualified actor.
    $admin = ptgQualifiedAdmin();
    $target = User::factory()->create();
    Sanctum::actingAs($admin);
    ptgAssertTargetRefused(
        $this->patchJson("/api/users/{$target->id}/protection", ['is_protected' => true])
    );
});

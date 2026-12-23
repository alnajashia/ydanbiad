<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Permissions\Domain\PermissionCatalog;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function denyUserPermission(User $user, string $code): void
{
    DB::table('user_permissions')->updateOrInsert(
        ['user_id' => $user->id, 'permission_code' => $code],
        ['granted' => false, 'created_at' => now(), 'updated_at' => now()],
    );
}

function grantExplicitManage(User $user): void
{
    DB::table('user_permissions')->updateOrInsert(
        ['user_id' => $user->id, 'permission_code' => 'permissions.manage'],
        ['granted' => true, 'created_at' => now(), 'updated_at' => now()],
    );
}

function validAdminCreatePayload(array $overrides = []): array
{
    return array_merge([
        'full_name' => 'مدير جديد',
        'phone' => '777'.random_int(100000, 999999),
        'password' => 'password123',
        'gender' => 'male',
        'identity_type' => 'national_id',
        'identity_number' => (string) random_int(1000000000, 1999999999),
        'identity_front_image' => 'identity/2026/12/'.Str::uuid().'.jpg',
        'identity_back_image' => 'identity/2026/12/'.Str::uuid().'.jpg',
        'identity_expiry_date' => '2030-01-01',
        'role' => 'admin',
        'status' => 'active',
    ], $overrides);
}

test('an admin explicitly denied settings and permissions is blocked from settings, permissions and SMS, while a normal admin is unaffected', function () {
    $mainAdmin = User::factory()->admin()->create();
    $secondAdmin = User::factory()->admin()->create();
    $target = User::factory()->employee()->create();

    // Ahmed's exact flow: the main admin withholds both permissions
    // from the other admin through the permissions API.
    grantExplicitManage($mainAdmin);
    Sanctum::actingAs($mainAdmin);
    $this->putJson("/api/admin/users/{$secondAdmin->id}/permissions", [
        'overrides' => ['settings.manage' => false, 'permissions.manage' => false],
    ])->assertOk();
    $effective = $this->getJson("/api/admin/users/{$secondAdmin->id}/permissions")->json('effective');
    expect($effective['settings.manage'])->toBeFalse()
        ->and($effective['permissions.manage'])->toBeFalse();

    Sanctum::actingAs($secondAdmin->fresh());

    // His own effective set reports the denies (web menus hide them).
    $mine = $this->getJson('/api/me/permissions')->assertOk()->json('permissions');
    expect($mine['settings.manage'])->toBeFalse()
        ->and($mine['permissions.manage'])->toBeFalse()
        ->and($mine['users.view'])->toBeTrue();

    // Every permissions surface: view and edit, user/job/role.
    $jobId = Employee::query()->where('user_id', $target->id)->value('job_id');
    $this->getJson('/api/admin/permissions')->assertForbidden();
    $this->getJson("/api/admin/users/{$target->id}/permissions")->assertForbidden();
    $this->putJson("/api/admin/users/{$target->id}/permissions", [
        'overrides' => ['settings.manage' => true],
    ])->assertForbidden();
    $this->putJson("/api/admin/users/{$secondAdmin->id}/permissions", [
        'overrides' => ['settings.manage' => null, 'permissions.manage' => null],
    ])->assertForbidden();
    $this->getJson("/api/admin/jobs/{$jobId}/permissions")->assertForbidden();
    $this->putJson("/api/admin/jobs/{$jobId}/permissions", [
        'overrides' => ['settings.manage' => true],
    ])->assertForbidden();
    $this->getJson('/api/admin/roles/employee/permissions')->assertForbidden();
    $this->putJson('/api/admin/roles/employee/permissions', [
        'permissions' => ['settings.manage', 'permissions.manage'],
    ])->assertForbidden();

    // Every SMS admin endpoint (settings surface).
    $this->getJson('/api/admin/sms-gateway/settings')->assertForbidden();
    $this->patchJson('/api/admin/sms-gateway/settings', ['preferred_sim_slot' => 1])->assertForbidden();
    $this->getJson('/api/admin/sms-gateway/live')->assertForbidden();
    $this->getJson('/api/admin/sms-gateway/messages')->assertForbidden();
    $this->postJson('/api/admin/sms-gateway/test', ['phone' => '777123456', 'message' => 'x'])->assertForbidden();
    $this->postJson('/api/admin/sms-gateway/messages/1/retry')->assertForbidden();
    $this->getJson('/api/admin/sms-gateway/devices')->assertForbidden();
    $this->postJson('/api/admin/sms-gateway/devices', [])->assertForbidden();
    $this->putJson('/api/admin/sms-gateway/devices/1', [])->assertForbidden();
    $this->deleteJson('/api/admin/sms-gateway/devices/1')->assertForbidden();
    $this->postJson('/api/admin/sms-gateway/devices/1/test', [])->assertForbidden();
    $this->postJson('/api/admin/sms-gateway/devices/1/approve')->assertForbidden();
    $this->postJson('/api/admin/sms-gateway/devices/1/revoke')->assertForbidden();

    // Nothing was written by the refused attempts.
    expect(DB::table('user_permissions')
        ->where('user_id', $target->id)->exists())->toBeFalse()
        ->and(DB::table('role_permissions')
            ->whereIn('permission_code', ['settings.manage', 'permissions.manage'])->exists())->toBeFalse();

    // Permissions that were NOT withheld still work for him.
    $this->getJson('/api/users')->assertOk();
    $this->getJson('/api/admin/dashboard')->assertOk();

    // The normal (main) admin is completely unaffected.
    Sanctum::actingAs($mainAdmin);
    $this->getJson('/api/admin/permissions')->assertOk();
    $this->getJson('/api/admin/sms-gateway/settings')->assertOk();
    $mine = $this->getJson('/api/me/permissions')->assertOk()->json('permissions');
    expect($mine['settings.manage'])->toBeTrue()
        ->and($mine['permissions.manage'])->toBeTrue();
});

test('an admin denied every permission is blocked from add view edit and delete on every resource', function () {
    $deniedAdmin = User::factory()->admin()->create();
    $target = User::factory()->employee()->create();
    $employeeProfile = Employee::query()->where('user_id', $target->id)->first();
    $customer = Customer::factory()->create();

    foreach (array_keys(PermissionCatalog::all()) as $code) {
        denyUserPermission($deniedAdmin, $code);
    }

    Sanctum::actingAs($deniedAdmin->fresh());

    $attempts = [
        // Users & employees & jobs
        ['GET', '/api/users'], ['POST', '/api/users'],
        ['GET', "/api/users/{$target->id}"], ['PUT', "/api/users/{$target->id}"],
        ['PATCH', "/api/users/{$target->id}"], ['DELETE', "/api/users/{$target->id}"],
        ['PATCH', "/api/users/{$target->id}/activate"], ['PATCH', "/api/users/{$target->id}/suspend"],
        ['GET', '/api/employees'], ['POST', '/api/employees'],
        ['GET', "/api/employees/{$employeeProfile->id}"], ['PUT', "/api/employees/{$employeeProfile->id}"],
        ['DELETE', "/api/employees/{$employeeProfile->id}"],
        ['POST', '/api/branch-manager/employees'], ['POST', '/api/branch-manager/employees/existing'],
        ['GET', '/api/branch-manager/available-users'], ['GET', '/api/branch-manager/jobs'],
        ['POST', '/api/admin/employees/with-account'],
        ['GET', '/api/jobs'], ['POST', '/api/jobs'],
        ['GET', "/api/jobs/{$employeeProfile->job_id}"], ['PUT', "/api/jobs/{$employeeProfile->job_id}"],
        ['DELETE', "/api/jobs/{$employeeProfile->job_id}"],
        // Locations, pricing, catalogs, fleet
        ['GET', '/api/branches'], ['POST', '/api/branches'],
        ['GET', "/api/branches/{$employeeProfile->branch_id}"],
        ['PUT', "/api/branches/{$employeeProfile->branch_id}"],
        ['DELETE', "/api/branches/{$employeeProfile->branch_id}"],
        ['PATCH', "/api/admin/branches/{$employeeProfile->branch_id}/shipment-permissions"],
        ['GET', '/api/cities'], ['POST', '/api/cities'], ['PUT', '/api/cities/1'], ['DELETE', '/api/cities/1'],
        ['GET', '/api/districts'], ['POST', '/api/districts'], ['PUT', '/api/districts/1'], ['DELETE', '/api/districts/1'],
        ['GET', '/api/prices'], ['POST', '/api/prices'], ['PUT', '/api/prices/1'], ['DELETE', '/api/prices/1'],
        ['GET', '/api/admin/parcel-types'], ['POST', '/api/admin/parcel-types'],
        ['PUT', '/api/admin/parcel-types/1'], ['DELETE', '/api/admin/parcel-types/1'],
        ['GET', '/api/admin/parcel-types/requests'],
        ['POST', '/api/admin/parcel-types/requests/1/approve'],
        ['POST', '/api/admin/parcel-types/requests/1/reject'],
        ['GET', '/api/vehicles'], ['POST', '/api/vehicles'], ['PUT', '/api/vehicles/1'], ['DELETE', '/api/vehicles/1'],
        ['GET', '/api/admin/vehicle-types'], ['POST', '/api/admin/vehicle-types'], ['DELETE', '/api/admin/vehicle-types/1'],
        ['GET', '/api/drivers'],
        // Oversight, permissions, settings/SMS
        ['GET', '/api/admin/dashboard'], ['GET', '/api/admin/reports/branches'],
        ['GET', '/api/admin/reports/shipments'], ['GET', '/api/admin/reports/revenue'],
        ['GET', '/api/admin/activity-logs'],
        ['GET', '/api/admin/permissions'],
        ['GET', '/api/admin/sms-gateway/settings'], ['GET', '/api/admin/sms-gateway/devices'],
        // Shipments & operations
        ['POST', '/api/admin/shipments/1/cancel'], ['POST', '/api/admin/shipments/1/uncancel'],
        ['POST', '/api/admin/shipments/1/hold'], ['POST', '/api/admin/shipments/1/resume'],
        ['GET', '/api/employee/profile'],
        ['GET', '/api/employee/shipments/search'], ['GET', '/api/employee/shipments/1'],
        ['POST', '/api/employee/shipments'], ['PATCH', '/api/employee/shipments/1'],
        ['DELETE', '/api/employee/shipments/1'],
        ['POST', '/api/employee/shipments/transfer-to-warehouse'],
        ['POST', '/api/employee/shipments/1/transfer-to-warehouse'],
        ['GET', '/api/warehouse/transfers'], ['POST', '/api/warehouse/transfers/1/confirm'],
        ['GET', '/api/warehouse/trips'], ['GET', '/api/warehouse/trips/1'],
        ['POST', '/api/shipments/1/verify-branch-handover'],
        ['POST', '/api/shipments/1/actual-weight'],
        ['POST', '/api/shipments/1/verify-delivery'],
        ['GET', '/api/branch/pickup-queue'], ['GET', '/api/branch-manager/pickup-tracking'],
        ['GET', '/api/branch-manager/couriers'], ['GET', '/api/branch-manager/drivers'],
        ['POST', '/api/shipments/1/assign-pickup-courier'],
        ['POST', '/api/shipments/1/assign-delivery-courier'],
        ['GET', '/api/courier/tasks'], ['GET', '/api/courier/tasks/1'],
        ['POST', '/api/courier/tasks/1/price-preview'],
        ['POST', '/api/courier/tasks/1/verify-pickup'],
        ['POST', '/api/courier/tasks/1/start-delivery'],
        ['GET', '/api/driver/vehicle'], ['GET', '/api/driver/trips'], ['GET', '/api/driver/trips/1'],
        // Trips & schedules
        ['GET', '/api/trips'], ['POST', '/api/trips'], ['GET', '/api/trips/1'],
        ['PUT', '/api/trips/1'], ['DELETE', '/api/trips/1'],
        ['POST', '/api/trips/1/shipments'], ['DELETE', '/api/trips/1/shipments/1'],
        ['POST', '/api/trips/1/depart'], ['POST', '/api/trips/1/cancel'],
        ['POST', '/api/trips/1/arrive'], ['POST', '/api/trips/1/verify-driver-handover'],
        ['GET', '/api/holidays'], ['POST', '/api/holidays'], ['DELETE', '/api/holidays/1'],
        ['GET', '/api/working-days'], ['POST', '/api/working-days'],
        // Alternate door: customer records of other people
        ['GET', '/api/customers'], ['GET', "/api/customers/{$customer->id}"],
        ['PUT', "/api/customers/{$customer->id}"], ['DELETE', "/api/customers/{$customer->id}"],
        ['POST', '/api/customers'],
    ];

    foreach ($attempts as [$method, $uri]) {
        $response = $this->call($method, $uri, [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        expect($response->status())->toBe(403, "{$method} {$uri} must be forbidden for a fully denied admin");
    }
});

test('precedence: user deny beats job grant and admin default, job deny beats admin default, user grant beats job deny', function () {
    $service = fn () => new PermissionService;

    $admin = User::factory()->admin()->create();
    $profile = Employee::factory()->create(['user_id' => $admin->id]);

    // Job deny alone blocks the admin.
    DB::table('job_permissions')->insert([
        'job_id' => $profile->job_id, 'permission_code' => 'settings.manage',
        'granted' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect($service()->has($admin->fresh(), 'settings.manage'))->toBeFalse()
        ->and($service()->has($admin->fresh(), 'permissions.manage'))->toBeTrue();

    // Per-user grant beats the job deny.
    DB::table('user_permissions')->insert([
        'user_id' => $admin->id, 'permission_code' => 'settings.manage',
        'granted' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect($service()->has($admin->fresh(), 'settings.manage'))->toBeTrue();

    // Per-user deny beats a job grant and the admin default.
    DB::table('job_permissions')->updateOrInsert(
        ['job_id' => $profile->job_id, 'permission_code' => 'permissions.manage'],
        ['granted' => true, 'created_at' => now(), 'updated_at' => now()],
    );
    denyUserPermission($admin, 'permissions.manage');
    expect($service()->has($admin->fresh(), 'permissions.manage'))->toBeFalse()
        ->and($service()->effectiveFor($admin->fresh())['permissions.manage'])->toBeFalse();
});

test('a token issued before the deny is blocked on the next request, cache included', function () {
    $mainAdmin = User::factory()->admin()->create();
    $secondAdmin = User::factory()->admin()->create();
    $token = $secondAdmin->createToken('web')->plainTextToken;

    // Warm every cache with the pre-deny state.
    $this->withToken($token)->getJson('/api/admin/permissions')->assertOk();
    $this->withToken($token)->getJson('/api/admin/sms-gateway/settings')->assertOk();
    expect($this->withToken($token)->getJson('/api/me/permissions')->json('permissions')['settings.manage'])->toBeTrue();

    $mainToken = $mainAdmin->createToken('web')->plainTextToken;
    $this->withToken($mainToken)->putJson("/api/admin/users/{$secondAdmin->id}/permissions", [
        'overrides' => ['settings.manage' => false, 'permissions.manage' => false],
    ])->assertOk();

    // The very same token/session is now refused everywhere denied.
    $this->withToken($token)->getJson('/api/admin/permissions')->assertForbidden();
    $this->withToken($token)->getJson('/api/admin/sms-gateway/settings')->assertForbidden();
    $mine = $this->withToken($token)->getJson('/api/me/permissions')->json('permissions');
    expect($mine['settings.manage'])->toBeFalse()
        ->and($mine['permissions.manage'])->toBeFalse();
});

test('a denied admin cannot self-grant through own overrides, own job, role defaults, or a puppet', function () {
    $mainAdmin = User::factory()->admin()->create();
    $secondAdmin = User::factory()->admin()->create();
    $profile = Employee::factory()->create(['user_id' => $secondAdmin->id]);
    $puppet = User::factory()->employee()->create();

    // Denied settings only: he still holds permissions.manage, so
    // every self-grant route below is actually reachable — and must
    // still refuse.
    Sanctum::actingAs($mainAdmin);
    $this->putJson("/api/admin/users/{$secondAdmin->id}/permissions", [
        'overrides' => ['settings.manage' => false],
    ])->assertOk();

    Sanctum::actingAs($secondAdmin->fresh());
    $this->getJson('/api/admin/permissions')->assertOk();
    $this->getJson('/api/admin/sms-gateway/settings')->assertForbidden();

    // Clear his own deny / grant himself.
    $this->putJson("/api/admin/users/{$secondAdmin->id}/permissions", [
        'overrides' => ['settings.manage' => null],
    ])->assertForbidden();
    $this->putJson("/api/admin/users/{$secondAdmin->id}/permissions", [
        'overrides' => ['settings.manage' => true],
    ])->assertForbidden();

    // Grant his own job (would raise him through the job layer).
    $this->putJson("/api/admin/jobs/{$profile->job_id}/permissions", [
        'overrides' => ['settings.manage' => true],
    ])->assertForbidden();

    // Add it to a role default, or hand it to a puppet account.
    $this->putJson('/api/admin/roles/employee/permissions', [
        'permissions' => ['employee.self', 'settings.manage'],
    ])->assertForbidden();
    $this->putJson("/api/admin/users/{$puppet->id}/permissions", [
        'overrides' => ['settings.manage' => true],
    ])->assertForbidden();
    $puppetJobId = Employee::query()->where('user_id', $puppet->id)->value('job_id');
    $this->putJson("/api/admin/jobs/{$puppetJobId}/permissions", [
        'overrides' => ['settings.manage' => true],
    ])->assertForbidden();

    // Still denied afterwards, and nothing leaked to the puppet.
    $this->getJson('/api/admin/sms-gateway/settings')->assertForbidden();
    expect(app(PermissionService::class)->has($puppet->fresh(), 'settings.manage'))->toBeFalse()
        ->and(DB::table('job_permissions')->where('permission_code', 'settings.manage')->exists())->toBeFalse();

    // Denying himself MORE is allowed; raising back is not.
    $this->putJson("/api/admin/users/{$secondAdmin->id}/permissions", [
        'overrides' => ['reports.view' => false],
    ])->assertOk();
    expect($this->getJson("/api/admin/users/{$secondAdmin->id}/permissions")->json('effective')['reports.view'])->toBeFalse();
    $this->putJson("/api/admin/users/{$secondAdmin->id}/permissions", [
        'overrides' => ['reports.view' => null],
    ])->assertForbidden();
});

test('a denied admin cannot create or promote an admin, reset credentials, or protect accounts, but edits and suspends a non-protected admin with the permissions he still holds', function () {
    $mainAdmin = User::factory()->admin()->create();
    $secondAdmin = User::factory()->admin()->create();
    $mainProfile = Employee::factory()->create(['user_id' => $mainAdmin->id]);
    $puppet = User::factory()->employee()->create();

    grantExplicitManage($mainAdmin);
    Sanctum::actingAs($mainAdmin);
    $this->putJson("/api/admin/users/{$secondAdmin->id}/permissions", [
        'overrides' => ['settings.manage' => false, 'permissions.manage' => false],
    ])->assertOk();

    Sanctum::actingAs($secondAdmin->fresh());

    // Fresh admin puppet / promotion.
    $this->postJson('/api/users', validAdminCreatePayload())->assertForbidden();
    $this->putJson("/api/users/{$puppet->id}", ['role' => 'admin'])->assertForbidden();
    $this->putJson("/api/users/{$puppet->id}", ['role' => 'branch_manager'])->assertForbidden();
    expect($puppet->fresh()->role->value)->toBe('employee');

    // No blanket admin-target restriction (Ahmed, 2026-12-22): the
    // main admin is not protected, and this admin still holds
    // users.edit / users.activate / users.delete, so ordinary
    // actions on him work exactly as on any other user. Only the
    // sensitive sub-actions (password, phone, role) stay reserved
    // to إدارة الصلاحيات, which was withheld from him.
    $this->putJson("/api/users/{$mainAdmin->id}", ['full_name' => 'معدّل'])->assertOk();
    $this->patchJson("/api/users/{$mainAdmin->id}", ['full_name' => 'المدير الرئيسي'])->assertOk();
    $this->putJson("/api/users/{$mainAdmin->id}", ['password' => 'hacked12345'])->assertForbidden();
    $this->putJson("/api/users/{$mainAdmin->id}", ['phone' => '777000111'])->assertForbidden();
    $this->putJson("/api/users/{$mainAdmin->id}", ['role' => 'employee'])->assertForbidden();
    $this->patchJson("/api/users/{$mainAdmin->id}/suspend")->assertOk();
    expect($mainAdmin->fresh()->status->value)->toBe('suspended');
    $this->patchJson("/api/users/{$mainAdmin->id}/activate")->assertOk();
    $thirdAdmin = User::factory()->admin()->create();
    $this->deleteJson("/api/users/{$thirdAdmin->id}")->assertOk();
    expect($thirdAdmin->fresh()->deleted_at)->not->toBeNull();

    // Credential takeover of a non-admin is also closed.
    $this->putJson("/api/users/{$puppet->id}", ['password' => 'hacked12345'])->assertForbidden();
    $this->putJson("/api/users/{$puppet->id}", ['phone' => '777000222'])->assertForbidden();

    // His own role cannot be changed by himself either.
    $this->putJson("/api/users/{$secondAdmin->id}", ['role' => 'employee'])->assertForbidden();

    // Protection: cannot protect himself (locking the main admin
    // out), another admin, or a puppet; not via the edit form or a
    // born-protected account either.
    $this->patchJson("/api/users/{$secondAdmin->id}/protection", ['is_protected' => true])->assertForbidden();
    $this->patchJson("/api/users/{$mainAdmin->id}/protection", ['is_protected' => true])->assertForbidden();
    $this->patchJson("/api/users/{$puppet->id}/protection", ['is_protected' => true])->assertForbidden();
    $this->putJson("/api/users/{$secondAdmin->id}", ['is_protected' => true])->assertForbidden();
    $this->postJson('/api/users', validAdminCreatePayload([
        'role' => 'customer', 'is_protected' => true,
    ]))->assertForbidden();
    expect($secondAdmin->fresh()->is_protected)->toBeFalse();

    // The non-protected main admin's employee profile follows the
    // same rule: employees.edit/delete he still holds decide.
    // His profile job is «مدير نظام» now (2026-12-23); editing it
    // with that same job is an ordinary employees.edit action.
    $this->putJson("/api/employees/{$mainProfile->id}", ['job_id' => $mainProfile->fresh()->job_id])->assertOk();
    $this->deleteJson("/api/employees/{$mainProfile->id}")->assertOk();

    // A normal full admin can still do all of these.
    Sanctum::actingAs($mainAdmin);
    $this->postJson('/api/users', validAdminCreatePayload())->assertCreated();
    $this->putJson("/api/users/{$secondAdmin->id}", ['full_name' => 'المدير الثاني'])->assertOk();
    $this->patchJson("/api/users/{$mainAdmin->id}/protection", ['is_protected' => true])->assertOk();
});

test('protected account stays untouchable by a denied admin, and the owner keeps control', function () {
    $mainAdmin = User::factory()->admin()->create(['is_protected' => true]);
    grantExplicitManage($mainAdmin);
    $secondAdmin = User::factory()->admin()->create();
    denyUserPermission($secondAdmin, 'settings.manage');
    denyUserPermission($secondAdmin, 'permissions.manage');

    Sanctum::actingAs($secondAdmin->fresh());
    $this->putJson("/api/users/{$mainAdmin->id}", ['full_name' => 'معدّل'])->assertForbidden();
    $this->deleteJson("/api/users/{$mainAdmin->id}")->assertForbidden();
    $this->patchJson("/api/users/{$mainAdmin->id}/suspend")->assertForbidden();
    $this->patchJson("/api/users/{$mainAdmin->id}/protection", ['is_protected' => false])->assertForbidden();
    $this->putJson("/api/admin/users/{$mainAdmin->id}/permissions", [
        'overrides' => ['settings.manage' => false],
    ])->assertForbidden();
    expect($mainAdmin->fresh()->is_protected)->toBeTrue();

    Sanctum::actingAs($mainAdmin);
    $this->putJson("/api/users/{$mainAdmin->id}", ['full_name' => 'المدير الرئيسي'])->assertOk();
    $this->patchJson("/api/users/{$mainAdmin->id}/protection", ['is_protected' => false])->assertOk();
    $this->patchJson("/api/users/{$mainAdmin->id}/protection", ['is_protected' => true])->assertOk();
});

test('a non-admin permissions holder cannot grant a permission he does not hold', function () {
    $admin = User::factory()->admin()->create();
    $holder = User::factory()->employee()->create();
    $target = User::factory()->employee()->create();

    grantExplicitManage($admin);
    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/users/{$holder->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertOk();

    Sanctum::actingAs($holder->fresh());
    // settings.manage / prices.manage are not his to give.
    $this->putJson("/api/admin/users/{$target->id}/permissions", [
        'overrides' => ['settings.manage' => true],
    ])->assertForbidden();
    $this->putJson('/api/admin/roles/courier/permissions', [
        'permissions' => ['courier.self', 'prices.manage'],
    ])->assertForbidden();
    // Denying stays allowed.
    $this->putJson("/api/admin/users/{$target->id}/permissions", [
        'overrides' => ['settings.manage' => false],
    ])->assertOk();
});

<?php

use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Employees\Application\Support\BranchRoster;
use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function aeOverride(User $user, string $code, bool $granted): void
{
    DB::table('user_permissions')->updateOrInsert(
        ['user_id' => $user->id, 'permission_code' => $code],
        ['granted' => $granted, 'created_at' => now(), 'updated_at' => now()],
    );
}

function aeAccountPayload(string $phone, array $overrides = []): array
{
    return array_merge([
        'full_name' => 'شخص للاختبار',
        'phone' => $phone,
        'password' => 'password123',
        'gender' => 'male',
        'identity_type' => 'national_id',
        'identity_number' => '98765'.random_int(10000, 99999),
        'identity_front_image' => UploadedFile::fake()->image('front.jpg'),
        'identity_back_image' => UploadedFile::fake()->image('back.jpg'),
        'identity_expiry_date' => '2030-01-01',
    ], $overrides);
}

function aeAdminWithProfile(array $overrides = []): User
{
    $admin = User::factory()->admin()->create($overrides);
    JobRoleResolver::ensureEmployeeProfile($admin);

    return $admin;
}

/* ---------- (أ) the system admin is one of the employees ---------- */

test('a system admin appears in the employees list with the مدير نظام job, searchable and filterable by job', function () {
    $actor = aeAdminWithProfile(['full_name' => 'المدير الرئيسي']);
    $second = aeAdminWithProfile(['full_name' => 'مدير نظام ثانٍ', 'phone' => '777222333']);
    User::factory()->employee()->create(['full_name' => 'موظف عادي']);
    Sanctum::actingAs($actor);

    $row = collect($this->getJson('/api/employees?per_page=100')->assertOk()->json('data'))
        ->firstWhere('user_id', $second->id);
    expect($row)->not->toBeNull()
        ->and($row['job']['name'])->toBe('مدير نظام')
        ->and($row['branch_id'])->toBeNull()
        ->and($row['user']['full_name'])->toBe('مدير نظام ثانٍ')
        ->and($row['user']['phone'])->toBe('777222333')
        ->and($row['user']['role'])->toBe('admin')
        ->and($row['user']['status'])->toBe('active')
        ->and($row['user'])->toHaveKey('is_protected');

    // Server-side search + job filter, counts included.
    $jobId = Job::query()->where('name', 'مدير نظام')->value('id');
    $this->getJson("/api/employees?job_id={$jobId}")
        ->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson('/api/employees?search='.urlencode('مدير نظام ثانٍ'))
        ->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.user_id', $second->id);
    $this->getJson('/api/employees?search='.urlencode('مدير نظام'))
        ->assertOk()->assertJsonPath('meta.total', 2);
});

test('a system admin never appears in courier, driver or branch-manager pickers', function () {
    $admin = aeAdminWithProfile();
    $courier = User::factory()->courier()->create();
    $driver = User::factory()->driver()->create();

    expect(BranchRoster::activeStaffForRole(UserRole::Courier, $admin)->pluck('id'))
        ->toContain($courier->id)->not->toContain($admin->id)
        ->and(BranchRoster::activeStaffForRole(UserRole::Driver, $admin)->pluck('id'))
        ->toContain($driver->id)->not->toContain($admin->id);

    // The branch-manager job catalog offers neither مدير فرع nor مدير نظام.
    $manager = User::factory()->branchManager()->create();
    Sanctum::actingAs($manager);
    $names = collect($this->getJson('/api/branch-manager/jobs')->assertOk()->json('jobs'))->pluck('name');
    expect($names)->not->toContain('مدير نظام')->not->toContain('مدير فرع');
});

test('creating a second system admin from the employees with-account path needs a full admin and no branch', function () {
    Storage::fake('public');
    $job = Job::query()->firstOrCreate(['name' => 'مدير نظام']);
    $fullAdmin = aeAdminWithProfile();
    Sanctum::actingAs($fullAdmin);

    $created = $this->post('/api/admin/employees/with-account', aeAccountPayload('777333444', [
        'job_id' => $job->id,
    ]))->assertCreated()
        ->assertJsonPath('user.role', 'admin')
        ->assertJsonPath('employee.branch_id', null)
        ->assertJsonPath('employee.job.name', 'مدير نظام')
        ->json('user');
    expect(Employee::query()->where('user_id', $created['id'])->exists())->toBeTrue();

    // An admin denied إدارة الصلاحيات is not a full admin: refused.
    $deniedAdmin = aeAdminWithProfile();
    aeOverride($deniedAdmin, 'permissions.manage', false);
    Sanctum::actingAs($deniedAdmin->fresh());
    $this->post('/api/admin/employees/with-account', aeAccountPayload('777333445', [
        'job_id' => $job->id,
    ]))->assertForbidden();
    expect(User::query()->where('phone', '777333445')->exists())->toBeFalse();

    // A branch manager never creates a system admin, on either path.
    $manager = User::factory()->branchManager()->create();
    Sanctum::actingAs($manager);
    $this->post('/api/admin/employees/with-account', aeAccountPayload('777333446', [
        'job_id' => $job->id,
    ]))->assertForbidden();
    $this->post('/api/branch-manager/employees', aeAccountPayload('777333447', [
        'job_id' => $job->id,
    ]))->assertForbidden();
    expect(User::query()->whereIn('phone', ['777333446', '777333447'])->exists())->toBeFalse();
});

test('the healing migration creates مدير نظام records for existing admins only, idempotently', function () {
    $admin = User::factory()->admin()->create();
    $protected = User::factory()->admin()->create(['is_protected' => true, 'full_name' => 'محمي قائم']);
    $customer = User::factory()->create();
    $withRecord = aeAdminWithProfile();
    $recordBefore = Employee::query()->where('user_id', $withRecord->id)->first();

    $migration = require database_path('migrations/2026_12_23_000001_backfill_employee_profiles_for_admin_users.php');
    $migration->up();
    $migration->up();

    expect(Employee::query()->where('user_id', $admin->id)->first()?->job?->name)->toBe('مدير نظام')
        ->and(Employee::query()->where('user_id', $admin->id)->count())->toBe(1)
        ->and(Employee::query()->where('user_id', $admin->id)->first()?->branch_id)->toBeNull()
        ->and(Employee::query()->where('user_id', $protected->id)->count())->toBe(1)
        ->and($protected->fresh()->full_name)->toBe('محمي قائم')
        ->and((bool) $protected->fresh()->is_protected)->toBeTrue()
        ->and(Employee::query()->where('user_id', $customer->id)->exists())->toBeFalse()
        ->and(Employee::query()->where('user_id', $withRecord->id)->first()?->id)->toBe($recordBefore->id);
});

test('role changes move the employee record: to admin, from admin to staff, and to customer removes it', function () {
    Storage::fake('public');
    Sanctum::actingAs(aeAdminWithProfile());
    $created = $this->post('/api/users', aeAccountPayload('777444555', [
        'status' => 'active', 'role' => 'employee',
    ]))->assertCreated()->json('user');
    expect(Employee::query()->where('user_id', $created['id'])->first()?->job?->name)->toBe('موظف');

    $this->putJson("/api/users/{$created['id']}", ['role' => 'admin'])->assertOk();
    expect(Employee::query()->where('user_id', $created['id'])->first()?->job?->name)->toBe('مدير نظام')
        ->and(Employee::query()->where('user_id', $created['id'])->count())->toBe(1);

    $this->putJson("/api/users/{$created['id']}", ['role' => 'courier'])->assertOk();
    expect(Employee::query()->where('user_id', $created['id'])->first()?->job?->name)->toBe('موصل');

    $this->putJson("/api/users/{$created['id']}", ['role' => 'customer'])->assertOk();
    expect(Employee::query()->where('user_id', $created['id'])->exists())->toBeFalse();
});

test('a system admin with no branch logs in, and his employee record is editable by a qualified admin', function () {
    $admin = aeAdminWithProfile(['phone' => '777555666']);
    $employee = Employee::query()->where('user_id', $admin->id)->firstOrFail();
    expect($employee->branch_id)->toBeNull();

    $this->postJson('/api/login', ['phone' => '777555666', 'password' => 'password'])
        ->assertOk()->assertJsonPath('user.role', 'admin');

    $actor = aeAdminWithProfile();
    Sanctum::actingAs($actor);
    $this->putJson("/api/employees/{$employee->id}", [
        'job_id' => $employee->job_id,
        'branch_id' => null,
        'employee_number' => 'ADM-1',
    ])->assertOk()->assertJsonPath('employee.employee_number', 'ADM-1')
        ->assertJsonPath('employee.branch_id', null);
    expect($admin->fresh()->role)->toBe(UserRole::Admin);
});

test('granting permissions.manage to a system admin then protecting him keeps the protection rules', function () {
    $main = aeAdminWithProfile();
    aeOverride($main, 'permissions.manage', true);
    $second = aeAdminWithProfile();
    Sanctum::actingAs($main->fresh());

    // Grant إدارة الصلاحيات explicitly, then protection is allowed.
    $this->putJson("/api/admin/users/{$second->id}/permissions", [
        'overrides' => ['permissions.manage' => true],
    ])->assertOk();
    $this->patchJson("/api/users/{$second->id}/protection", ['is_protected' => true])->assertOk();

    // Protected: no details and no edit for anyone else, employee
    // record included.
    $employee = Employee::query()->where('user_id', $second->id)->firstOrFail();
    $this->getJson("/api/users/{$second->id}")->assertForbidden();
    $this->getJson("/api/employees/{$employee->id}")->assertForbidden();
    $this->putJson("/api/users/{$second->id}", ['full_name' => 'مخترق'])->assertForbidden();
    $this->putJson("/api/employees/{$employee->id}", ['employee_number' => 'X'])->assertForbidden();

    // The owner himself still edits himself.
    Sanctum::actingAs($second->fresh());
    $this->putJson("/api/users/{$second->id}", ['full_name' => 'اسمي بنفسي'])
        ->assertOk()->assertJsonPath('user.full_name', 'اسمي بنفسي');
});

test('an employee cannot edit his own personal data, and a qualified admin edits employees', function () {
    $employee = User::factory()->employee()->create(['full_name' => 'موظف قبل']);
    aeOverride($employee, 'users.edit', true);
    aeOverride($employee, 'employees.edit', true);
    Sanctum::actingAs($employee->fresh());
    $this->putJson("/api/users/{$employee->id}", ['full_name' => 'بنفسي'])->assertForbidden();
    $record = Employee::query()->where('user_id', $employee->id)->firstOrFail();
    $this->putJson("/api/employees/{$record->id}", ['employee_number' => 'SELF'])->assertForbidden();

    Sanctum::actingAs(aeAdminWithProfile());
    $this->putJson("/api/users/{$employee->id}", ['full_name' => 'موظف بعد'])
        ->assertOk()->assertJsonPath('user.full_name', 'موظف بعد');
});

/* ---------- (ب) only the customer himself, and only before confirmation ---------- */

test('an employee with users.edit and a permissions.manage holder are both refused editing a customer', function () {
    $customer = User::factory()->create(['full_name' => 'عميل ثابت']);
    Customer::factory()->create(['user_id' => $customer->id, 'current_address' => 'عنوان العميل']);

    $employee = User::factory()->employee()->create();
    aeOverride($employee, 'users.edit', true);
    Sanctum::actingAs($employee->fresh());
    $this->putJson("/api/users/{$customer->id}", ['full_name' => 'غيّره موظف'])->assertForbidden();

    $holder = User::factory()->employee()->create();
    aeOverride($holder, 'users.edit', true);
    aeOverride($holder, 'permissions.manage', true);
    Sanctum::actingAs($holder->fresh());
    $this->putJson("/api/users/{$customer->id}", ['full_name' => 'غيّره حامل صلاحية'])
        ->assertForbidden()
        ->assertJsonPath('message', 'لا يستطيع أي شخص تعديل البيانات الشخصية للعميل حفاظاً على خصوصيته؛ العميل نفسه فقط يعدّل بياناته من التطبيق، وذلك قبل تأكيد حسابه من مدير النظام فقط.');

    expect($customer->fresh()->full_name)->toBe('عميل ثابت');
});

test('a customer edits his own data before confirmation, is locked after it, and others are refused in both states', function () {
    $city = City::create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $district = District::create(['city_id' => $city->id, 'name_ar' => 'السبعين']);
    $otherDistrict = District::create(['city_id' => $city->id, 'name_ar' => 'معين']);

    // Registered, awaiting the system admin's confirmation.
    $customer = User::factory()->create([
        'phone' => '777666777',
        'full_name' => 'عميل قبل التأكيد',
        'status' => UserStatus::Suspended,
        'account_verified_at' => null,
    ]);
    $record = Customer::factory()->create([
        'user_id' => $customer->id,
        'city_id' => $city->id,
        'district_id' => $district->id,
        'current_address' => 'عنواني الأول',
    ]);

    // Nobody else edits him before confirmation either.
    Sanctum::actingAs(aeAdminWithProfile());
    $this->putJson("/api/users/{$customer->id}", ['full_name' => 'غيّره المدير'])->assertForbidden();
    $this->putJson("/api/customers/{$record->id}", ['district_id' => $otherDistrict->id])->assertForbidden();

    // He logs in before confirmation and edits his own data freely.
    $token = $this->postJson('/api/login', ['phone' => '777666777', 'password' => 'password'])
        ->assertOk()->json('access_token');
    auth()->forgetGuards(); // use the real token, not the actingAs admin above
    $this->withToken($token)->putJson('/api/customer/profile', [
        'full_name' => 'عميل عدّل نفسه',
        'district_id' => $otherDistrict->id,
        'current_address' => 'عنواني المعدّل',
    ])->assertOk()->assertJsonPath('user.full_name', 'عميل عدّل نفسه')
        ->assertJsonPath('customer.district_id', $otherDistrict->id);

    // But shipments stay blocked until confirmation.
    $this->withToken($token)->postJson('/api/customer/shipments', [])
        ->assertForbidden()->assertJsonPath('code', 'account_pending_activation');

    // The system admin confirms (activates) the account.
    Sanctum::actingAs(aeAdminWithProfile());
    $this->patchJson("/api/users/{$customer->id}/activate")->assertOk();
    expect($customer->fresh()->account_verified_at)->not->toBeNull();

    // After confirmation his personal data is locked even for him.
    Sanctum::actingAs($customer->fresh());
    $this->putJson('/api/customer/profile', ['full_name' => 'بعد التأكيد'])
        ->assertForbidden()
        ->assertJsonPath('message', 'تم تأكيد حسابك من مدير النظام، لذلك لا يمكنك تعديل بياناتك الشخصية بعد الآن. يمكنك تغيير كلمة المرور وتعديل عنوانك المحفوظ فقط، ولأي تصحيح آخر تواصل مع الإدارة.');
    $this->putJson('/api/customer/profile', ['district_id' => $district->id])->assertForbidden();
    $this->putJson("/api/customers/{$record->id}", ['district_id' => $district->id])->assertForbidden();
    expect($customer->fresh()->full_name)->toBe('عميل عدّل نفسه');

    // Echoing unchanged values is not an edit.
    $this->putJson('/api/customer/profile', [
        'full_name' => 'عميل عدّل نفسه',
        'district_id' => $otherDistrict->id,
    ])->assertOk();

    // Password change and the one saved address stay exactly as
    // before (view/edit), even after confirmation.
    $this->postJson('/api/me/password', [
        'current_password' => 'password',
        'new_password' => 'newpassword123',
        'new_password_confirmation' => 'newpassword123',
    ])->assertOk();

    $address = $this->getJson('/api/customer/addresses')->assertOk()->json('data.0');
    $this->putJson("/api/customer/addresses/{$address['id']}", [
        'label' => 'المنزل',
        'address_line' => 'عنوان محفوظ معدّل',
        'city_id' => $city->id,
        'district_id' => $otherDistrict->id,
    ])->assertOk()->assertJsonPath('address.address_line', 'عنوان محفوظ معدّل');
    $this->putJson("/api/customer/addresses/{$address['id']}", [
        'label' => 'المنزل',
        'address_line' => 'عنوان محفوظ معدّل',
        'city_id' => $city->id,
        'district_id' => $district->id,
    ])->assertOk();

    // And nobody else edits him after confirmation either.
    Sanctum::actingAs(aeAdminWithProfile());
    $this->putJson("/api/users/{$customer->id}", ['full_name' => 'غيّره المدير بعد'])->assertForbidden();
    // Creating a customer account stays creation, not editing.
    Storage::fake('public');
    $this->post('/api/users', aeAccountPayload('777666778', [
        'status' => 'active', 'role' => 'customer',
    ]))->assertCreated();
});

/* ---------- (دال/هاء) branch city+district mandatory, one per district in DB ---------- */

test('the database itself refuses a second branch in one district, and deleting frees it', function () {
    $city = City::create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $district = District::create(['city_id' => $city->id, 'name_ar' => 'السبعين']);

    $first = Branch::create([
        'name' => 'فرع السبعين', 'status' => 'active',
        'city_id' => $city->id, 'district_id' => $district->id,
    ]);

    // Bypassing validation entirely, the unique index still refuses.
    expect(fn () => Branch::create([
        'name' => 'فرع ثانٍ في السبعين', 'status' => 'active',
        'city_id' => $city->id, 'district_id' => $district->id,
    ]))->toThrow(QueryException::class);

    // No soft delete on branches: deleting frees the district.
    $first->delete();
    $replacement = Branch::create([
        'name' => 'فرع السبعين الجديد', 'status' => 'active',
        'city_id' => $city->id, 'district_id' => $district->id,
    ]);
    expect($replacement->district_id)->toBe($district->id);
});

test('editing a branch cannot clear its city or district, and the district must belong to the city', function () {
    $city = City::create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $otherCity = City::create(['name_ar' => 'عدن', 'name_en' => 'Aden']);
    $district = District::create(['city_id' => $city->id, 'name_ar' => 'السبعين']);
    $foreignDistrict = District::create(['city_id' => $otherCity->id, 'name_ar' => 'المنصورة']);
    $branch = Branch::create([
        'name' => 'فرع السبعين', 'status' => 'active',
        'city_id' => $city->id, 'district_id' => $district->id,
    ]);
    Sanctum::actingAs(aeAdminWithProfile());

    $this->patchJson("/api/branches/{$branch->id}", ['district_id' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('district_id');
    $this->patchJson("/api/branches/{$branch->id}", ['city_id' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('city_id');
    $this->postJson('/api/branches', [
        'name' => 'فرع بمديرية غريبة',
        'city_id' => $city->id,
        'district_id' => $foreignDistrict->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('district_id');

    // Keeping its own district while editing succeeds.
    $this->patchJson("/api/branches/{$branch->id}", [
        'name' => 'فرع السبعين المعدّل',
        'city_id' => $city->id,
        'district_id' => $district->id,
    ])->assertOk()->assertJsonPath('branch.name', 'فرع السبعين المعدّل');
});

/* ---------- شق الخادم من النقطة ٥: sender name/phone for the assigned courier ---------- */

test('an assigned pickup task carries sender name and phone in list and detail, and is invisible to another courier', function () {
    $sender = User::factory()->create(['full_name' => 'مرسل للاختبار', 'phone' => '777888999']);
    $customer = Customer::factory()->create(['user_id' => $sender->id]);
    $courier = User::factory()->courier()->create();
    $otherCourier = User::factory()->courier()->create();
    $shipment = tripsShipment(tripsSourceBranch(), tripsDestinationBranch(), ShipmentStatus::AwaitingPickup->value);
    $shipment->update([
        'customer_id' => $customer->id,
        'pickup_courier_id' => $courier->id,
        'sender_branch_id' => null,
    ]);

    Sanctum::actingAs($courier);
    $this->getJson('/api/courier/tasks?kind=pickup')->assertOk()
        ->assertJsonPath('data.0.id', $shipment->id)
        ->assertJsonPath('data.0.sender_name', 'مرسل للاختبار')
        ->assertJsonPath('data.0.sender_phone', '777888999');
    $this->getJson("/api/courier/tasks/{$shipment->id}")->assertOk()
        ->assertJsonPath('shipment.sender_name', 'مرسل للاختبار')
        ->assertJsonPath('shipment.sender_phone', '777888999');

    // Not assigned: the task (and the sender's number) is invisible.
    Sanctum::actingAs($otherCourier);
    $this->getJson('/api/courier/tasks?kind=pickup')->assertOk()
        ->assertJsonCount(0, 'data');
    $this->getJson("/api/courier/tasks/{$shipment->id}")->assertNotFound();
});

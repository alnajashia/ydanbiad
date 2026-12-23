<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function cpSetOverride(User $user, string $code, bool $granted): void
{
    DB::table('user_permissions')->updateOrInsert(
        ['user_id' => $user->id, 'permission_code' => $code],
        ['granted' => $granted, 'created_at' => now(), 'updated_at' => now()],
    );
}

/* ---------- ١: admin must not edit a customer's personal data ---------- */

test('a system admin cannot edit a customer personal data, with a clear Arabic refusal', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create(['full_name' => 'عميل قبل التعديل']);
    Sanctum::actingAs($admin);

    $this->putJson("/api/users/{$customer->id}", ['full_name' => 'اسم غيّره المدير'])
        ->assertForbidden()
        ->assertJsonPath('message', 'لا يستطيع أي شخص تعديل البيانات الشخصية للعميل حفاظاً على خصوصيته؛ العميل نفسه فقط يعدّل بياناته من التطبيق، وذلك قبل تأكيد حسابه من مدير النظام فقط.');

    // Phone, password and identity are personal data too.
    $this->putJson("/api/users/{$customer->id}", ['phone' => '777000999'])->assertForbidden();
    $this->putJson("/api/users/{$customer->id}", ['password' => 'newpassword123'])->assertForbidden();
    $this->putJson("/api/users/{$customer->id}", ['identity_number' => '999888777'])->assertForbidden();

    expect($customer->fresh()->full_name)->toBe('عميل قبل التعديل');
});

test('a system admin cannot edit a customer address record either, but the customer can edit his own', function () {
    $admin = User::factory()->admin()->create();
    $city = City::create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $district = District::create(['city_id' => $city->id, 'name_ar' => 'السبعين']);
    $customer = Customer::factory()->create([
        'city_id' => $city->id,
        'district_id' => $district->id,
        'current_address' => 'عنوان العميل الأصلي',
    ]);

    Sanctum::actingAs($admin);
    $this->putJson("/api/customers/{$customer->id}", ['current_address' => 'عنوان غيّره المدير'])
        ->assertForbidden()
        ->assertJsonPath('message', 'لا يستطيع أي شخص تعديل البيانات الشخصية للعميل حفاظاً على خصوصيته؛ العميل نفسه فقط يعدّل بياناته من التطبيق، وذلك قبل تأكيد حسابه من مدير النظام فقط.');
    expect($customer->fresh()->current_address)->toBe('عنوان العميل الأصلي');

    // The owner himself still edits his own record.
    Sanctum::actingAs($customer->user);
    $this->putJson("/api/customers/{$customer->id}", ['current_address' => 'عنواني الجديد بنفسي'])
        ->assertOk()
        ->assertJsonPath('customer.current_address', 'عنواني الجديد بنفسي');
});

test('a system admin still edits employees, and a customer status-only change keeps its own permission', function () {
    $admin = User::factory()->admin()->create();
    $employee = User::factory()->employee()->create(['full_name' => 'موظف قبل التعديل']);
    $customer = User::factory()->create(['full_name' => 'عميل ثابت الاسم']);
    Sanctum::actingAs($admin);

    // Employees: the admin employs them, editing stays allowed.
    $this->putJson("/api/users/{$employee->id}", ['full_name' => 'موظف بعد التعديل'])
        ->assertOk()
        ->assertJsonPath('user.full_name', 'موظف بعد التعديل');

    // Activation is its own permission, not personal-data editing:
    // a status-only change (personal fields echoed unchanged, as
    // the edit form sends them) still works for a customer.
    $this->putJson("/api/users/{$customer->id}", [
        'full_name' => 'عميل ثابت الاسم',
        'phone' => $customer->phone,
        'status' => 'suspended',
    ])->assertOk()->assertJsonPath('user.status', 'suspended');

    $this->patchJson("/api/users/{$customer->id}/activate")
        ->assertOk()
        ->assertJsonPath('user.status', 'active');
});

test('protected and explicitly denied rules are unchanged around customer privacy', function () {
    $admin = User::factory()->admin()->create();
    $protectedAdmin = User::factory()->admin()->create(['is_protected' => true]);
    $customer = User::factory()->create();
    Sanctum::actingAs($admin);

    // Protected account: details and edits stay refused for others.
    $this->getJson("/api/users/{$protectedAdmin->id}")->assertForbidden();
    $this->putJson("/api/users/{$protectedAdmin->id}", ['full_name' => 'مخترق'])->assertForbidden();

    // Explicit deny beats the admin default: a denied admin
    // cannot even attempt the edit (route permission refused).
    cpSetOverride($admin, 'users.edit', false);
    Sanctum::actingAs($admin->fresh());
    $this->putJson("/api/users/{$customer->id}", ['status' => 'suspended'])->assertForbidden();
    expect($customer->fresh()->status->value)->toBe('active');
});

test('the users list filters customers server-side with search and status', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['full_name' => 'عميل أول']);
    User::factory()->create(['full_name' => 'عميل ثانٍ', 'status' => 'suspended']);
    User::factory()->employee()->create(['full_name' => 'موظف لا يظهر']);
    Sanctum::actingAs($admin);

    $this->getJson('/api/users?role=customer')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 2);

    $this->getJson('/api/users?role=customer&search='.urlencode('عميل أول'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.full_name', 'عميل أول');

    $this->getJson('/api/users?role=customer&status=suspended')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.full_name', 'عميل ثانٍ');

    // No filter: the full account list is unchanged.
    $this->getJson('/api/users')->assertOk()->assertJsonPath('meta.total', 4);
});

/* ---------- ٣: one branch per district only ---------- */

function cpBranchFixtures(): array
{
    $city = City::create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $occupied = District::create(['city_id' => $city->id, 'name_ar' => 'السبعين']);
    $free = District::create(['city_id' => $city->id, 'name_ar' => 'معين']);

    return [$city, $occupied, $free];
}

test('a second branch in the same district is refused naming the district and the existing branch', function () {
    $admin = User::factory()->admin()->create();
    [$city, $occupied, $free] = cpBranchFixtures();
    Branch::create([
        'name' => 'فرع السبعين القائم', 'status' => 'active',
        'city_id' => $city->id, 'district_id' => $occupied->id,
    ]);
    Sanctum::actingAs($admin);

    $this->postJson('/api/branches', [
        'name' => 'فرع ثانٍ في السبعين',
        'city_id' => $city->id,
        'district_id' => $occupied->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('district_id')
        ->assertJsonPath(
            'errors.district_id.0',
            'مديرية «السبعين» فيها فرع قائم بالفعل هو «فرع السبعين القائم»، ولا يمكن أن يكون في المديرية الواحدة أكثر من فرع واحد. اختر مديرية أخرى لا فرع فيها.',
        );

    // A different, free district succeeds.
    $this->postJson('/api/branches', [
        'name' => 'فرع معين',
        'city_id' => $city->id,
        'district_id' => $free->id,
    ])->assertCreated()->assertJsonPath('branch.district_id', $free->id);
});

test('moving a branch into an occupied district is refused, keeping its district succeeds', function () {
    $admin = User::factory()->admin()->create();
    [$city, $occupied, $free] = cpBranchFixtures();
    Branch::create([
        'name' => 'فرع السبعين القائم', 'status' => 'active',
        'city_id' => $city->id, 'district_id' => $occupied->id,
    ]);
    $moving = Branch::create([
        'name' => 'فرع معين', 'status' => 'active',
        'city_id' => $city->id, 'district_id' => $free->id,
    ]);
    Sanctum::actingAs($admin);

    $this->patchJson("/api/branches/{$moving->id}", [
        'name' => 'فرع معين',
        'city_id' => $city->id,
        'district_id' => $occupied->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('district_id');
    expect($moving->fresh()->district_id)->toBe($free->id);

    // Keeping the same district while editing other fields works.
    $this->patchJson("/api/branches/{$moving->id}", [
        'name' => 'فرع معين بعد التعديل',
        'city_id' => $city->id,
        'district_id' => $free->id,
    ])->assertOk()->assertJsonPath('branch.name', 'فرع معين بعد التعديل');
});

test('an inactive branch still occupies its district, and a branch without a district or city is refused', function () {
    $admin = User::factory()->admin()->create();
    [$city, $occupied] = cpBranchFixtures();
    Branch::create([
        'name' => 'فرع موقوف في السبعين', 'status' => 'suspended',
        'city_id' => $city->id, 'district_id' => $occupied->id,
    ]);
    Sanctum::actingAs($admin);

    $this->postJson('/api/branches', [
        'name' => 'فرع جديد في السبعين',
        'city_id' => $city->id,
        'district_id' => $occupied->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('district_id');

    // District and city are mandatory (Ahmed, 2026-12-23 later
    // order): no district, or no city, is refused in plain Arabic.
    $this->postJson('/api/branches', [
        'name' => 'فرع بلا مديرية',
        'city_id' => $city->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('district_id')
        ->assertJsonPath('errors.district_id.0', 'حدد المديرية التي ينتمي إليها الفرع؛ انتماء الفرع إلى مدينة ومديرية إجباري، ولا يمكن أن يكون في المديرية الواحدة أكثر من فرع واحد.');

    $this->postJson('/api/branches', [
        'name' => 'فرع بلا مدينة',
        'district_id' => $occupied->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('city_id');
});

<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->city = City::create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $this->otherCity = City::create(['name_ar' => 'تعز', 'name_en' => 'Taiz']);
    $this->district = District::create(['city_id' => $this->city->id, 'name_ar' => 'السبعين', 'name_en' => 'Al Sabain']);
});

test('an admin can create, list, show, update, and delete a branch', function () {
    Sanctum::actingAs($this->admin);

    $created = $this->postJson('/api/branches', [
        'name' => 'فرع صنعاء - حدة',
        'status' => 'active',
        'address_details' => 'شارع حدة',
        'latitude' => 15.3694,
        'longitude' => 44.1910,
        'city_id' => $this->city->id,
        'district_id' => $this->district->id,
    ])->assertCreated()
        ->assertJsonPath('branch.name', 'فرع صنعاء - حدة')
        ->assertJsonPath('branch.status', 'active')
        ->assertJsonPath('branch.city_id', $this->city->id)
        ->assertJsonPath('branch.district_id', $this->district->id)
        ->json('branch');

    expect($created)->not->toHaveKey('delivery_price');

    $this->getJson('/api/branches')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/branches?city_id={$this->otherCity->id}")->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/branches?status=inactive')->assertOk()->assertJsonCount(0, 'data');

    $this->getJson("/api/branches/{$created['id']}")
        ->assertOk()
        ->assertJsonPath('branch.id', $created['id']);

    $this->patchJson("/api/branches/{$created['id']}", [
        'status' => 'inactive',
    ])->assertOk()
        ->assertJsonPath('branch.status', 'inactive');

    $this->deleteJson("/api/branches/{$created['id']}")->assertOk();
    $this->getJson("/api/branches/{$created['id']}")->assertNotFound();
});

test('branch creation defaults to active status and warns when no delivery price is set', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/branches', [
        'name' => 'فرع افتراضي',
        'city_id' => $this->city->id,
        'district_id' => $this->district->id,
    ])->assertCreated()
        ->assertJsonPath('branch.status', 'active')
        ->assertJsonPath('warning', 'لا يوجد سعر توصيل داخل المدينة لهذه المديرية أو المدينة، وسيُعتمد سعر التوصيل صفراً حتى يتم إدخاله.');
});

test('branch validation rejects duplicates, bad references, and foreign districts', function () {
    Sanctum::actingAs($this->admin);
    Branch::create(['name' => 'فرع قائم', 'status' => 'active', 'city_id' => $this->city->id]);
    $foreignDistrict = District::create(['city_id' => $this->otherCity->id, 'name_ar' => 'القاهرة']);

    $this->postJson('/api/branches', [
        'name' => 'فرع قائم',
        'city_id' => $this->city->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->postJson('/api/branches', [
        'name' => 'فرع جديد',
        'city_id' => 99999,
        'status' => 'archived',
    ])->assertUnprocessable()->assertJsonValidationErrors(['city_id', 'status']);

    $this->postJson('/api/branches', [
        'name' => 'فرع جديد',
        'city_id' => $this->city->id,
        'district_id' => $foreignDistrict->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('district_id');
});

test('non-admin users cannot manage branches', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/branches', [
        'name' => 'فرع محظور',
        'city_id' => $this->city->id,
    ])->assertForbidden();

    $this->getJson('/api/branches')->assertForbidden();
});

test('a branch with employees cannot be deleted', function () {
    Sanctum::actingAs($this->admin);
    $branch = Branch::create(['name' => 'فرع الموظفين', 'status' => 'active', 'city_id' => $this->city->id]);
    Employee::factory()->create(['branch_id' => $branch->id]);

    $this->deleteJson("/api/branches/{$branch->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('branch');

    $this->assertDatabaseHas('branches', ['id' => $branch->id]);
});

test('a branch referenced by a shipment cannot be deleted', function () {
    Sanctum::actingAs($this->admin);
    $branch = Branch::create(['name' => 'فرع الشحنات', 'status' => 'active', 'city_id' => $this->city->id]);
    $customer = Customer::factory()->create();
    Shipment::create([
        'tracking_number' => 'YB-TEST01',
        'customer_id' => $customer->id,
        'status' => 'awaiting_pickup',
        'recipient_name' => 'مستلم تجريبي',
        'recipient_phone' => '777123456',
        'receiver_branch_id' => $branch->id,
        'total_weight' => 1,
        'total_price' => 100,
    ]);

    $this->deleteJson("/api/branches/{$branch->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('branch');

    $this->assertDatabaseHas('branches', ['id' => $branch->id]);
});

test('a branch can be suspended and suspended branches stay out of the public list', function () {
    Sanctum::actingAs($this->admin);

    $created = $this->postJson('/api/branches', [
        'name' => 'فرع صنعاء - موقوف',
        'status' => 'suspended',
        'city_id' => $this->city->id,
        'district_id' => $this->district->id,
    ])->assertCreated()
        ->assertJsonPath('branch.status', 'suspended')
        ->json('branch');

    $this->getJson('/api/branches?status=suspended')->assertOk()->assertJsonCount(1, 'data');

    // A suspended branch can be reactivated.
    $this->patchJson("/api/branches/{$created['id']}", ['status' => 'active'])
        ->assertOk()
        ->assertJsonPath('branch.status', 'active');

    $this->patchJson("/api/branches/{$created['id']}", ['status' => 'suspended'])->assertOk();

    // Suspended branches never appear in the public reference list.
    $this->getJson('/api/customer/reference/branches')->assertOk()->assertJsonCount(0, 'data');
});

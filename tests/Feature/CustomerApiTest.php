<?php

use App\Features\Customers\Domain\Enums\VerificationType;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Database\Seeders\CustomerReferenceSeeder;
use Database\Seeders\YemenDistrictsSeeder;
use Database\Seeders\YemenGovernoratesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('public reference endpoints return cities, branches, prices, and parcel types', function () {
    $this->seed(CustomerReferenceSeeder::class);

    $this->getJson('/api/customer/reference/cities')->assertOk()->assertJsonStructure(['data']);
    $this->getJson('/api/customer/reference/branches')->assertOk()->assertJsonStructure(['data']);
    $this->getJson('/api/customer/reference/prices')->assertOk()->assertJsonStructure(['data']);
    $this->getJson('/api/customer/reference/parcel-types')->assertOk()->assertJsonStructure(['data']);
});

test('an authenticated customer can view and update their profile', function () {
    $this->seed(YemenGovernoratesSeeder::class);
    $this->seed(YemenDistrictsSeeder::class);

    // Residence city/district are the customer's to edit only
    // before account confirmation (2026-12-23); after it they lock.
    $user = User::factory()->suspended()->create(['account_verified_at' => null]);
    Sanctum::actingAs($user);

    $this->getJson('/api/customer/profile')
        ->assertOk()
        ->assertJsonStructure(['user', 'customer']);

    $sanaa = City::query()->where('code', 'sanaa')->firstOrFail();
    $hamdan = District::query()->where('code', 'hamdan')->where('city_id', $sanaa->id)->firstOrFail();

    $this->putJson('/api/customer/profile', [
        'city_id' => $sanaa->id,
        'district_id' => $hamdan->id,
        'current_address' => 'شارع حدة - جوار جولة المصباحي',
        'latitude' => 15.3694,
        'longitude' => 44.1910,
    ])->assertOk()
        ->assertJsonPath('customer.city_id', $sanaa->id)
        ->assertJsonPath('customer.district_id', $hamdan->id)
        ->assertJsonPath('customer.city_code', 'sanaa')
        ->assertJsonPath('customer.district_code', 'hamdan');
});

test('the customer profile returns city and district codes for IF checks', function () {
    $this->seed(YemenGovernoratesSeeder::class);
    $this->seed(YemenDistrictsSeeder::class);

    $user = User::factory()->create();
    Sanctum::actingAs($user);

    // Creates the customer row.
    $this->getJson('/api/customer/profile')->assertOk();

    $sanaa = City::query()->where('code', 'sanaa')->firstOrFail();
    $hamdan = District::query()->where('code', 'hamdan')->where('city_id', $sanaa->id)->firstOrFail();

    Customer::query()->where('user_id', $user->id)->update([
        'city_id' => $sanaa->id,
        'district_id' => $hamdan->id,
    ]);

    $this->getJson('/api/customer/profile')
        ->assertOk()
        ->assertJsonPath('customer.city_code', 'sanaa')
        ->assertJsonPath('customer.district_code', 'hamdan');
});

test('a customer can request and verify a phone OTP', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $sendResponse = $this->postJson('/api/customer/phone/send-otp')->assertOk();
    $code = $sendResponse->json('debug_code');

    expect($code)->toBeString()->toHaveLength(6);

    $this->postJson('/api/customer/phone/verify-otp', ['code' => $code])
        ->assertOk()
        ->assertJsonPath('message', 'Phone verified successfully.');

    $customer = Customer::query()->where('user_id', $user->id)->first();
    expect($customer->phone_verified_at)->not->toBeNull();
});

test('a customer can manage saved addresses', function () {
    $city = City::query()->create(['name_ar' => 'تعز', 'name_en' => 'Taiz', 'code' => 'taiz']);
    $district = District::query()->create([
        'city_id' => $city->id,
        'name_ar' => 'القاهرة',
        'name_en' => 'Al Qahirah',
        'code' => 'al_qahirah',
    ]);
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $created = $this->postJson('/api/customer/addresses', [
        'label' => 'المنزل',
        'city_id' => $city->id,
        'district_id' => $district->id,
        'address_line' => 'شارع جمال',
        'is_default' => true,
    ])->assertCreated()->json('address');

    expect($created['city_id'])->toBe($city->id)
        ->and($created['district_id'])->toBe($district->id)
        ->and($created['city_code'])->toBe('taiz')
        ->and($created['district_code'])->toBe('al_qahirah');

    $this->getJson('/api/customer/addresses')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->deleteJson("/api/customer/addresses/{$created['id']}")->assertOk();
    $this->getJson('/api/customer/addresses')->assertOk()->assertJsonCount(0, 'data');
});

test('a customer can create, list, track, favorite, and verify a shipment', function () {
    $this->seed(CustomerReferenceSeeder::class);
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $created = $this->postJson('/api/customer/shipments', [
        'recipient_name' => 'محمد عبدالله',
        'recipient_phone' => '777123456',
        'pickup_branch' => 'فرع تعز - المدينة',
        'pickup_method' => 'another_address',
        ...pickupLocationPayload(),
        'pickup_person' => 'أحمد علي',
        'pickup_address' => 'صنعاء - شارع الزبيري',
        'pickup_date' => '2026-12-10',
        'pickup_slot' => 'afternoon',
        'parcels' => [
            [
                'type' => 'documents',
                'description' => 'ملفات جامعية',
                'item_count' => 2,
                'weight' => 1.5,
                'is_fragile' => false,
                'has_chemicals' => false,
            ],
        ],
    ])->assertCreated()->json('shipment');

    expect($created['tracking_number'])->toStartWith('YB-');

    $this->getJson('/api/customer/dashboard')
        ->assertOk()
        ->assertJsonPath('stats.total', 1);

    $this->getJson('/api/customer/shipments')
        ->assertOk()
        ->assertJsonPath('counts.all', 1);

    $this->getJson("/api/customer/shipments/track/{$created['tracking_number']}")
        ->assertOk()
        ->assertJsonPath('shipment.id', $created['id']);

    $this->postJson("/api/customer/shipments/{$created['id']}/favorite")
        ->assertOk()
        ->assertJsonPath('is_favorite', true);

    $shipmentModel = Shipment::query()->findOrFail($created['id']);
    $pickupCode = $shipmentModel->verifications()
        ->where('verification_type', VerificationType::PickupFromCustomer)
        ->value('code');

    $this->postJson("/api/customer/shipments/{$created['id']}/verify-receipt", [
        'code' => $pickupCode,
    ])->assertOk()
        ->assertJsonStructure(['message', 'branch_confirmation_code', 'shipment'])
        ->assertJsonPath('shipment.status', 'to_source_branch')
        ->assertJsonPath('branch_confirmation_code', $pickupCode);

    $this->getJson('/api/customer/notifications')
        ->assertOk()
        ->assertJsonPath('unread_count', 1);
});

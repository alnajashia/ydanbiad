<?php

use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\CustomerAddress;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Two cities with one district each, for the address tests.
 *
 * @return array{City, District, City, District}
 */
function savedAddressPlaces(): array
{
    $aden = City::query()->create(['name_ar' => 'عدن', 'name_en' => 'Aden', 'code' => 'aden']);
    $tawahi = District::query()->create([
        'city_id' => $aden->id,
        'name_ar' => 'التواهي',
        'name_en' => 'Al Tawahi',
        'code' => 'al_tawahi',
    ]);
    $sanaa = City::query()->create(['name_ar' => 'صنعاء', 'name_en' => "Sana'a", 'code' => 'sanaa']);
    $hamdan = District::query()->create([
        'city_id' => $sanaa->id,
        'name_ar' => 'همدان',
        'name_en' => 'Hamdan',
        'code' => 'hamdan',
    ]);

    return [$aden, $tawahi, $sanaa, $hamdan];
}

test('a customer stores a saved address by city and district ids', function () {
    [$aden, $tawahi] = savedAddressPlaces();
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson('/api/customer/addresses', [
        'label' => 'المنزل',
        'city_id' => $aden->id,
        'district_id' => $tawahi->id,
        'address_line' => 'شارع الملكة أروى، عمارة النور، شقة 4',
        'latitude' => 12.7855,
        'longitude' => 45.0187,
        'is_default' => true,
    ])
        ->assertCreated()
        ->assertJsonPath('address.city_id', $aden->id)
        ->assertJsonPath('address.district_id', $tawahi->id)
        ->assertJsonPath('address.city_code', 'aden')
        ->assertJsonPath('address.district_code', 'al_tawahi')
        ->assertJsonPath('address.address_line', 'شارع الملكة أروى، عمارة النور، شقة 4')
        ->assertJsonMissingPath('address.city')
        ->assertJsonMissingPath('address.district');

    $this->assertDatabaseHas('customer_addresses', [
        'city_id' => $aden->id,
        'district_id' => $tawahi->id,
        'address_line' => 'شارع الملكة أروى، عمارة النور، شقة 4',
    ]);
});

test('storing an address without a city id fails', function () {
    [$aden, $tawahi] = savedAddressPlaces();
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson('/api/customer/addresses', [
        'label' => 'المنزل',
        'district_id' => $tawahi->id,
        'address_line' => 'عنوان ما',
    ])->assertUnprocessable()->assertJsonValidationErrors('city_id');
});

test('storing an address with a district from another city fails', function () {
    [$aden, $tawahi, $sanaa, $hamdan] = savedAddressPlaces();
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson('/api/customer/addresses', [
        'label' => 'المنزل',
        'city_id' => $aden->id,
        'district_id' => $hamdan->id,
        'address_line' => 'عنوان ما',
    ])->assertUnprocessable()->assertJsonValidationErrors('district_id');
});

test('a customer lists their saved addresses with ids and codes', function () {
    [$aden, $tawahi] = savedAddressPlaces();
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson('/api/customer/addresses', [
        'label' => 'المنزل',
        'city_id' => $aden->id,
        'district_id' => $tawahi->id,
        'address_line' => 'شارع الملكة أروى',
    ])->assertCreated();

    $this->getJson('/api/customer/addresses')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.city_id', $aden->id)
        ->assertJsonPath('data.0.district_id', $tawahi->id)
        ->assertJsonPath('data.0.city_code', 'aden')
        ->assertJsonPath('data.0.district_code', 'al_tawahi');
});

test('a customer updates a saved address to another city', function () {
    [$aden, $tawahi, $sanaa, $hamdan] = savedAddressPlaces();
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $addressId = $this->postJson('/api/customer/addresses', [
        'label' => 'المنزل',
        'city_id' => $aden->id,
        'district_id' => $tawahi->id,
        'address_line' => 'شارع الملكة أروى',
    ])->assertCreated()->json('address.id');

    $this->putJson("/api/customer/addresses/{$addressId}", [
        'label' => 'المنزل',
        'city_id' => $sanaa->id,
        'district_id' => $hamdan->id,
        'address_line' => 'شارع حدة',
    ])
        ->assertOk()
        ->assertJsonPath('address.city_id', $sanaa->id)
        ->assertJsonPath('address.district_id', $hamdan->id)
        ->assertJsonPath('address.city_code', 'sanaa')
        ->assertJsonPath('address.address_line', 'شارع حدة');

    expect(CustomerAddress::query()->find($addressId)->city_id)->toBe($sanaa->id);
});

test('a customer deletes a saved address', function () {
    [$aden, $tawahi] = savedAddressPlaces();
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $addressId = $this->postJson('/api/customer/addresses', [
        'label' => 'المنزل',
        'city_id' => $aden->id,
        'district_id' => $tawahi->id,
        'address_line' => 'شارع الملكة أروى',
    ])->assertCreated()->json('address.id');

    $this->deleteJson("/api/customer/addresses/{$addressId}")->assertOk();

    expect(CustomerAddress::query()->find($addressId))->toBeNull();
});

test('storing a second saved address replaces the first instead of creating another', function () {
    [$aden, $tawahi, $sanaa, $hamdan] = savedAddressPlaces();
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $firstId = $this->postJson('/api/customer/addresses', [
        'label' => 'المنزل',
        'city_id' => $aden->id,
        'district_id' => $tawahi->id,
        'address_line' => 'شارع الملكة أروى',
    ])->assertCreated()->json('address.id');

    // One saved address per customer: the second store replaces the
    // existing address in place (same id), it never adds a row.
    $this->postJson('/api/customer/addresses', [
        'label' => 'العمل',
        'city_id' => $sanaa->id,
        'district_id' => $hamdan->id,
        'address_line' => 'شارع حدة',
        'is_default' => false,
    ])
        ->assertCreated()
        ->assertJsonPath('address.id', $firstId)
        ->assertJsonPath('address.city_id', $sanaa->id)
        ->assertJsonPath('address.address_line', 'شارع حدة')
        ->assertJsonPath('address.is_default', true);

    expect(CustomerAddress::query()->count())->toBe(1);

    // GET keeps returning the list shape clients already consume,
    // now with at most one address.
    $this->getJson('/api/customer/addresses')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $firstId);
});

test('the database itself rejects a second saved address for one customer', function () {
    [$aden, $tawahi] = savedAddressPlaces();
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson('/api/customer/addresses', [
        'city_id' => $aden->id,
        'district_id' => $tawahi->id,
        'address_line' => 'شارع الملكة أروى',
    ])->assertCreated();

    $customerId = CustomerAddress::query()->value('customer_id');

    expect(fn () => CustomerAddress::query()->create([
        'customer_id' => $customerId,
        'label' => 'آخر',
        'city_id' => $aden->id,
        'district_id' => $tawahi->id,
        'address_line' => 'عنوان ثانٍ',
    ]))->toThrow(UniqueConstraintViolationException::class);
});

test('the one-address migration deletes older duplicates and keeps the latest updated', function () {
    [$aden, $tawahi, $sanaa, $hamdan] = savedAddressPlaces();
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $keptId = $this->postJson('/api/customer/addresses', [
        'city_id' => $aden->id,
        'district_id' => $tawahi->id,
        'address_line' => 'العنوان الأحدث',
    ])->assertCreated()->json('address.id');

    // Recreate the pre-migration state: no unique index, duplicates
    // present, the kept row the most recently updated.
    Schema::table('customer_addresses', function ($table) {
        $table->dropUnique('customer_addresses_customer_id_unique');
    });
    $customerId = CustomerAddress::query()->value('customer_id');
    foreach (['قديم 1', 'قديم 2'] as $line) {
        DB::table('customer_addresses')->insert([
            'customer_id' => $customerId,
            'label' => 'المنزل',
            'city_id' => $sanaa->id,
            'district_id' => $hamdan->id,
            'address_line' => $line,
            'is_default' => false,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDay(),
        ]);
    }
    expect(CustomerAddress::query()->count())->toBe(3);

    $migration = require database_path('migrations/2026_12_18_220000_enforce_one_saved_address_per_customer.php');
    $migration->up();

    $remaining = CustomerAddress::query()->get();
    expect($remaining)->toHaveCount(1)
        ->and($remaining->first()->id)->toBe($keptId)
        ->and($remaining->first()->address_line)->toBe('العنوان الأحدث')
        ->and($remaining->first()->is_default)->toBeTrue();
});



test('editing the saved address syncs the customer row admin reads', function () {
    [$aden, $tawahi, $sanaa, $hamdan] = savedAddressPlaces();
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $addressId = $this->postJson('/api/customer/addresses', [
        'label' => 'العمل',
        'city_id' => $aden->id,
        'district_id' => $tawahi->id,
        'address_line' => 'شارع الملكة أروى',
    ])->assertCreated()
        ->assertJsonPath('address.label', 'المنزل')
        ->json('address.id');

    $customer = Customer::query()->where('user_id', $user->id)->first();
    expect($customer->city_id)->toBe($aden->id)
        ->and($customer->district_id)->toBe($tawahi->id)
        ->and($customer->current_address)->toBe('شارع الملكة أروى');

    $this->putJson("/api/customer/addresses/{$addressId}", [
        'label' => 'اسم آخر',
        'city_id' => $sanaa->id,
        'district_id' => $hamdan->id,
        'address_line' => 'شارع حدة',
    ])->assertOk()->assertJsonPath('address.label', 'المنزل');

    $customer->refresh();
    expect($customer->city_id)->toBe($sanaa->id)
        ->and($customer->district_id)->toBe($hamdan->id)
        ->and($customer->current_address)->toBe('شارع حدة');
});

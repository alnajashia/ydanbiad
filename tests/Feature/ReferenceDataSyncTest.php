<?php

use App\Features\Customers\Application\Services\ReferenceDataVersion;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\ParcelTypeModel;
use App\Features\Customers\Infrastructure\Persistence\Models\ShippingPrice;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('approved parcel type appears immediately, version bumps, etag revalidates', function () {
    ParcelTypeModel::query()->create(['code' => 'documents', 'name_ar' => 'مستندات', 'name_en' => 'Documents']);

    $first = $this->getJson('/api/customer/reference/parcel-types')->assertOk();
    $firstVersion = (int) $first->json('version');
    expect($first->headers->get('X-Reference-Version'))->toBe((string) $firstVersion)
        ->and($first->headers->get('ETag'))->toBe('"ref-parcel_types-v'.$firstVersion.'"')
        ->and(collect($first->json('data'))->pluck('code')->all())->toBe(['documents']);

    // Unchanged: matching If-None-Match is a bodyless 304.
    $this->withHeader('If-None-Match', $first->headers->get('ETag'))
        ->get('/api/customer/reference/parcel-types')
        ->assertStatus(304)
        ->assertHeader('X-Reference-Version', (string) $firstVersion);

    // The cheap probe agrees nothing changed yet.
    $this->getJson('/api/customer/reference/version')->assertOk()
        ->assertJsonPath('version', $firstVersion);

    // Admin approves a custom type: the catalog row is created.
    ParcelTypeModel::query()->create(['code' => 'custom_1', 'name_ar' => 'زهور', 'name_en' => 'زهور']);

    $probe = $this->getJson('/api/customer/reference/version')->assertOk();
    expect((int) $probe->json('version'))->toBeGreaterThan($firstVersion);

    // Old ETag no longer matches: full fresh list, new type included.
    $second = $this->withHeader('If-None-Match', $first->headers->get('ETag'))
        ->getJson('/api/customer/reference/parcel-types')->assertOk();
    expect(collect($second->json('data'))->pluck('code')->all())
        ->toContain('documents', 'custom_1')
        ->and((int) $second->json('version'))->toBeGreaterThan($firstVersion);
});

test('branch, price, city and district delivery-price changes invalidate immediately', function () {
    $city = City::query()->create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa', 'delivery_price' => 500]);
    $other = City::query()->create(['name_ar' => 'عدن', 'name_en' => 'Aden', 'delivery_price' => 700]);
    $district = District::query()->create(['city_id' => $city->id, 'name_ar' => 'معين', 'delivery_price' => 300]);

    $branches = $this->getJson('/api/customer/reference/branches')->assertOk();
    expect($branches->json('data'))->toBe([]);
    $v1 = (int) $branches->json('version');

    Branch::query()->create([
        'name' => 'فرع صنعاء',
        'status' => 'active',
        'city_id' => $city->id,
        'district_id' => $district->id,
    ]);

    $branches = $this->getJson('/api/customer/reference/branches')->assertOk();
    expect(collect($branches->json('data'))->pluck('name')->all())->toBe(['فرع صنعاء'])
        ->and((float) $branches->json('data.0.delivery_price'))->toBe(300.0)
        ->and((int) $branches->json('version'))->toBeGreaterThan($v1);

    // District delivery price change is reflected on the next read.
    $district->update(['delivery_price' => 450]);
    $branches = $this->getJson('/api/customer/reference/branches')->assertOk();
    expect((float) $branches->json('data.0.delivery_price'))->toBe(450.0);

    // Shipping prices: create then update, both visible immediately.
    $prices = $this->getJson('/api/customer/reference/prices')->assertOk();
    expect($prices->json('data'))->toBe([]);

    $price = ShippingPrice::query()->create([
        'source_city_id' => $city->id,
        'destination_city_id' => $other->id,
        'price_per_kg' => 1000,
    ]);
    $prices = $this->getJson('/api/customer/reference/prices')->assertOk();
    expect((float) $prices->json('data.0.price_per_kg'))->toBe(1000.0);

    $price->update(['price_per_kg' => 1200]);
    $prices = $this->getJson('/api/customer/reference/prices')->assertOk();
    expect((float) $prices->json('data.0.price_per_kg'))->toBe(1200.0);

    // Cities list + delete invalidation.
    $cities = $this->getJson('/api/customer/reference/cities')->assertOk();
    expect(collect($cities->json('data'))->pluck('name_ar')->all())->toContain('صنعاء', 'عدن');

    $price->delete();
    $prices = $this->getJson('/api/customer/reference/prices')->assertOk();
    expect($prices->json('data'))->toBe([]);
});

test('admin parcel-type endpoints bump the version through the observer', function () {
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);

    $before = ReferenceDataVersion::current();

    $this->postJson('/api/admin/parcel-types', [
        'code' => 'flowers',
        'name_ar' => 'ورود',
        'name_en' => 'Flowers',
    ])->assertSuccessful();

    expect(ReferenceDataVersion::current())->toBeGreaterThan($before);

    $types = $this->getJson('/api/customer/reference/parcel-types')->assertOk();
    expect(collect($types->json('data'))->pluck('code')->all())->toContain('flowers');
});

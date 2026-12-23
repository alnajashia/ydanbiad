<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Database\Seeders\CustomerReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * @return array<string, mixed>
 */
function idempotentShipmentPayload(array $overrides = []): array
{
    return [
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
        ...$overrides,
    ];
}

test('a double-submitted shipment creation returns the same shipment', function () {
    $this->seed(CustomerReferenceSeeder::class);
    Sanctum::actingAs(User::factory()->create());
    $headers = ['Idempotency-Key' => 'shipment-double-submit-1'];

    $first = $this->postJson('/api/customer/shipments', idempotentShipmentPayload(), $headers)
        ->assertCreated()
        ->assertHeaderMissing('Idempotency-Replayed')
        ->json('shipment');

    $second = $this->postJson('/api/customer/shipments', idempotentShipmentPayload(), $headers)
        ->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true')
        ->json('shipment');

    expect($second['id'])->toBe($first['id'])
        ->and($second['tracking_number'])->toBe($first['tracking_number'])
        ->and(Shipment::query()->count())->toBe(1);
});

test('without a key, identical shipment repeats still create (legitimate repeats are not blocked)', function () {
    $this->seed(CustomerReferenceSeeder::class);
    Sanctum::actingAs(User::factory()->create());

    $first = $this->postJson('/api/customer/shipments', idempotentShipmentPayload())
        ->assertCreated()->json('shipment');

    $different = $this->postJson('/api/customer/shipments', idempotentShipmentPayload([
        'recipient_phone' => '777999888',
    ]))->assertCreated()->json('shipment');

    expect($different['id'])->not->toBe($first['id']);

    // A legitimate identical repeat with no key creates a new
    // shipment — only a reused Idempotency-Key marks a retry.
    $repeat = $this->postJson('/api/customer/shipments', idempotentShipmentPayload())
        ->assertCreated()->json('shipment');

    expect($repeat['id'])->not->toBe($first['id'])
        ->and(Shipment::query()->count())->toBe(3);
});

test('an idempotency key replays for 24 hours and conflicts on a different payload', function () {
    $this->seed(CustomerReferenceSeeder::class);
    Sanctum::actingAs(User::factory()->create());
    $headers = ['Idempotency-Key' => 'shipment-submit-0001'];

    $first = $this->postJson('/api/customer/shipments', idempotentShipmentPayload(), $headers)
        ->assertCreated()->json('shipment');

    $this->travel(2)->hours();

    $replay = $this->postJson('/api/customer/shipments', idempotentShipmentPayload(), $headers)
        ->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true')
        ->json('shipment');

    expect($replay['id'])->toBe($first['id'])
        ->and(Shipment::query()->count())->toBe(1);

    $this->postJson('/api/customer/shipments', idempotentShipmentPayload([
        'recipient_phone' => '777999888',
    ]), $headers)->assertConflict();

    expect(Shipment::query()->count())->toBe(1);
});

test('a failed creation releases the idempotency key for a corrected retry', function () {
    $this->seed(CustomerReferenceSeeder::class);
    Sanctum::actingAs(User::factory()->create());
    $headers = ['Idempotency-Key' => 'shipment-submit-0002'];

    $this->postJson('/api/customer/shipments', idempotentShipmentPayload([
        'recipient_phone' => 'not-a-phone',
    ]), $headers)->assertUnprocessable();

    $this->postJson('/api/customer/shipments', idempotentShipmentPayload(), $headers)
        ->assertCreated();

    expect(Shipment::query()->count())->toBe(1);
});

test('a double-submitted trip creation returns the same trip', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $payload = [
        'source_branch_id' => tripsSourceBranch()->id,
        'destination_branch_id' => tripsDestinationBranch()->id,
        'driver_user_id' => User::factory()->driver()->create()->id,
        'notes' => 'رحلة صباحية',
    ];

    $headers = ['Idempotency-Key' => 'trip-double-submit-1'];
    $first = $this->postJson('/api/trips', $payload, $headers)->assertCreated()->json('trip');
    $second = $this->postJson('/api/trips', $payload, $headers)
        ->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true')
        ->json('trip');

    expect($second['id'])->toBe($first['id'])
        ->and(Trip::query()->count())->toBe(1);
});

test('branch creation with an idempotency key replays instead of failing on the unique name', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $city = City::query()->create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $district = District::query()->create(['city_id' => $city->id, 'name_ar' => 'السبعين']);
    $payload = ['name' => 'فرع حدة', 'city_id' => $city->id, 'district_id' => $district->id];
    $headers = ['Idempotency-Key' => 'branch-create-0001'];

    $first = $this->postJson('/api/branches', $payload, $headers)
        ->assertCreated()->json('branch');
    $second = $this->postJson('/api/branches', $payload, $headers)
        ->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true')
        ->json('branch');

    expect($second['id'])->toBe($first['id'])
        ->and(Branch::query()->count())->toBe(1);

    // Without a key the existing unique-name guard still applies.
    $this->postJson('/api/branches', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    expect(Branch::query()->count())->toBe(1);
});

test('an invalid idempotency key is rejected', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $city = City::query()->create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);

    $this->postJson('/api/branches', ['name' => 'فرع حدة', 'city_id' => $city->id], [
        'Idempotency-Key' => 'short',
    ])->assertUnprocessable();

    expect(Branch::query()->count())->toBe(0);
});

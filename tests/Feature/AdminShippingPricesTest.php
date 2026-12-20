<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\ShippingPrice;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->cityA = City::create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $this->cityB = City::create(['name_ar' => 'تعز', 'name_en' => 'Taiz']);
});

function createShipmentForTotal(User $customer, Branch $sender, Branch $receiver, float $weight, string $pickupMethod = 'another_address'): float
{
    Sanctum::actingAs($customer);

    $district = District::query()->firstOrCreate(
        ['city_id' => $sender->city_id, 'name_ar' => 'مديرية الاستلام'],
    );

    $response = test()->postJson('/api/customer/shipments', [
        'recipient_name' => 'محمد عبدالله',
        'recipient_phone' => '777123456',
        'receiver_branch_id' => $receiver->id,
        'pickup_method' => $pickupMethod,
        'pickup_city_id' => $sender->city_id,
        'pickup_district_id' => $district->id,
        'pickup_address' => 'صنعاء - شارع الزبيري',
        'pickup_date' => '2026-12-10',
        'pickup_slot' => 'afternoon',
        'parcels' => [
            [
                'type' => 'documents',
                'description' => 'ملفات',
                'item_count' => 1,
                'weight' => $weight,
                'is_fragile' => false,
                'has_chemicals' => false,
            ],
        ],
    ])->assertCreated();

    // Creation never prices: no sender branch, weight or price until
    // the actual weight is recorded by staff.
    expect($response->json('shipment.total_weight'))->toBeNull()
        ->and($response->json('shipment.total_price'))->toBeNull()
        ->and($response->json('shipment.sender_branch'))->toBeNull();

    Sanctum::actingAs(User::factory()->admin()->create());
    $weighed = test()->postJson(
        '/api/shipments/'.$response->json('shipment.id').'/actual-weight',
        ['actual_weight' => $weight],
    )->assertOk();

    return (float) $weighed->json('shipment.total_price');
}

test('an admin can create, list, show, update, and delete a shipping price', function () {
    Sanctum::actingAs($this->admin);

    $created = $this->postJson('/api/prices', [
        'source_city_id' => $this->cityA->id,
        'destination_city_id' => $this->cityB->id,
        'price_per_kg' => 400,
    ])->assertCreated()
        ->assertJsonPath('price.source_city_id', $this->cityA->id)
        ->assertJsonPath('price.destination_city_id', $this->cityB->id)
        ->json('price');

    expect((float) $created['price_per_kg'])->toBe(400.0);

    $this->getJson('/api/prices')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/prices?source_city_id={$this->cityB->id}")->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/prices/{$created['id']}")->assertOk()->assertJsonPath('price.id', $created['id']);

    $this->patchJson("/api/prices/{$created['id']}", ['price_per_kg' => 450])
        ->assertOk()
        ->assertJsonPath('price.price_per_kg', 450);

    $this->deleteJson("/api/prices/{$created['id']}")->assertOk();
    $this->getJson("/api/prices/{$created['id']}")->assertNotFound();
});

test('a city pair can only have one shipping price', function () {
    Sanctum::actingAs($this->admin);
    ShippingPrice::create([
        'source_city_id' => $this->cityA->id,
        'destination_city_id' => $this->cityB->id,
        'price_per_kg' => 400,
    ]);
    $other = ShippingPrice::create([
        'source_city_id' => $this->cityA->id,
        'destination_city_id' => $this->cityA->id,
        'price_per_kg' => 200,
    ]);

    $this->postJson('/api/prices', [
        'source_city_id' => $this->cityA->id,
        'destination_city_id' => $this->cityB->id,
        'price_per_kg' => 999,
    ])->assertUnprocessable()->assertJsonValidationErrors('source_city_id');

    // Moving the same-city price onto the existing pair conflicts as well.
    $this->patchJson("/api/prices/{$other->id}", [
        'destination_city_id' => $this->cityB->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('source_city_id');
});

test('non-admin users cannot manage shipping prices', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/prices', [
        'source_city_id' => $this->cityA->id,
        'destination_city_id' => $this->cityB->id,
        'price_per_kg' => 1000,
    ])->assertForbidden();
});

test('shipment totals follow the admin-managed per-kg pricing formula', function () {
    $sender = Branch::create([
        'name' => 'فرع الإرسال', 'status' => 'active', 'city_id' => $this->cityA->id,
    ]);
    $receiver = Branch::create([
        'name' => 'فرع الاستلام', 'status' => 'active', 'city_id' => $this->cityB->id,
    ]);
    $customer = User::factory()->create();

    // 200 per kg, created through the admin API (no base price).
    Sanctum::actingAs($this->admin);
    $price = $this->postJson('/api/prices', [
        'source_city_id' => $this->cityA->id,
        'destination_city_id' => $this->cityB->id,
        'price_per_kg' => 200,
    ])->assertCreated()->json('price');

    // Home pickup (another_address): 200 × 3kg + 0 delivery fee = 600
    expect(createShipmentForTotal($customer, $sender, $receiver, 3.0))->toBe(600.0);

    // The pickup city intra-city delivery fee is added for home pickup:
    // 600 + 500 = 1100
    Sanctum::actingAs($this->admin);
    $this->patchJson("/api/cities/{$this->cityA->id}", ['delivery_price' => 500])->assertOk();
    expect(createShipmentForTotal($customer, $sender, $receiver, 3.0))->toBe(1100.0);

    // But when the sender brings the shipment to the branch themselves
    // (branch_dropoff), no delivery fee is charged even with a fee set:
    // 200 × 3kg = 600
    expect(createShipmentForTotal($customer, $sender, $receiver, 3.0, 'branch_dropoff'))->toBe(600.0);

    // Changing the admin per-kg rate changes new shipment totals: 300 × 3 + 0 = 900
    Sanctum::actingAs($this->admin);
    $this->patchJson("/api/prices/{$price['id']}", ['price_per_kg' => 300])->assertOk();
    $this->patchJson("/api/cities/{$this->cityA->id}", ['delivery_price' => 0])->assertOk();
    expect(createShipmentForTotal($customer, $sender, $receiver, 3.0))->toBe(900.0);
});

test('shipment pricing falls back to defaults when no price row matches the route', function () {
    $sender = Branch::create([
        'name' => 'فرع مصدر', 'status' => 'active', 'city_id' => $this->cityA->id,
    ]);
    $receiver = Branch::create([
        'name' => 'فرع وجهة', 'status' => 'active', 'city_id' => $this->cityB->id,
    ]);
    $customer = User::factory()->create();

    // No shipping_prices row: 500 (default per-kg) × 2kg = 1000
    expect(createShipmentForTotal($customer, $sender, $receiver, 2.0))->toBe(1000.0);
});

test('creating a price without a per-kg rate is rejected', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/prices', [
        'source_city_id' => $this->cityA->id,
        'destination_city_id' => $this->cityB->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('price_per_kg');
});

test('a legacy price row without a per-kg rate falls back to the default rate', function () {
    $sender = Branch::create([
        'name' => 'فرع مصدر ٢', 'status' => 'active', 'city_id' => $this->cityA->id,
    ]);
    $receiver = Branch::create([
        'name' => 'فرع وجهة ٢', 'status' => 'active', 'city_id' => $this->cityB->id,
    ]);
    ShippingPrice::create([
        'source_city_id' => $this->cityA->id,
        'destination_city_id' => $this->cityB->id,
        'price_per_kg' => null,
    ]);
    $customer = User::factory()->create();

    // 500 (default per-kg) × 2kg = 1000
    expect(createShipmentForTotal($customer, $sender, $receiver, 2.0))->toBe(1000.0);
});

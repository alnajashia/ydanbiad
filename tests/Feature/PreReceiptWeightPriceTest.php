<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\ShippingPrice;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Pre-receipt rule (Ahmed, 2026-12-20): a shipment awaiting pickup
 * showed a sender branch, 2kg and 1000 although the customer never
 * entered a weight. Creation must assign no sender branch, no actual
 * weight and no price; the courier or branch employee who physically
 * receives the shipment records the actual weight, and only then is
 * the price calculated. sender_branch_id is set only at branch
 * receipt (at_source_branch).
 */
function preReceiptWorld(): array
{
    $taiz = City::create(['name_ar' => 'تعز', 'name_en' => 'Taiz', 'delivery_price' => 700]);
    $qahirah = District::create(['city_id' => $taiz->id, 'name_ar' => 'القاهرة', 'delivery_price' => 400]);
    $aden = City::create(['name_ar' => 'عدن', 'name_en' => 'Aden']);
    $adenDistrict = District::create(['city_id' => $aden->id, 'name_ar' => 'المنصورة']);

    $branchA = Branch::create(['name' => 'تعز المدينة', 'status' => 'active', 'city_id' => $taiz->id, 'district_id' => $qahirah->id]);
    $receiver = Branch::create(['name' => 'فرع عدن', 'status' => 'active', 'city_id' => $aden->id, 'district_id' => $adenDistrict->id]);

    ShippingPrice::create([
        'source_city_id' => $taiz->id,
        'destination_city_id' => $aden->id,
        'price_per_kg' => 200,
    ]);

    return compact('taiz', 'qahirah', 'aden', 'branchA', 'receiver');
}

function preReceiptManager(Branch $branch): User
{
    $user = User::factory()->branchManager()->create();
    Employee::factory()->create(['user_id' => $user->id, 'branch_id' => $branch->id]);

    return $user;
}

function preReceiptPayload(array $world, array $overrides = []): array
{
    return array_merge([
        'recipient_name' => 'محمد عبدالله',
        'recipient_phone' => '777123456',
        'receiver_branch_id' => $world['receiver']->id,
        'pickup_method' => 'another_address',
        'pickup_city_id' => $world['taiz']->id,
        'pickup_district_id' => $world['qahirah']->id,
        'pickup_person' => 'أحمد علي',
        'pickup_address' => 'تعز - القاهرة',
        'pickup_date' => '2026-12-20',
        // Two parcels, no weight entered by the customer.
        'parcels' => [
            ['type' => 'documents', 'item_count' => 1],
            ['type' => 'documents', 'item_count' => 1],
        ],
    ], $overrides);
}

test('creation with two unweighed parcels invents no branch, weight or price', function () {
    $world = preReceiptWorld();
    Sanctum::actingAs(User::factory()->create());

    $created = $this->postJson('/api/customer/shipments', preReceiptPayload($world, [
        // Old clients may still send these; all must be ignored.
        'sender_branch_id' => $world['branchA']->id,
        'pickup_branch' => 'تعز المدينة',
    ]))->assertCreated()
        ->assertJsonPath('shipment.status', 'awaiting_pickup')
        ->assertJsonPath('shipment.sender_branch', null)
        ->assertJsonPath('shipment.pickup_branch_name', null)
        ->assertJsonPath('shipment.total_weight', null)
        ->assertJsonPath('shipment.total_price', null)
        ->json('shipment');

    $shipment = Shipment::query()->findOrFail($created['id']);
    expect($shipment->sender_branch_id)->toBeNull()
        ->and($shipment->pickup_branch_name)->toBeNull()
        ->and($shipment->price_id)->toBeNull()
        ->and($shipment->total_weight)->toBeNull()
        ->and($shipment->total_price)->toBeNull()
        ->and($shipment->parcels)->toHaveCount(2)
        ->and($shipment->parcels->pluck('weight')->all())->toBe([null, null]);
});

test('courier records the actual weight at pickup and the price follows; sender branch stays null', function () {
    $world = preReceiptWorld();
    Sanctum::actingAs(User::factory()->create());
    $created = $this->postJson('/api/customer/shipments', preReceiptPayload($world))
        ->assertCreated()->json('shipment');

    $courier = User::factory()->courier()->create();
    Sanctum::actingAs(preReceiptManager($world['branchA']));
    $this->postJson("/api/shipments/{$created['id']}/assign-pickup-courier", [
        'user_id' => $courier->id,
    ])->assertOk()
        ->assertJsonPath('shipment.sender_branch', null)
        ->assertJsonPath('shipment.total_price', null);

    $code = Shipment::query()->findOrFail($created['id'])->verifications()->value('code');

    Sanctum::actingAs($courier);
    $this->postJson("/api/courier/tasks/{$created['id']}/verify-pickup", [
        'code' => $code,
        'actual_weight' => 2.0,
    ])->assertOk()
        ->assertJsonPath('shipment.status', 'to_source_branch')
        // 200/kg × 2kg + district pickup fee 400.
        ->assertJsonPath('shipment.total_weight', 2)
        ->assertJsonPath('shipment.total_price', 800);

    expect(Shipment::query()->findOrFail($created['id'])->sender_branch_id)->toBeNull();

    // Branch receipt assigns the sender branch and keeps the price.
    Sanctum::actingAs(tripsEmployeeFor($world['branchA']));
    $this->postJson("/api/shipments/{$created['id']}/verify-branch-handover", [
        'code' => $code,
    ])->assertOk()->assertJsonPath('shipment.status', 'at_source_branch');

    $shipment = Shipment::query()->findOrFail($created['id']);
    expect($shipment->sender_branch_id)->toBe($world['branchA']->id)
        ->and((float) $shipment->total_weight)->toBe(2.0)
        ->and((float) $shipment->total_price)->toBe(800.0);
});

test('dropoff is weighed by the branch employee at receipt, which assigns the sender branch', function () {
    $world = preReceiptWorld();
    $user = User::factory()->create();
    Customer::factory()->create([
        'user_id' => $user->id,
        'city_id' => $world['taiz']->id,
        'district_id' => $world['qahirah']->id,
    ]);
    Sanctum::actingAs($user);
    $created = $this->postJson('/api/customer/shipments', preReceiptPayload($world, [
        'pickup_method' => 'branch_dropoff',
        'pickup_city_id' => null,
        'pickup_district_id' => null,
        'pickup_date' => null,
    ]))->assertCreated()
        ->assertJsonPath('shipment.sender_branch', null)
        ->assertJsonPath('shipment.total_price', null)
        ->json('shipment');

    $code = Shipment::query()->findOrFail($created['id'])->verifications()->value('code');

    Sanctum::actingAs(tripsEmployeeFor($world['branchA']));
    $this->postJson("/api/shipments/{$created['id']}/verify-branch-handover", [
        'code' => $code,
        'actual_weight' => 3.0,
    ])->assertOk()
        ->assertJsonPath('shipment.status', 'at_source_branch')
        // Taiz→Aden 200 × 3kg, no pickup fee for dropoff.
        ->assertJsonPath('shipment.total_weight', 3)
        ->assertJsonPath('shipment.total_price', 600);

    expect(Shipment::query()->findOrFail($created['id'])->sender_branch_id)
        ->toBe($world['branchA']->id);
});

test('receipt without a weight leaves the price null until the branch weighs it', function () {
    $world = preReceiptWorld();
    Sanctum::actingAs(User::factory()->create());
    $created = $this->postJson('/api/customer/shipments', preReceiptPayload($world, [
        'pickup_method' => 'branch_dropoff',
        'pickup_city_id' => null,
        'pickup_district_id' => null,
        'pickup_date' => null,
    ]))->assertCreated()->json('shipment');

    $code = Shipment::query()->findOrFail($created['id'])->verifications()->value('code');

    Sanctum::actingAs(tripsEmployeeFor($world['branchA']));
    $this->postJson("/api/shipments/{$created['id']}/verify-branch-handover", [
        'code' => $code,
    ])->assertOk()
        ->assertJsonPath('shipment.status', 'at_source_branch')
        ->assertJsonPath('shipment.total_weight', null)
        ->assertJsonPath('shipment.total_price', null);

    // Another branch may not weigh a shipment this branch holds.
    Sanctum::actingAs(tripsEmployeeFor($world['receiver']));
    $this->postJson("/api/shipments/{$created['id']}/actual-weight", [
        'actual_weight' => 2.0,
    ])->assertForbidden();

    // The holding branch weighs it: price calculated from the actual
    // weight, sender branch unchanged.
    Sanctum::actingAs(tripsEmployeeFor($world['branchA']));
    $this->postJson("/api/shipments/{$created['id']}/actual-weight", [
        'actual_weight' => 2.0,
    ])->assertOk()
        ->assertJsonPath('shipment.total_weight', 2)
        ->assertJsonPath('shipment.total_price', 400);

    $shipment = Shipment::query()->findOrFail($created['id']);
    expect($shipment->sender_branch_id)->toBe($world['branchA']->id);
});

test('the correction migration nulls invented pre-receipt values and leaves received shipments alone', function () {
    $world = preReceiptWorld();
    $customer = Customer::factory()->create();

    $make = fn (string $status, ?string $previous = null): Shipment => Shipment::query()->create([
        'tracking_number' => 'YB-'.strtoupper(uniqid()),
        'customer_id' => $customer->id,
        'status' => $status,
        'previous_status' => $previous,
        'recipient_name' => 'محمد عبدالله',
        'recipient_phone' => '777123456',
        'sender_branch_id' => $world['branchA']->id,
        'receiver_branch_id' => $world['receiver']->id,
        'pickup_branch_name' => 'تعز المدينة',
        'total_weight' => 2.0,
        'total_price' => 1000,
    ]);

    $awaiting = $make('awaiting_pickup');
    $toBranch = $make('to_source_branch');
    $held = $make('on_hold', 'awaiting_pickup');
    $received = $make('at_source_branch');
    $awaiting->parcels()->create(['type_code' => 'documents', 'item_count' => 1, 'weight' => 1.0]);

    $migration = require database_path(
        'migrations/2026_12_20_223000_pre_receipt_shipment_weight_price_nullable.php'
    );
    $migration->up();

    foreach ([$awaiting, $toBranch, $held] as $shipment) {
        $fresh = $shipment->fresh();
        expect($fresh->sender_branch_id)->toBeNull()
            ->and($fresh->pickup_branch_name)->toBeNull()
            ->and($fresh->total_weight)->toBeNull()
            ->and($fresh->total_price)->toBeNull();
    }
    expect($awaiting->fresh()->parcels->first()->weight)->toBeNull();

    $fresh = $received->fresh();
    expect($fresh->sender_branch_id)->toBe($world['branchA']->id)
        ->and((float) $fresh->total_weight)->toBe(2.0)
        ->and((float) $fresh->total_price)->toBe(1000.0);
});

test('courier price preview prices the weighed shipment before the code, without persisting', function () {
    // Route تعز → تعز المدينة (same city): no shipping_prices row
    // exists for it, so the default 500/kg applies. The courier
    // weighs 1.10kg and shows the sender the price BEFORE the
    // pickup code — this must never read 0.
    $world = preReceiptWorld();
    // One branch per district (2026-12-23): the Taiz receiver sits
    // in its own district, not القاهرة with branch A.
    $taizReceiverDistrict = District::create([
        'city_id' => $world['taiz']->id, 'name_ar' => 'المظفر',
    ]);
    $taizReceiver = Branch::create([
        'name' => 'فرع تعز المدينة للتسليم', 'status' => 'active',
        'city_id' => $world['taiz']->id, 'district_id' => $taizReceiverDistrict->id,
    ]);
    Sanctum::actingAs(User::factory()->create());
    $created = $this->postJson('/api/customer/shipments', preReceiptPayload($world, [
        'receiver_branch_id' => $taizReceiver->id,
    ]))->assertCreated()->json('shipment');

    $courier = User::factory()->courier()->create();
    Shipment::query()->whereKey($created['id'])->update(['pickup_courier_id' => $courier->id]);

    // Another courier cannot preview a task that is not theirs.
    Sanctum::actingAs(User::factory()->courier()->create());
    $this->postJson("/api/courier/tasks/{$created['id']}/price-preview", [
        'actual_weight' => 1.10,
    ])->assertNotFound();

    Sanctum::actingAs($courier);
    // 500 (default, no row) × 1.10kg = 550 shipping + 400 district
    // pickup fee = 950 total.
    $this->postJson("/api/courier/tasks/{$created['id']}/price-preview", [
        'actual_weight' => 1.10,
    ])->assertOk()
        ->assertJsonPath('price.price_per_kg', 500)
        ->assertJsonPath('price.total_weight', 1.1)
        ->assertJsonPath('price.weight_charge', 550)
        ->assertJsonPath('price.pickup_fee', 400)
        ->assertJsonPath('price.shipment_price', 950)
        ->assertJsonPath('price.delivery_price', null)
        ->assertJsonPath('price.total_price', 950)
        ->assertJsonPath('price.grand_total', 950);

    // Preview persists nothing: still unweighed, unpriced, no
    // sender branch, still awaiting pickup.
    $shipment = Shipment::query()->findOrFail($created['id']);
    expect($shipment->status->value)->toBe('awaiting_pickup')
        ->and($shipment->sender_branch_id)->toBeNull()
        ->and($shipment->total_weight)->toBeNull()
        ->and($shipment->total_price)->toBeNull();

    // Verify-pickup with the same weight stores exactly the
    // previewed total.
    $code = $shipment->verifications()->value('code');
    $this->postJson("/api/courier/tasks/{$created['id']}/verify-pickup", [
        'code' => $code,
        'actual_weight' => 1.10,
    ])->assertOk()
        ->assertJsonPath('shipment.total_weight', 1.1)
        ->assertJsonPath('shipment.total_price', 950);
});

test('a zero price_per_kg row falls back to the default rate instead of totalling 0', function () {
    $world = preReceiptWorld();
    ShippingPrice::create([
        'source_city_id' => $world['taiz']->id,
        'destination_city_id' => $world['taiz']->id,
        'price_per_kg' => 0,
    ]);
    // One branch per district (2026-12-23): the Taiz receiver sits
    // in its own district, not القاهرة with branch A.
    $taizReceiverDistrict = District::create([
        'city_id' => $world['taiz']->id, 'name_ar' => 'المظفر',
    ]);
    $taizReceiver = Branch::create([
        'name' => 'فرع تعز المدينة للتسليم', 'status' => 'active',
        'city_id' => $world['taiz']->id, 'district_id' => $taizReceiverDistrict->id,
    ]);
    Sanctum::actingAs(User::factory()->create());
    $created = $this->postJson('/api/customer/shipments', preReceiptPayload($world, [
        'receiver_branch_id' => $taizReceiver->id,
    ]))->assertCreated()->json('shipment');

    $courier = User::factory()->courier()->create();
    Shipment::query()->whereKey($created['id'])->update(['pickup_courier_id' => $courier->id]);

    Sanctum::actingAs($courier);
    // Weight 1kg: 500 × 1 + 400 pickup fee = 900, never 0.
    $this->postJson("/api/courier/tasks/{$created['id']}/price-preview", [
        'actual_weight' => 1,
    ])->assertOk()
        ->assertJsonPath('price.price_per_kg', 500)
        ->assertJsonPath('price.weight_charge', 500)
        ->assertJsonPath('price.pickup_fee', 400)
        ->assertJsonPath('price.shipment_price', 900)
        ->assertJsonPath('price.grand_total', 900);
});

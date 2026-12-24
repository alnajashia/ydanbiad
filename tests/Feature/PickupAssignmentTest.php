<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\ShippingPrice;
use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Pickup-assignment redesign (2026-12-16): sender branch unassigned
 * at creation, district/city pickup fee, branch pickup queue with
 * first-claim-wins, courier SMS stored, sender branch set on branch
 * receipt, branch delivery_price column dropped.
 */
function pickupWorld(): array
{
    $taiz = City::create(['name_ar' => 'تعز', 'name_en' => 'Taiz', 'delivery_price' => 700]);
    $saber = District::create(['city_id' => $taiz->id, 'name_ar' => 'صبر الموادم']);
    $qahirah = District::create(['city_id' => $taiz->id, 'name_ar' => 'القاهرة', 'delivery_price' => 400]);
    $aden = City::create(['name_ar' => 'عدن', 'name_en' => 'Aden']);
    $adenDistrict = District::create(['city_id' => $aden->id, 'name_ar' => 'المنصورة']);

    // One branch per district (2026-12-23): branch B sits in
    // another Taiz district, not القاهرة with branch A.
    $mudhaffar = District::create(['city_id' => $taiz->id, 'name_ar' => 'المظفر']);
    $branchA = Branch::create(['name' => 'فرع القاهرة', 'status' => 'active', 'city_id' => $taiz->id, 'district_id' => $qahirah->id]);
    $branchB = Branch::create(['name' => 'فرع المظفر', 'status' => 'active', 'city_id' => $taiz->id, 'district_id' => $mudhaffar->id]);
    $receiver = Branch::create(['name' => 'فرع عدن', 'status' => 'active', 'city_id' => $aden->id, 'district_id' => $adenDistrict->id]);

    ShippingPrice::create([
        'source_city_id' => $taiz->id,
        'destination_city_id' => $aden->id,
        'price_per_kg' => 200,
    ]);

    return compact('taiz', 'saber', 'qahirah', 'aden', 'branchA', 'branchB', 'receiver');
}

function pickupManager(Branch $branch): User
{
    $user = User::factory()->branchManager()->create();
    Employee::factory()->create(['user_id' => $user->id, 'branch_id' => $branch->id]);

    return $user;
}

function pickupPayload(array $world, array $overrides = []): array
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
        'parcels' => [['type' => 'documents', 'item_count' => 1, 'weight' => 2.0]],
    ], $overrides);
}

test('branches table no longer has delivery_price', function () {
    expect(Schema::hasColumn('branches', 'delivery_price'))->toBeFalse()
        ->and(Schema::hasColumn('cities', 'delivery_price'))->toBeTrue()
        ->and(Schema::hasColumn('districts', 'delivery_price'))->toBeTrue()
        ->and(Schema::hasColumn('shipments', 'pickup_assigned_branch_id'))->toBeTrue();
});

test('creation leaves sender branch, weight and price unassigned; district fee applies at weighing', function () {
    $world = pickupWorld();
    Sanctum::actingAs(User::factory()->create());

    // Even if an old client still sends sender_branch_id and a parcel
    // weight, creation assigns no sender branch, no weight, no price.
    $created = $this->postJson('/api/customer/shipments', pickupPayload($world, [
        'sender_branch_id' => $world['branchA']->id,
    ]))->assertCreated()->json('shipment');

    expect($created['total_weight'])->toBeNull()
        ->and($created['total_price'])->toBeNull()
        ->and($created['sender_branch'])->toBeNull()
        ->and($created['pickup_branch_name'])->toBeNull()
        ->and($created['pickup_city_id'])->toBe($world['taiz']->id)
        ->and($created['pickup_district_id'])->toBe($world['qahirah']->id);

    $shipment = Shipment::query()->findOrFail($created['id']);
    expect($shipment->sender_branch_id)->toBeNull()
        ->and($shipment->total_weight)->toBeNull()
        ->and($shipment->total_price)->toBeNull()
        ->and($shipment->parcels->first()->weight)->toBeNull();

    // Once the actual weight is recorded: 200/kg × 2kg + district
    // fee 400 = 800.
    Sanctum::actingAs(User::factory()->admin()->create());
    $weighed = $this->postJson("/api/shipments/{$created['id']}/actual-weight", [
        'actual_weight' => 2.0,
    ])->assertOk()->json('shipment');
    expect((float) $weighed['total_weight'])->toBe(2.0)
        ->and((float) $weighed['total_price'])->toBe(800.0)
        ->and($shipment->fresh()->sender_branch_id)->toBeNull();
});

test('pickup fee falls back to city price for a district without price or branch', function () {
    $world = pickupWorld();
    Sanctum::actingAs(User::factory()->create());

    // صبر الموادم: no branch, no district price → Taiz city price 700,
    // applied when the actual weight is recorded (200 × 2 + 700).
    $created = $this->postJson('/api/customer/shipments', pickupPayload($world, [
        'pickup_district_id' => $world['saber']->id,
    ]))->assertCreated()->json('shipment');

    expect($created['total_price'])->toBeNull();
    Sanctum::actingAs(User::factory()->admin()->create());
    $weighed = $this->postJson("/api/shipments/{$created['id']}/actual-weight", [
        'actual_weight' => 2.0,
    ])->assertOk()->json('shipment');
    expect((float) $weighed['total_price'])->toBe(1100.0);
});

test('another_address requires pickup city and district, slot and date optional', function () {
    $world = pickupWorld();
    Sanctum::actingAs(User::factory()->create());

    $payload = pickupPayload($world);
    unset($payload['pickup_city_id'], $payload['pickup_district_id'], $payload['pickup_date']);
    $this->postJson('/api/customer/shipments', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['pickup_city_id', 'pickup_district_id']);

    // No pickup_slot anywhere above; dropoff needs no date either.
    $created = $this->postJson('/api/customer/shipments', pickupPayload($world, [
        'pickup_method' => 'branch_dropoff',
        'pickup_city_id' => null,
        'pickup_district_id' => null,
        'pickup_date' => null,
    ]))->assertCreated()->json('shipment');

    // No weight or price at creation; weighed later with the source
    // city unknown → 500 fallback × 2kg, transport only.
    expect($created['total_weight'])->toBeNull()
        ->and($created['total_price'])->toBeNull()
        ->and($created['schedule'] ?? null)->toBeNull();
    Sanctum::actingAs(User::factory()->admin()->create());
    $weighed = $this->postJson("/api/shipments/{$created['id']}/actual-weight", [
        'actual_weight' => 2.0,
    ])->assertOk()->json('shipment');
    expect((float) $weighed['total_price'])->toBe(1000.0);
});

test('dropoff pricing uses the sender registered city', function () {
    $world = pickupWorld();
    $user = User::factory()->create();
    Customer::factory()->create([
        'user_id' => $user->id,
        'city_id' => $world['taiz']->id,
        'district_id' => $world['qahirah']->id,
    ]);
    Sanctum::actingAs($user);

    $created = $this->postJson('/api/customer/shipments', pickupPayload($world, [
        'pickup_method' => 'branch_dropoff',
        'pickup_city_id' => null,
        'pickup_district_id' => null,
        'pickup_date' => null,
    ]))->assertCreated()->json('shipment');

    // No price at creation; weighed later: Taiz→Aden 200 × 2kg,
    // no pickup fee for dropoff.
    expect($created['total_price'])->toBeNull();
    Sanctum::actingAs(User::factory()->admin()->create());
    $weighed = $this->postJson("/api/shipments/{$created['id']}/actual-weight", [
        'actual_weight' => 2.0,
    ])->assertOk()->json('shipment');
    expect((float) $weighed['total_price'])->toBe(400.0);
});

test('current_address derives pickup location from the registered profile', function () {
    $world = pickupWorld();
    $user = User::factory()->create();
    Customer::factory()->create([
        'user_id' => $user->id,
        'city_id' => $world['taiz']->id,
        'district_id' => $world['qahirah']->id,
    ]);
    Sanctum::actingAs($user);

    $created = $this->postJson('/api/customer/shipments', pickupPayload($world, [
        'pickup_method' => 'current_address',
        'pickup_city_id' => null,
        'pickup_district_id' => null,
    ]))->assertCreated()->json('shipment');

    expect($created['pickup_city_id'])->toBe($world['taiz']->id)
        ->and($created['pickup_district_id'])->toBe($world['qahirah']->id)
        ->and($created['total_weight'])->toBeNull()
        ->and($created['total_price'])->toBeNull();
    Sanctum::actingAs(User::factory()->admin()->create());
    $weighed = $this->postJson("/api/shipments/{$created['id']}/actual-weight", [
        'actual_weight' => 2.0,
    ])->assertOk()->json('shipment');
    expect((float) $weighed['total_price'])->toBe(800.0);
});

test('queue shows the shipment to district branches and first claim wins with courier SMS', function () {
    $world = pickupWorld();
    $sender = User::factory()->create(['full_name' => 'أحمد المرسل', 'phone' => '777000111']);
    Sanctum::actingAs($sender);
    $created = $this->postJson('/api/customer/shipments', pickupPayload($world))
        ->assertCreated()->json('shipment');

    // The القاهرة branch (the pickup district's one branch) sees
    // it with sender details; the المظفر branch in the same city
    // does not, because the pickup district has its own branch.
    Sanctum::actingAs(pickupManager($world['branchA']));
    $queue = $this->getJson('/api/branch/pickup-queue')->assertOk()->json('shipments');
    expect(collect($queue)->pluck('id'))->toContain($created['id'])
        ->and($queue[0]['sender_phone'])->toBe('777000111')
        ->and($queue[0]['tracking_number'])->toBe($created['tracking_number']);

    Sanctum::actingAs(pickupManager($world['branchB']));
    $queue = $this->getJson('/api/branch/pickup-queue')->assertOk()->json('shipments');
    expect(collect($queue)->pluck('id'))->not->toContain($created['id']);

    $courier = User::factory()->courier()->create(['phone' => '777222333']);
    Sanctum::actingAs(pickupManager($world['branchA']));
    $this->postJson("/api/shipments/{$created['id']}/assign-pickup-courier", [
        'user_id' => $courier->id,
    ])->assertOk()
        ->assertJsonPath('shipment.pickup_assigned_branch_id', $world['branchA']->id);

    $shipment = Shipment::query()->findOrFail($created['id']);
    expect($shipment->sender_branch_id)->toBeNull()
        ->and($shipment->pickup_courier_id)->toBe($courier->id);

    $sms = SmsMessage::query()
        ->where('purpose', 'courier_pickup_assigned')
        ->where('shipment_id', $created['id'])
        ->firstOrFail();
    expect($sms->recipient_phone)->toBe('777222333')
        ->and($sms->status)->toBe('queued')
        ->and($sms->body)->toContain($created['tracking_number'])
        ->and($sms->body)->toContain('777000111')
        ->and($sms->body)->not->toContain('http');

    // Gone from the other branch's queue; second claim is refused.
    Sanctum::actingAs(pickupManager($world['branchB']));
    $queue = $this->getJson('/api/branch/pickup-queue')->assertOk()->json('shipments');
    expect(collect($queue)->pluck('id'))->not->toContain($created['id']);

    $otherCourier = User::factory()->courier()->create();
    // The other-district branch cannot claim it at all now that the
    // pickup district has its one branch and it already claimed.
    $this->postJson("/api/shipments/{$created['id']}/assign-pickup-courier", [
        'user_id' => $otherCourier->id,
    ])->assertForbidden();
});

test('queue falls back to city branches when the pickup district has no branch', function () {
    $world = pickupWorld();
    Sanctum::actingAs(User::factory()->create());
    $created = $this->postJson('/api/customer/shipments', pickupPayload($world, [
        'pickup_district_id' => $world['saber']->id,
    ]))->assertCreated()->json('shipment');

    Sanctum::actingAs(pickupManager($world['branchA']));
    $queue = $this->getJson('/api/branch/pickup-queue')->assertOk()->json('shipments');
    expect(collect($queue)->pluck('id'))->toContain($created['id']);

    // A branch in another city does not see it.
    Sanctum::actingAs(pickupManager($world['receiver']));
    $queue = $this->getJson('/api/branch/pickup-queue')->assertOk()->json('shipments');
    expect(collect($queue)->pluck('id'))->not->toContain($created['id']);
});

test('dropoff receipt at any branch sets the sender branch', function () {
    $world = pickupWorld();
    $user = User::factory()->create();
    Customer::factory()->create([
        'user_id' => $user->id,
        'city_id' => $world['taiz']->id,
        'district_id' => $world['qahirah']->id,
    ]);
    Sanctum::actingAs($user);
    $created = $this->postJson('/api/customer/shipments', pickupPayload($world, [
        'pickup_method' => 'branch_dropoff',
        'pickup_city_id' => null,
        'pickup_district_id' => null,
        'pickup_date' => null,
    ]))->assertCreated()->json('shipment');

    $shipment = Shipment::query()->findOrFail($created['id']);
    $code = $shipment->verifications()->value('code');

    // Dropoff shipments never appear in the pickup queue.
    Sanctum::actingAs(pickupManager($world['branchA']));
    $queue = $this->getJson('/api/branch/pickup-queue')->assertOk()->json('shipments');
    expect(collect($queue)->pluck('id'))->not->toContain($created['id']);

    // Employee of branch B confirms receipt with the pickup code.
    Sanctum::actingAs(tripsEmployeeFor($world['branchB']));
    $this->postJson("/api/shipments/{$created['id']}/verify-branch-handover", [
        'code' => $code,
    ])->assertOk()->assertJsonPath('shipment.status', 'at_source_branch');

    expect($shipment->fresh()->sender_branch_id)->toBe($world['branchB']->id);
});

test('admin city and district CRUD accepts and returns delivery_price', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $city = $this->postJson('/api/cities', [
        'name_ar' => 'الحديدة', 'name_en' => 'Al Hudaydah', 'delivery_price' => 600,
    ])->assertCreated()->assertJsonPath('city.delivery_price', 600)->json('city');

    $district = $this->postJson('/api/districts', [
        'city_id' => $city['id'], 'name_ar' => 'الحوك', 'delivery_price' => 350,
    ])->assertCreated()->assertJsonPath('district.delivery_price', 350)->json('district');

    $this->patchJson("/api/districts/{$district['id']}", ['delivery_price' => null])
        ->assertOk()->assertJsonPath('district.delivery_price', null);

    $this->patchJson("/api/cities/{$city['id']}", ['delivery_price' => 650])
        ->assertOk()->assertJsonPath('city.delivery_price', 650);
});

test('branch manager tracks claimed and received shipments with status filter', function () {
    $world = pickupWorld();
    Sanctum::actingAs(User::factory()->create());
    $created = $this->postJson('/api/customer/shipments', pickupPayload($world))
        ->assertCreated()->json('shipment');

    $courier = User::factory()->courier()->create(['full_name' => 'موصل الفرع', 'phone' => '777222333']);
    Sanctum::actingAs(pickupManager($world['branchA']));
    $this->postJson("/api/shipments/{$created['id']}/assign-pickup-courier", [
        'user_id' => $courier->id,
    ])->assertOk();

    $tracking = $this->getJson('/api/branch-manager/pickup-tracking')
        ->assertOk()->json('shipments');
    expect(collect($tracking)->pluck('id'))->toContain($created['id'])
        ->and($tracking[0]['status'])->toBe('awaiting_pickup')
        ->and($tracking[0]['status_label'])->not->toBeNull()
        ->and($tracking[0]['pickup_courier']['phone'])->toBe('777222333')
        ->and($tracking[0]['pickup_assigned_at'])->not->toBeNull();

    $filtered = $this->getJson('/api/branch-manager/pickup-tracking?status=delivered')
        ->assertOk()->json('shipments');
    expect(collect($filtered)->pluck('id'))->not->toContain($created['id']);

    // The other branch does not track it.
    Sanctum::actingAs(pickupManager($world['branchB']));
    $tracking = $this->getJson('/api/branch-manager/pickup-tracking')
        ->assertOk()->json('shipments');
    expect(collect($tracking)->pluck('id'))->not->toContain($created['id']);
});

test('pickup queue lists the newest shipment first across pages', function () {
    $world = pickupWorld();
    Sanctum::actingAs(User::factory()->create());

    $ids = [];
    foreach (range(1, 4) as $i) {
        $ids[] = $this->postJson('/api/customer/shipments', pickupPayload($world))
            ->assertCreated()->json('shipment.id');
    }

    // Oldest → newest, with the last two sharing a created_at second
    // so the id tiebreak decides between them.
    $times = ['2026-12-20 10:00:00', '2026-12-21 10:00:00', '2026-12-22 10:00:00', '2026-12-22 10:00:00'];
    foreach ($ids as $index => $id) {
        Shipment::query()->whereKey($id)->update(['created_at' => $times[$index]]);
    }

    Sanctum::actingAs(pickupManager($world['branchA']));

    $page1 = $this->getJson('/api/branch/pickup-queue?per_page=2&page=1')
        ->assertOk()->json('shipments');
    $page2 = $this->getJson('/api/branch/pickup-queue?per_page=2&page=2')
        ->assertOk()->json('shipments');

    expect(collect($page1)->pluck('id')->all())->toBe([$ids[3], $ids[2]])
        ->and(collect($page2)->pluck('id')->all())->toBe([$ids[1], $ids[0]]);
});

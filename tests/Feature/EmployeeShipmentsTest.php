<?php

use App\Features\Customers\Domain\Enums\VerificationType;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\CustomerNotification;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\ShippingPrice;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * A shipment owned by a customer whose user carries the given phone —
 * used to prove the employee search also matches the sender's phone.
 */
function phase6ShipmentForCustomerPhone(
    Branch $source,
    Branch $destination,
    string $senderPhone,
    string $status = 'awaiting_pickup',
): Shipment {
    $sender = User::factory()->create(['phone' => $senderPhone]);
    $customer = Customer::factory()->create(['user_id' => $sender->id]);

    $shipment = tripsShipment($source, $destination, $status);
    $shipment->update(['customer_id' => $customer->id]);

    return $shipment;
}

/*
|--------------------------------------------------------------------------
| Search — branch scoping & match fields
|--------------------------------------------------------------------------
*/

test('an employee searches own branch shipments by tracking number, recipient and sender phone', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $shipment = phase6ShipmentForCustomerPhone($source, $destination, '777555444');

    Sanctum::actingAs(tripsEmployeeFor($source));

    // By tracking number.
    $this->getJson('/api/employee/shipments/search?q='.$shipment->tracking_number)
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $shipment->id)
        ->assertJsonPath('counts.all', 1);

    // By recipient phone (tripsShipment default recipient).
    $this->getJson('/api/employee/shipments/search?q=777000111')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $shipment->id);

    // By recipient name (tripsShipment default recipient name).
    $this->getJson('/api/employee/shipments/search?q='.urlencode('مستلم تجريبي'))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $shipment->id);

    // By the sender customer's own phone.
    $this->getJson('/api/employee/shipments/search?q=777555444')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $shipment->id);

    // The receiver side of the journey is searchable too.
    Sanctum::actingAs(tripsEmployeeFor($destination));
    $this->getJson('/api/employee/shipments/search?q='.$shipment->tracking_number)
        ->assertOk()
        ->assertJsonPath('meta.total', 1);
});

test('shipments of unrelated branches are invisible to the employee', function () {
    $myBranch = tripsSourceBranch();
    $otherA = tripsThirdBranch();
    $otherB = tripsMakeBranch('الحديدة', 'Hodeidah', 'فرع الحديدة للعمليات');
    $foreign = tripsShipment($otherA, $otherB, 'awaiting_pickup');

    Sanctum::actingAs(tripsEmployeeFor($myBranch));

    $this->getJson('/api/employee/shipments/search?q='.$foreign->tracking_number)
        ->assertOk()
        ->assertJsonPath('meta.total', 0)
        ->assertJsonPath('counts.all', 0);

    $this->getJson("/api/employee/shipments/{$foreign->id}")
        ->assertNotFound();
});

test('a branch manager searches own branch shipments and cannot see other branches', function () {
    $myBranch = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $own = tripsShipment($myBranch, $destination, 'at_source_branch');
    $foreign = tripsShipment(tripsThirdBranch(), tripsMakeBranch('الحديدة', 'Hodeidah', 'فرع الحديدة للعمليات'), 'at_source_branch');

    $manager = User::factory()->branchManager()->create();
    Employee::factory()->create(['user_id' => $manager->id, 'branch_id' => $myBranch->id]);
    Sanctum::actingAs($manager);

    // Own branch's shipments are listed (sender side here)…
    $this->getJson('/api/employee/shipments/search')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $own->id)
        ->assertJsonPath('counts.all', 1);

    $this->getJson("/api/employee/shipments/{$own->id}")
        ->assertOk()
        ->assertJsonPath('shipment.id', $own->id);

    // …while another branch's shipment stays invisible.
    $this->getJson('/api/employee/shipments/search?q='.$foreign->tracking_number)
        ->assertOk()
        ->assertJsonPath('meta.total', 0);

    $this->getJson("/api/employee/shipments/{$foreign->id}")
        ->assertNotFound();
});

test('the employee search filters by status', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    tripsShipment($source, $destination, 'awaiting_pickup');
    $held = tripsShipment($source, $destination, 'at_source_branch');

    Sanctum::actingAs(tripsEmployeeFor($source));

    $this->getJson('/api/employee/shipments/search?status=at_source_branch')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $held->id)
        ->assertJsonPath('counts.all', 2)
        ->assertJsonPath('counts.at_source_branch', 1)
        ->assertJsonPath('counts.awaiting_pickup', 1);
});

test('employee shipment endpoints require an employee profile', function () {
    $profileLess = User::factory()->employee(withProfile: false)->create();

    Sanctum::actingAs($profileLess);

    $this->getJson('/api/employee/shipments/search')->assertForbidden();
    $this->getJson('/api/employee/shipments/1')->assertForbidden();
});

test('non employees cannot use the employee shipment endpoints', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/employee/shipments/search')->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| Detail — parcels, customer, verification metadata (never raw codes)
|--------------------------------------------------------------------------
*/

test('the employee detail shows parcels, customer and verification states without raw codes', function () {
    $source = tripsSourceBranch();
    $shipment = phase6ShipmentForCustomerPhone($source, tripsDestinationBranch(), '777555444', 'in_transit');

    $shipment->parcels()->create([
        'type_code' => 'documents',
        'description' => 'ملفات جامعية',
        'item_count' => 2,
        'weight' => 1.5,
    ]);

    $shipment->verifications()->create([
        'verification_type' => VerificationType::PickupFromCustomer,
        'code' => '998877',
        'recipient_phone' => '777555444',
        'expires_at' => now()->addDays(3),
    ]);
    $shipment->verifications()->create([
        'verification_type' => VerificationType::DeliveryToRecipient,
        'code' => '554433',
        'recipient_phone' => '777000111',
        'expires_at' => now()->subDay(),
    ]);

    Sanctum::actingAs(tripsEmployeeFor($source));

    $response = $this->getJson("/api/employee/shipments/{$shipment->id}")
        ->assertOk()
        ->assertJsonPath('shipment.id', $shipment->id)
        ->assertJsonPath('shipment.customer.phone', '777555444')
        ->assertJsonPath('shipment.parcels.0.description', 'ملفات جامعية')
        ->assertJsonCount(2, 'shipment.verifications')
        ->assertJsonPath('shipment.verifications.0.type', 'pickup_from_customer')
        ->assertJsonPath('shipment.verifications.0.verified', false)
        ->assertJsonPath('shipment.verifications.0.expired', false)
        ->assertJsonPath('shipment.verifications.1.type', 'delivery_to_recipient')
        ->assertJsonPath('shipment.verifications.1.expired', true);

    // The raw codes of any party must never leak into the response.
    foreach (['998877', '554433'] as $code) {
        expect($response->getContent())->not->toContain($code);
    }
});

/*
|--------------------------------------------------------------------------
| Warehouse transfer
|--------------------------------------------------------------------------
*/

test('an employee initiates a warehouse transfer and the shipment waits at the branch', function () {
    $source = tripsSourceBranch();
    $shipment = tripsShipment($source, tripsDestinationBranch(), 'at_source_branch');

    Sanctum::actingAs(tripsEmployeeFor($source));

    $this->postJson("/api/employee/shipments/{$shipment->id}/transfer-to-warehouse")
        ->assertOk()
        ->assertJsonPath('shipment.status', 'at_source_branch')
        ->assertJsonPath('shipment.warehouse_state', 'not_transferred')
        ->assertJsonPath('warehouse_transfer.status', 'pending');

    $shipment->refresh();
    expect($shipment->status->value)->toBe('at_source_branch')
        ->and($shipment->warehouse_state->value)->toBe('not_transferred')
        ->and($shipment->trackingEvents()->where('status', 'at_source_branch')->exists())->toBeFalse();
});

test('an employee cannot transfer a shipment held at another branch', function () {
    $shipment = tripsShipment(tripsSourceBranch(), tripsDestinationBranch(), 'at_source_branch');

    Sanctum::actingAs(tripsEmployeeFor(tripsThirdBranch()));

    $this->postJson("/api/employee/shipments/{$shipment->id}/transfer-to-warehouse")
        ->assertForbidden();

    expect($shipment->refresh()->status->value)->toBe('at_source_branch');
});

test('only a shipment held at the branch can be transferred to the warehouse', function () {
    $source = tripsSourceBranch();
    $shipment = tripsShipment($source, tripsDestinationBranch(), 'in_transit');

    Sanctum::actingAs(tripsEmployeeFor($source));

    $this->postJson("/api/employee/shipments/{$shipment->id}/transfer-to-warehouse")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('shipment');
});

test('transferring a missing shipment is a 404 and profile-less employees are refused', function () {
    $source = tripsSourceBranch();
    $shipment = tripsShipment($source, tripsDestinationBranch(), 'at_source_branch');

    Sanctum::actingAs(tripsEmployeeFor($source));
    $this->postJson('/api/employee/shipments/999999/transfer-to-warehouse')->assertNotFound();

    Sanctum::actingAs(User::factory()->employee()->create());
    $this->postJson("/api/employee/shipments/{$shipment->id}/transfer-to-warehouse")->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| In-branch creation on behalf of a walk-in customer
|--------------------------------------------------------------------------
*/

test('an employee creates a shipment for a walk-in customer with no branch, weight or price yet', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    // Intra-city pickup fee lives on the pickup city now.
    City::query()->whereKey($source->city_id)->update(['delivery_price' => 300]);

    ShippingPrice::query()->create([
        'source_city_id' => $source->city_id,
        'destination_city_id' => $destination->city_id,
        'price_per_kg' => 200,
    ]);

    $customerUser = User::factory()->create();
    $customer = Customer::factory()->create(['user_id' => $customerUser->id]);

    $payload = [
        'recipient_name' => 'محمد عبدالله',
        'recipient_phone' => '777123456',
        'receiver_branch_id' => $destination->id,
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
                'item_count' => 1,
                'weight' => 2.0,
                'is_fragile' => false,
                'has_chemicals' => false,
            ],
        ],
    ];

    // The customer's own app flow with the identical payload.
    Sanctum::actingAs($customerUser);
    $customerFlowPrice = $this->postJson('/api/customer/shipments', $payload)
        ->assertCreated()
        ->assertJsonStructure(['shipment', 'message'])
        ->json('shipment.total_price');

    // The employee counter flow for the same customer and payload.
    $employeeUser = tripsEmployeeFor($source);
    $employee = Employee::query()->where('user_id', $employeeUser->id)->firstOrFail();

    Sanctum::actingAs($employeeUser);
    $created = $this->postJson('/api/employee/shipments', array_merge($payload, [
        'customer_id' => $customer->id,
    ]))
        ->assertCreated()
        ->assertJsonStructure(['shipment', 'message'])
        ->assertJsonPath('shipment.created_by_employee_id', $employee->id)
        ->json('shipment');

    // Parity: neither flow assigns a sender branch, weight or price
    // at creation — those exist only after physical receipt.
    expect($created['total_weight'])->toBeNull()
        ->and($created['total_price'])->toBeNull()
        ->and($created['sender_branch'])->toBeNull()
        ->and($customerFlowPrice)->toBeNull();

    $shipment = Shipment::query()->findOrFail($created['id']);

    // The pickup code is generated exactly like the customer flow…
    expect($shipment->verifications()
        ->where('verification_type', VerificationType::PickupFromCustomer)
        ->whereNull('verified_at')
        ->exists())->toBeTrue();

    // …and the notification lands on the customer's own account.
    expect(CustomerNotification::query()
        ->where('user_id', $customerUser->id)
        ->where('shipment_id', $shipment->id)
        ->exists())->toBeTrue();
});

test('employee creation validates the customer and requires a profile', function () {
    $source = tripsSourceBranch();

    Sanctum::actingAs(tripsEmployeeFor($source));

    $this->postJson('/api/employee/shipments', [
        'customer_id' => 999999,
        'recipient_name' => 'محمد عبدالله',
        'recipient_phone' => '777123456',
        'pickup_method' => 'another_address',
        ...pickupLocationPayload(),
        'pickup_date' => '2026-12-10',
        'pickup_slot' => 'afternoon',
        'parcels' => [['type' => 'documents', 'weight' => 1.0]],
    ])->assertUnprocessable()->assertJsonValidationErrors('customer_id');

    $customer = Customer::factory()->create();

    Sanctum::actingAs(User::factory()->employee(withProfile: false)->create());

    $this->postJson('/api/employee/shipments', [
        'customer_id' => $customer->id,
        'recipient_name' => 'محمد عبدالله',
        'recipient_phone' => '777123456',
        'pickup_method' => 'another_address',
        ...pickupLocationPayload(),
        'pickup_date' => '2026-12-10',
        'pickup_slot' => 'afternoon',
        'parcels' => [['type' => 'documents', 'weight' => 1.0]],
    ])->assertForbidden();
});

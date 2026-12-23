<?php

use App\Features\Customers\Domain\Enums\VerificationType;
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

/*
|--------------------------------------------------------------------------
| Pending «سأسلم للفرع» visibility (Ahmed, 2026-12-23)
|--------------------------------------------------------------------------
|
| Automatic listing: only branches in the sender's city + district.
| Search / detail / receive: any active branch, any city/district.
| After receipt the shipment belongs to the receiving branch alone.
*/

function dropoffCity(string $nameAr, string $nameEn): City
{
    return City::query()->firstOrCreate(['name_ar' => $nameAr], ['name_en' => $nameEn]);
}

function dropoffDistrict(City $city, string $nameAr, string $nameEn): District
{
    return District::query()->firstOrCreate(
        ['city_id' => $city->id, 'name_ar' => $nameAr],
        ['name_en' => $nameEn],
    );
}

function dropoffBranch(string $name, City $city, ?District $district, string $status = 'active'): Branch
{
    return Branch::query()->create([
        'name' => $name,
        'status' => $status,
        'city_id' => $city->id,
        'district_id' => $district?->id,
    ]);
}

function dropoffEmployee(Branch $branch): User
{
    $user = User::factory()->employee()->create();
    Employee::factory()->create(['user_id' => $user->id, 'branch_id' => $branch->id]);

    return $user;
}

/**
 * A pending branch-dropoff shipment whose sender is registered in the
 * given city/district, with its pickup code ready for branch receipt.
 * No sender branch, no weight, no price — still with the sender.
 */
function pendingDropoffShipment(City $senderCity, District $senderDistrict, Branch $receiver): Shipment
{
    $sender = User::factory()->create(['phone' => '777111222']);
    $customer = Customer::factory()->create([
        'user_id' => $sender->id,
        'city_id' => $senderCity->id,
        'district_id' => $senderDistrict->id,
    ]);

    $shipment = Shipment::query()->create([
        'tracking_number' => 'YD-DROP-'.strtoupper(uniqid()),
        'customer_id' => $customer->id,
        'status' => 'awaiting_pickup',
        'pickup_method' => 'branch_dropoff',
        'recipient_name' => 'مستلم تجريبي',
        'recipient_phone' => '777000111',
        'sender_branch_id' => null,
        'receiver_branch_id' => $receiver->id,
    ]);

    $shipment->verifications()->create([
        'verification_type' => VerificationType::PickupFromCustomer,
        'code' => '123456',
        'recipient_phone' => '777111222',
        'expires_at' => now()->addDays(7),
    ]);

    return $shipment;
}

/**
 * Sender in Sanaa/Haddah, a matching local branch, a same-city
 * other-district branch, and a far branch in Aden.
 *
 * @return array{shipment: Shipment, local: Branch, sameCity: Branch, far: Branch}
 */
function dropoffScenario(): array
{
    $sanaa = dropoffCity('صنعاء', 'Sanaa');
    $aden = dropoffCity('عدن', 'Aden');
    $haddah = dropoffDistrict($sanaa, 'حدة', 'Haddah');
    $sabain = dropoffDistrict($sanaa, 'السبعين', 'Al Sabain');
    $crater = dropoffDistrict($aden, 'كريتر', 'Crater');

    // One branch per district (2026-12-23): the receiver branch
    // sits in another Aden district than the far branch.
    $mansoura = dropoffDistrict($aden, 'المنصورة', 'Al Mansoura');
    $receiver = dropoffBranch('فرع الاستلام', $aden, $mansoura);

    return [
        'shipment' => pendingDropoffShipment($sanaa, $haddah, $receiver),
        'local' => dropoffBranch('فرع حدة', $sanaa, $haddah),
        'sameCity' => dropoffBranch('فرع السبعين', $sanaa, $sabain),
        'far' => dropoffBranch('فرع كريتر', $aden, $crater),
    ];
}

test('a pending dropoff appears automatically to a branch in the sender city and district', function () {
    ['shipment' => $shipment, 'local' => $local] = dropoffScenario();

    Sanctum::actingAs(dropoffEmployee($local));

    $this->getJson('/api/employee/shipments/search')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $shipment->id)
        ->assertJsonPath('counts.all', 1)
        ->assertJsonPath('counts.awaiting_pickup', 1);
});

test('a pending dropoff does not appear automatically to branches in another district or city', function () {
    ['sameCity' => $sameCity, 'far' => $far] = dropoffScenario();

    Sanctum::actingAs(dropoffEmployee($sameCity));
    $this->getJson('/api/employee/shipments/search')
        ->assertOk()
        ->assertJsonPath('meta.total', 0)
        ->assertJsonPath('counts.all', 0);

    Sanctum::actingAs(dropoffEmployee($far));
    $this->getJson('/api/employee/shipments/search')
        ->assertOk()
        ->assertJsonPath('meta.total', 0)
        ->assertJsonPath('counts.all', 0);
});

test('a far branch finds a pending dropoff by search, opens it and receives it', function () {
    ['shipment' => $shipment, 'far' => $far] = dropoffScenario();

    Sanctum::actingAs(dropoffEmployee($far));

    // By tracking number through the documented `search` parameter…
    $this->getJson('/api/employee/shipments/search?search='.$shipment->tracking_number)
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $shipment->id);

    // …and by the sender phone through the legacy `q` parameter.
    $this->getJson('/api/employee/shipments/search?q=777111222')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $shipment->id);

    $this->getJson("/api/employee/shipments/{$shipment->id}")
        ->assertOk()
        ->assertJsonPath('shipment.id', $shipment->id);

    $this->postJson("/api/shipments/{$shipment->id}/verify-branch-handover", [
        'code' => '123456',
        'actual_weight' => 2.5,
    ])->assertOk();

    $shipment->refresh();
    expect($shipment->sender_branch_id)->toBe($far->id)
        ->and($shipment->status->value)->toBe('at_source_branch');
});

test('after receipt the dropoff disappears from every other branch, even by search', function () {
    ['shipment' => $shipment, 'local' => $local, 'sameCity' => $sameCity, 'far' => $far] = dropoffScenario();

    Sanctum::actingAs(dropoffEmployee($far));
    $this->postJson("/api/shipments/{$shipment->id}/verify-branch-handover", [
        'code' => '123456',
        'actual_weight' => 2.5,
    ])->assertOk();

    foreach ([$local, $sameCity] as $other) {
        Sanctum::actingAs(dropoffEmployee($other));

        $this->getJson('/api/employee/shipments/search')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson('/api/employee/shipments/search?search='.$shipment->tracking_number)
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson("/api/employee/shipments/{$shipment->id}")
            ->assertNotFound();
    }

    // The receiving branch keeps it in its own list.
    Sanctum::actingAs(dropoffEmployee($far));
    $this->getJson('/api/employee/shipments/search')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $shipment->id);
});

test('search never exposes another branch shipment that is not a pending dropoff', function () {
    ['shipment' => $shipment, 'local' => $local, 'far' => $far] = dropoffScenario();

    // A home-pickup shipment still awaiting pickup, owned by no
    // branch yet — searching must not reveal it to the far branch.
    $homePickup = Shipment::query()->create([
        'tracking_number' => 'YD-HOME-'.strtoupper(uniqid()),
        'customer_id' => $shipment->customer_id,
        'status' => 'awaiting_pickup',
        'pickup_method' => 'current_address',
        'recipient_name' => 'مستلم تجريبي',
        'recipient_phone' => '777000111',
        'sender_branch_id' => null,
        'receiver_branch_id' => $local->id,
    ]);

    Sanctum::actingAs(dropoffEmployee($far));

    $this->getJson('/api/employee/shipments/search?search='.$homePickup->tracking_number)
        ->assertOk()
        ->assertJsonPath('meta.total', 0);

    $this->getJson("/api/employee/shipments/{$homePickup->id}")
        ->assertNotFound();
});

<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Permissions\Infrastructure\Persistence\Models\UserPermission;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Branch shipment visibility (2026-12-17): branches.shipment_visibility
 * all|own|warehouse|district (default own), set by the admin, enforced
 * in the branch-scoped shipment search/list + detail for branch staff.
 */
function visibilityBranch(string $name, ?District $district = null, string $visibility = 'own'): Branch
{
    $city = $district?->city ?? City::query()->firstOrCreate(
        ['name_ar' => 'مدينة '.$name],
        ['name_en' => 'City '.$name],
    );

    return Branch::query()->create([
        'name' => $name,
        'status' => 'active',
        'city_id' => $city->id,
        'district_id' => $district?->id,
        'shipment_visibility' => $visibility,
    ]);
}

function visibilityShipment(array $attributes): Shipment
{
    return Shipment::query()->create(array_merge([
        'tracking_number' => 'YD-VIS-'.strtoupper(uniqid()),
        'customer_id' => Customer::factory()->create()->id,
        'status' => 'awaiting_pickup',
        'recipient_name' => 'مستلم تجريبي',
        'recipient_phone' => '777000111',
        'total_weight' => 1,
        'total_price' => 1000,
    ], $attributes));
}

/**
 * One shipment per visibility flavour, seen from $mine:
 *  - ownOnly:     sender is mine but already in transit, pickup elsewhere
 *  - atMine:      physically at my branch (at_source_branch, sender mine)
 *  - atMineDest:  physically at my branch (at_destination_branch, receiver mine)
 *  - districtPickup:   foreign branches, pickup district = my district
 *  - districtReceiver: foreign sender, receiver branch in my district
 *                      (= my own branch since one branch per district)
 *  - foreign:     nothing to do with my branch or district
 *
 * @return array<string, Shipment>
 */
function visibilityFixtures(Branch $mine, District $myDistrict): array
{
    $otherCity = City::query()->create(['name_ar' => 'مدينة أخرى', 'name_en' => 'Other City']);
    $otherDistrict = District::query()->create(['city_id' => $otherCity->id, 'name_ar' => 'مديرية أخرى']);
    $foreignA = visibilityBranch('فرع أجنبي أ', $otherDistrict);
    // One branch per district (2026-12-23): every branch gets its
    // own district, and a receiver branch in my district can only
    // be my own branch.
    $foreignBDistrict = District::query()->create(['city_id' => $otherCity->id, 'name_ar' => 'مديرية أجنبية ثانية']);
    $foreignB = visibilityBranch('فرع أجنبي ب', $foreignBDistrict);

    return [
        'ownOnly' => visibilityShipment([
            'sender_branch_id' => $mine->id,
            'receiver_branch_id' => $foreignB->id,
            'status' => 'in_transit',
            'pickup_district_id' => $otherDistrict->id,
        ]),
        'atMine' => visibilityShipment([
            'sender_branch_id' => $mine->id,
            'receiver_branch_id' => $foreignB->id,
            'status' => 'at_source_branch',
            'pickup_district_id' => $otherDistrict->id,
        ]),
        'atMineDest' => visibilityShipment([
            'sender_branch_id' => $foreignA->id,
            'receiver_branch_id' => $mine->id,
            'status' => 'at_destination_branch',
            'pickup_district_id' => $otherDistrict->id,
        ]),
        'districtPickup' => visibilityShipment([
            'sender_branch_id' => $foreignA->id,
            'receiver_branch_id' => $foreignB->id,
            'pickup_district_id' => $myDistrict->id,
        ]),
        'districtReceiver' => visibilityShipment([
            'sender_branch_id' => $foreignA->id,
            'receiver_branch_id' => $mine->id,
            'pickup_district_id' => $otherDistrict->id,
        ]),
        'foreign' => visibilityShipment([
            'sender_branch_id' => $foreignA->id,
            'receiver_branch_id' => $foreignB->id,
            'status' => 'at_source_branch',
            'pickup_district_id' => $otherDistrict->id,
        ]),
    ];
}

function visibilityWorld(string $visibility): array
{
    $city = City::query()->create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $district = District::query()->create(['city_id' => $city->id, 'name_ar' => 'السبعين']);
    $mine = visibilityBranch('فرعي', $district, $visibility);

    return [$mine, visibilityFixtures($mine, $district)];
}

/** @param list<string> $visibleKeys */
function assertVisibility($test, array $shipments, array $visibleKeys): void
{
    $response = $test->getJson('/api/employee/shipments/search?per_page=100')->assertOk();

    $ids = collect($response->json('data'))->pluck('id')->sort()->values()->all();
    $expected = collect($visibleKeys)->map(fn (string $key) => $shipments[$key]->id)->sort()->values()->all();

    expect($ids)->toBe($expected)
        ->and($response->json('meta.total'))->toBe(count($visibleKeys))
        ->and($response->json('counts.all'))->toBe(count($visibleKeys));

    foreach ($shipments as $key => $shipment) {
        if (in_array($key, $visibleKeys, true)) {
            $test->getJson("/api/employee/shipments/{$shipment->id}")
                ->assertOk()
                ->assertJsonPath('shipment.id', $shipment->id);
        } else {
            $test->getJson("/api/employee/shipments/{$shipment->id}")->assertNotFound();
        }
    }
}

test('own visibility (the default) shows only sender-or-receiver shipments', function () {
    [$mine, $shipments] = visibilityWorld('own');
    Sanctum::actingAs(tripsEmployeeFor($mine));

    assertVisibility($this, $shipments, ['ownOnly', 'atMine', 'atMineDest', 'districtReceiver']);
});

test('warehouse visibility shows only shipments physically at my branch', function () {
    [$mine, $shipments] = visibilityWorld('warehouse');
    Sanctum::actingAs(tripsEmployeeFor($mine));

    // ownOnly is mine on paper but in transit — not in my warehouse.
    assertVisibility($this, $shipments, ['atMine', 'atMineDest']);
});

test('district visibility shows pickup-or-receiver district shipments', function () {
    [$mine, $shipments] = visibilityWorld('district');
    Sanctum::actingAs(tripsEmployeeFor($mine));

    // atMineDest counts too: its receiver branch is mine, so its
    // receiver district is my district.
    assertVisibility($this, $shipments, ['districtPickup', 'districtReceiver', 'atMineDest']);
});

test('district visibility with no branch district sees nothing', function () {
    $mine = visibilityBranch('فرع بلا مديرية', null, 'district');
    $foreign = visibilityShipment([
        'sender_branch_id' => $mine->id,
        'receiver_branch_id' => visibilityBranch('فرع آخر')->id,
    ]);
    Sanctum::actingAs(tripsEmployeeFor($mine));

    $this->getJson('/api/employee/shipments/search')
        ->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson("/api/employee/shipments/{$foreign->id}")->assertNotFound();
});

test('all visibility shows every shipment', function () {
    [$mine, $shipments] = visibilityWorld('all');
    Sanctum::actingAs(tripsEmployeeFor($mine));

    assertVisibility($this, $shipments, array_keys($shipments));
});

test('visibility applies to branch managers and to keepers granted shipments.view', function () {
    [$mine, $shipments] = visibilityWorld('warehouse');

    $manager = User::factory()->branchManager()->create();
    Employee::factory()->create(['user_id' => $manager->id, 'branch_id' => $mine->id]);
    Sanctum::actingAs($manager);
    assertVisibility($this, $shipments, ['atMine', 'atMineDest']);

    $keeper = User::factory()->warehouseKeeper()->create();
    Employee::factory()->create(['user_id' => $keeper->id, 'branch_id' => $mine->id]);
    // Keeper has no shipments.view by default…
    Sanctum::actingAs($keeper);
    $this->getJson('/api/employee/shipments/search')->assertForbidden();
    // …and once granted, the same branch visibility scopes them.
    UserPermission::query()->create([
        'user_id' => $keeper->id,
        'permission_code' => 'shipments.view',
        'granted' => true,
    ]);
    assertVisibility($this, $shipments, ['atMine', 'atMineDest']);
});

test('admin sets branch visibility via PATCH and it is exposed in branch resources', function () {
    $admin = User::factory()->admin()->create();
    $city = City::query()->create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    Sanctum::actingAs($admin);

    // Default own on create, exposed in the resource.
    $district = District::query()->create(['city_id' => $city->id, 'name_ar' => 'السبعين']);
    $created = $this->postJson('/api/branches', [
        'name' => 'فرع الرؤية',
        'city_id' => $city->id,
        'district_id' => $district->id,
    ])->assertCreated()
        ->assertJsonPath('branch.shipment_visibility', 'own')
        ->json('branch');

    $this->patchJson("/api/admin/branches/{$created['id']}/visibility", [
        'shipment_visibility' => 'district',
    ])->assertOk()
        ->assertJsonPath('branch.id', $created['id'])
        ->assertJsonPath('branch.shipment_visibility', 'district');

    $this->assertDatabaseHas('branches', [
        'id' => $created['id'],
        'shipment_visibility' => 'district',
    ]);

    $this->getJson("/api/branches/{$created['id']}")
        ->assertOk()
        ->assertJsonPath('branch.shipment_visibility', 'district');
    $this->getJson('/api/branches')
        ->assertOk()
        ->assertJsonPath('data.0.shipment_visibility', 'district');

    // Also settable through the normal branch update.
    $this->patchJson("/api/branches/{$created['id']}", [
        'shipment_visibility' => 'all',
    ])->assertOk()->assertJsonPath('branch.shipment_visibility', 'all');

    // Invalid value, missing value, unknown branch.
    $this->patchJson("/api/admin/branches/{$created['id']}/visibility", [
        'shipment_visibility' => 'everything',
    ])->assertUnprocessable()->assertJsonValidationErrors('shipment_visibility');
    $this->patchJson("/api/admin/branches/{$created['id']}/visibility", [])
        ->assertUnprocessable()->assertJsonValidationErrors('shipment_visibility');
    $this->patchJson('/api/admin/branches/999999/visibility', [
        'shipment_visibility' => 'all',
    ])->assertNotFound();
});

test('non-admin staff cannot change branch visibility', function () {
    [$mine] = visibilityWorld('own');
    Sanctum::actingAs(tripsEmployeeFor($mine));

    $this->patchJson("/api/admin/branches/{$mine->id}/visibility", [
        'shipment_visibility' => 'all',
    ])->assertForbidden();

    expect($mine->fresh()->shipment_visibility->value)->toBe('own');
});

test('visibility does not leak into the public branch reference', function () {
    visibilityWorld('all');

    $this->getJson('/api/customer/reference/branches')
        ->assertOk()
        ->assertJsonMissingPath('data.0.shipment_visibility');
});

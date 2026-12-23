<?php

use App\Features\Customers\Domain\BranchShipmentPermissions;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Permissions\Infrastructure\Persistence\Models\UserPermission;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Branch shipment permission matrix (2026-12-17):
 * branches.shipment_permissions JSON
 * {"view":[scopes],"create":[scopes],"edit":[scopes],"delete":[scopes]}
 * scopes all|branch|warehouse|district|city, union within an action,
 * 'all' exclusive, empty list denies. Replaces shipment_visibility.
 *
 * @param  array<string, list<string>>|null  $permissions
 */
function permBranch(string $name, ?District $district = null, ?array $permissions = null, ?City $city = null): Branch
{
    $city ??= $district?->city ?? City::query()->firstOrCreate(
        ['name_ar' => 'مدينة '.$name],
        ['name_en' => 'City '.$name],
    );

    return Branch::query()->create(array_filter([
        'name' => $name,
        'status' => 'active',
        'city_id' => $city->id,
        'district_id' => $district?->id,
        'shipment_permissions' => $permissions,
    ], static fn (mixed $v): bool => $v !== null));
}

function permShipment(array $attributes): Shipment
{
    return Shipment::query()->create(array_merge([
        'tracking_number' => 'YD-PERM-'.strtoupper(uniqid()),
        'customer_id' => Customer::factory()->create()->id,
        'status' => 'awaiting_pickup',
        'recipient_name' => 'مستلم تجريبي',
        'recipient_phone' => '777000111',
        'total_weight' => 1,
        'total_price' => 1000,
    ], $attributes));
}

/**
 * One shipment per scope flavour, seen from $mine (city Sanaa,
 * district Alsabeen):
 *  - ownOnly:        sender is mine, in transit, pickup foreign
 *  - atMine:         physically at my branch (at_source_branch)
 *  - atMineDest:     physically at my branch (at_destination_branch)
 *  - districtPickup: foreign branches, pickup district = mine
 *                    (pickup city recorded foreign, so city scope
 *                    alone does not catch it)
 *  - districtReceiver: receiver branch in my district
 *  - cityPickup:     pickup city = mine, pickup district = another
 *                    district of my city, foreign branches
 *  - foreign:        nothing to do with my branch/district/city
 *
 * @return array{0: Branch, 1: array<string, Shipment>, 2: array<string, mixed>}
 */
function permWorld(array $viewScopes): array
{
    $city = City::query()->create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $district = District::query()->create(['city_id' => $city->id, 'name_ar' => 'السبعين']);
    $otherDistrictSameCity = District::query()->create(['city_id' => $city->id, 'name_ar' => 'معين']);
    $mine = permBranch('فرعي', $district, array_merge(
        BranchShipmentPermissions::defaults(),
        ['view' => $viewScopes],
    ));

    $otherCity = City::query()->create(['name_ar' => 'مدينة أخرى', 'name_en' => 'Other City']);
    $otherDistrict = District::query()->create(['city_id' => $otherCity->id, 'name_ar' => 'مديرية أخرى']);
    $foreignA = permBranch('فرع أجنبي أ', $otherDistrict);
    // One branch per district (2026-12-23): every branch gets its
    // own district, and a receiver branch in my district can only
    // be my own branch.
    $foreignBDistrict = District::query()->create(['city_id' => $otherCity->id, 'name_ar' => 'مديرية أجنبية ثانية']);
    $foreignB = permBranch('فرع أجنبي ب', $foreignBDistrict);

    $shipments = [
        'ownOnly' => permShipment([
            'sender_branch_id' => $mine->id,
            'receiver_branch_id' => $foreignB->id,
            'status' => 'in_transit',
            'pickup_city_id' => $otherCity->id,
            'pickup_district_id' => $otherDistrict->id,
        ]),
        'atMine' => permShipment([
            'sender_branch_id' => $mine->id,
            'receiver_branch_id' => $foreignB->id,
            'status' => 'at_source_branch',
            'pickup_city_id' => $otherCity->id,
            'pickup_district_id' => $otherDistrict->id,
        ]),
        'atMineDest' => permShipment([
            'sender_branch_id' => $foreignA->id,
            'receiver_branch_id' => $mine->id,
            'status' => 'at_destination_branch',
            'pickup_city_id' => $otherCity->id,
            'pickup_district_id' => $otherDistrict->id,
        ]),
        'districtPickup' => permShipment([
            'sender_branch_id' => $foreignA->id,
            'receiver_branch_id' => $foreignB->id,
            'pickup_city_id' => $otherCity->id,
            'pickup_district_id' => $district->id,
        ]),
        'districtReceiver' => permShipment([
            'sender_branch_id' => $foreignA->id,
            'receiver_branch_id' => $mine->id,
            'pickup_city_id' => $otherCity->id,
            'pickup_district_id' => $otherDistrict->id,
        ]),
        'cityPickup' => permShipment([
            'sender_branch_id' => $foreignA->id,
            'receiver_branch_id' => $foreignB->id,
            'pickup_city_id' => $city->id,
            'pickup_district_id' => $otherDistrictSameCity->id,
        ]),
        'foreign' => permShipment([
            'sender_branch_id' => $foreignA->id,
            'receiver_branch_id' => $foreignB->id,
            'status' => 'at_source_branch',
            'pickup_city_id' => $otherCity->id,
            'pickup_district_id' => $otherDistrict->id,
        ]),
    ];

    return [$mine, $shipments, [
        'city' => $city,
        'district' => $district,
        'otherDistrictSameCity' => $otherDistrictSameCity,
        'otherCity' => $otherCity,
        'otherDistrict' => $otherDistrict,
        'foreignA' => $foreignA,
        'foreignB' => $foreignB,
    ]];
}

/** @param list<string> $visibleKeys */
function assertPermVisibility($test, array $shipments, array $visibleKeys): void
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

test('branch view scope (the default) shows only sender-or-receiver shipments', function () {
    [$mine, $shipments] = permWorld(['branch']);
    Sanctum::actingAs(tripsEmployeeFor($mine));

    assertPermVisibility($this, $shipments, ['ownOnly', 'atMine', 'atMineDest', 'districtReceiver']);
});

test('warehouse view scope shows only shipments physically at my branch', function () {
    [$mine, $shipments] = permWorld(['warehouse']);
    Sanctum::actingAs(tripsEmployeeFor($mine));

    assertPermVisibility($this, $shipments, ['atMine', 'atMineDest']);
});

test('district view scope shows pickup, sender-branch and receiver district shipments', function () {
    [$mine, $shipments] = permWorld(['district']);
    Sanctum::actingAs(tripsEmployeeFor($mine));

    // ownOnly/atMine count via the sender branch (mine, in my
    // district); cityPickup is another district of my city.
    assertPermVisibility($this, $shipments, [
        'ownOnly', 'atMine', 'atMineDest', 'districtPickup', 'districtReceiver',
    ]);
});

test('city view scope shows pickup, sender-branch and receiver city shipments', function () {
    [$mine, $shipments] = permWorld(['city']);
    Sanctum::actingAs(tripsEmployeeFor($mine));

    assertPermVisibility($this, $shipments, [
        'ownOnly', 'atMine', 'atMineDest', 'districtReceiver', 'cityPickup',
    ]);
});

test('view scopes combine as a union', function () {
    [$mine, $shipments] = permWorld(['district', 'city']);
    Sanctum::actingAs(tripsEmployeeFor($mine));

    // districtPickup only matches district, cityPickup only matches
    // city; the union catches both, foreign matches neither.
    assertPermVisibility($this, $shipments, [
        'ownOnly', 'atMine', 'atMineDest', 'districtPickup', 'districtReceiver', 'cityPickup',
    ]);
});

test('all view scope is exclusive and shows every shipment', function () {
    [$mine, $shipments] = permWorld(['all', 'warehouse']);
    Sanctum::actingAs(tripsEmployeeFor($mine));

    assertPermVisibility($this, $shipments, array_keys($shipments));
    expect(BranchShipmentPermissions::normalizeScopes(['all', 'warehouse', 'branch']))
        ->toBe(['all']);
});

test('empty view scope list sees nothing', function () {
    [$mine, $shipments] = permWorld([]);
    Sanctum::actingAs(tripsEmployeeFor($mine));

    assertPermVisibility($this, $shipments, []);
});

test('district view scope with no branch district sees nothing', function () {
    $mine = permBranch('فرع بلا مديرية', null, array_merge(
        BranchShipmentPermissions::defaults(),
        ['view' => ['district']],
    ));
    $shipment = permShipment([
        'sender_branch_id' => $mine->id,
        'receiver_branch_id' => permBranch('فرع آخر')->id,
    ]);
    Sanctum::actingAs(tripsEmployeeFor($mine));

    $this->getJson('/api/employee/shipments/search')
        ->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson("/api/employee/shipments/{$shipment->id}")->assertNotFound();
});

test('view scope applies to branch managers and to keepers granted shipments.view', function () {
    [$mine, $shipments] = permWorld(['warehouse']);

    $manager = User::factory()->branchManager()->create();
    Employee::factory()->create(['user_id' => $manager->id, 'branch_id' => $mine->id]);
    Sanctum::actingAs($manager);
    assertPermVisibility($this, $shipments, ['atMine', 'atMineDest']);

    $keeper = User::factory()->warehouseKeeper()->create();
    Employee::factory()->create(['user_id' => $keeper->id, 'branch_id' => $mine->id]);
    Sanctum::actingAs($keeper);
    $this->getJson('/api/employee/shipments/search')->assertForbidden();
    UserPermission::query()->create([
        'user_id' => $keeper->id,
        'permission_code' => 'shipments.view',
        'granted' => true,
    ]);
    assertPermVisibility($this, $shipments, ['atMine', 'atMineDest']);
});

function permCreatePayload(Customer $customer, Branch $receiver, City $pickupCity, District $pickupDistrict): array
{
    return [
        'customer_id' => $customer->id,
        'recipient_name' => 'محمد عبدالله',
        'recipient_phone' => '777123456',
        'receiver_branch_id' => $receiver->id,
        'pickup_method' => 'another_address',
        'pickup_city_id' => $pickupCity->id,
        'pickup_district_id' => $pickupDistrict->id,
        'parcels' => [['type' => 'documents', 'weight' => 1.0]],
    ];
}

test('create scope: default branch preserves counter creation, district/city/empty deny outside', function () {
    [$mine, , $ctx] = permWorld(['branch']);
    $customer = Customer::factory()->create();
    Sanctum::actingAs(tripsEmployeeFor($mine));

    $foreignPayload = permCreatePayload($customer, $ctx['foreignB'], $ctx['otherCity'], $ctx['otherDistrict']);

    // Default create=[branch]: the actor branch is the prospective
    // origin, so counter creation works for any destination/pickup.
    $this->postJson('/api/employee/shipments', $foreignPayload)->assertCreated();

    // create=[district]: foreign pickup + foreign receiver denied,
    // pickup in my district allowed.
    $mine->update(['shipment_permissions' => array_merge(
        BranchShipmentPermissions::defaults(), ['create' => ['district']],
    )]);
    $this->postJson('/api/employee/shipments', $foreignPayload)->assertForbidden();
    $this->postJson('/api/employee/shipments', permCreatePayload(
        $customer, $ctx['foreignB'], $ctx['city'], $ctx['district'],
    ))->assertCreated();

    // create=[city]: pickup in my city (another district) allowed.
    $mine->update(['shipment_permissions' => array_merge(
        BranchShipmentPermissions::defaults(), ['create' => ['city']],
    )]);
    $this->postJson('/api/employee/shipments', $foreignPayload)->assertForbidden();
    $this->postJson('/api/employee/shipments', permCreatePayload(
        $customer, $ctx['foreignB'], $ctx['city'], $ctx['otherDistrictSameCity'],
    ))->assertCreated();

    // create=[warehouse]: home pickup denied, counter dropoff allowed.
    $mine->update(['shipment_permissions' => array_merge(
        BranchShipmentPermissions::defaults(), ['create' => ['warehouse']],
    )]);
    $this->postJson('/api/employee/shipments', $foreignPayload)->assertForbidden();
    $this->postJson('/api/employee/shipments', array_merge($foreignPayload, [
        'pickup_method' => 'branch_dropoff',
    ]))->assertCreated();

    // create=[] denies everything; create=[all] allows everything.
    $mine->update(['shipment_permissions' => array_merge(
        BranchShipmentPermissions::defaults(), ['create' => []],
    )]);
    $this->postJson('/api/employee/shipments', $foreignPayload)->assertForbidden();

    $mine->update(['shipment_permissions' => array_merge(
        BranchShipmentPermissions::defaults(), ['create' => ['all']],
    )]);
    $this->postJson('/api/employee/shipments', $foreignPayload)->assertCreated();
});

test('edit and delete scopes gate staff endpoints, empty denies, admin bypasses', function () {
    [$mine, $shipments, $ctx] = permWorld(['branch']);
    $customer = Customer::factory()->create();
    $own = permShipment([
        'customer_id' => $customer->id,
        'sender_branch_id' => $mine->id,
        'receiver_branch_id' => $ctx['foreignB']->id,
        'pickup_city_id' => $ctx['city']->id,
        'pickup_district_id' => $ctx['district']->id,
    ]);
    $payload = permCreatePayload($customer, $ctx['foreignB'], $ctx['city'], $ctx['district']);

    Sanctum::actingAs(tripsEmployeeFor($mine));

    // Default edit/delete=[branch]: own shipment editable, foreign not.
    $this->patchJson("/api/employee/shipments/{$own->id}", array_merge($payload, [
        'recipient_name' => 'اسم معدل',
    ]))->assertOk()->assertJsonPath('shipment.recipient_name', 'اسم معدل');
    $this->patchJson("/api/employee/shipments/{$shipments['foreign']->id}", $payload)
        ->assertForbidden();
    $this->deleteJson("/api/employee/shipments/{$shipments['foreign']->id}")
        ->assertForbidden();

    // edit=[district] reaches the district-pickup shipment;
    // delete=[] denies even my own shipment.
    $mine->update(['shipment_permissions' => array_merge(
        BranchShipmentPermissions::defaults(),
        ['edit' => ['district'], 'delete' => []],
    )]);
    $this->patchJson("/api/employee/shipments/{$shipments['districtPickup']->id}", $payload)
        ->assertOk();
    $this->deleteJson("/api/employee/shipments/{$own->id}")->assertForbidden();
    expect(Shipment::query()->whereKey($own->id)->exists())->toBeTrue();

    // delete=[branch] again: own shipment deletable.
    $mine->update(['shipment_permissions' => BranchShipmentPermissions::defaults()]);
    $this->deleteJson("/api/employee/shipments/{$own->id}")->assertOk();
    expect(Shipment::query()->whereKey($own->id)->exists())->toBeFalse();

    // Admin bypasses the matrix entirely.
    $mine->update(['shipment_permissions' => [
        'view' => [], 'create' => [], 'edit' => [], 'delete' => [],
    ]]);
    Sanctum::actingAs(User::factory()->admin()->create());
    $this->deleteJson("/api/employee/shipments/{$shipments['districtPickup']->id}")
        ->assertOk();
});

test('branch managers get shipments.edit and shipments.delete by default', function () {
    [$mine, , $ctx] = permWorld(['branch']);
    $customer = Customer::factory()->create();
    $own = permShipment([
        'customer_id' => $customer->id,
        'sender_branch_id' => $mine->id,
        'receiver_branch_id' => $ctx['foreignB']->id,
    ]);

    $manager = User::factory()->branchManager()->create();
    Employee::factory()->create(['user_id' => $manager->id, 'branch_id' => $mine->id]);
    Sanctum::actingAs($manager);

    $this->deleteJson("/api/employee/shipments/{$own->id}")->assertOk();
});

test('admin sets the matrix via PATCH, defaults exposed, partial merge, all exclusive', function () {
    $admin = User::factory()->admin()->create();
    $city = City::query()->create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    Sanctum::actingAs($admin);

    // Default matrix on create, exposed in the resource.
    $district = District::query()->create(['city_id' => $city->id, 'name_ar' => 'السبعين']);
    $created = $this->postJson('/api/branches', [
        'name' => 'فرع الصلاحيات',
        'city_id' => $city->id,
        'district_id' => $district->id,
    ])->assertCreated()
        ->assertJsonPath('branch.shipment_permissions', BranchShipmentPermissions::defaults())
        ->json('branch');

    // Partial PATCH: only view changes, the rest keep their scopes.
    $this->patchJson("/api/admin/branches/{$created['id']}/shipment-permissions", [
        'shipment_permissions' => ['view' => ['district', 'city']],
    ])->assertOk()
        ->assertJsonPath('branch.shipment_permissions.view', ['district', 'city'])
        ->assertJsonPath('branch.shipment_permissions.create', ['branch'])
        ->assertJsonPath('branch.shipment_permissions.edit', ['branch'])
        ->assertJsonPath('branch.shipment_permissions.delete', ['branch']);

    // 'all' is exclusive: other scopes of the action are dropped.
    $this->patchJson("/api/admin/branches/{$created['id']}/shipment-permissions", [
        'shipment_permissions' => ['view' => ['all', 'warehouse'], 'delete' => []],
    ])->assertOk()
        ->assertJsonPath('branch.shipment_permissions.view', ['all'])
        ->assertJsonPath('branch.shipment_permissions.delete', []);

    // Exposed on show + index.
    $this->getJson("/api/branches/{$created['id']}")
        ->assertOk()
        ->assertJsonPath('branch.shipment_permissions.view', ['all']);
    $this->getJson('/api/branches')
        ->assertOk()
        ->assertJsonPath('data.0.shipment_permissions.view', ['all']);

    // Also settable (partially) through the normal branch update.
    $this->patchJson("/api/branches/{$created['id']}", [
        'shipment_permissions' => ['create' => ['warehouse']],
    ])->assertOk()
        ->assertJsonPath('branch.shipment_permissions.create', ['warehouse'])
        ->assertJsonPath('branch.shipment_permissions.view', ['all']);
});

test('admin endpoint validates scopes, actions and presence', function () {
    $admin = User::factory()->admin()->create();
    [$mine] = permWorld(['branch']);
    Sanctum::actingAs($admin);

    $this->patchJson("/api/admin/branches/{$mine->id}/shipment-permissions", [
        'shipment_permissions' => ['view' => ['everything']],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('shipment_permissions.view.0');

    $this->patchJson("/api/admin/branches/{$mine->id}/shipment-permissions", [
        'shipment_permissions' => ['fly' => ['all']],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('shipment_permissions');

    $this->patchJson("/api/admin/branches/{$mine->id}/shipment-permissions", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('shipment_permissions');

    $this->patchJson('/api/admin/branches/999999/shipment-permissions', [
        'shipment_permissions' => ['view' => ['all']],
    ])->assertNotFound();
});

test('non-admin staff cannot change branch shipment permissions', function () {
    [$mine] = permWorld(['branch']);
    Sanctum::actingAs(tripsEmployeeFor($mine));

    $this->patchJson("/api/admin/branches/{$mine->id}/shipment-permissions", [
        'shipment_permissions' => ['view' => ['all']],
    ])->assertForbidden();

    expect($mine->fresh()->shipmentScopesFor('view'))->toBe(['branch']);
});

test('shipment permissions do not leak into the public branch reference', function () {
    permWorld(['all']);

    $this->getJson('/api/customer/reference/branches')
        ->assertOk()
        ->assertJsonMissingPath('data.0.shipment_permissions')
        ->assertJsonMissingPath('data.0.shipment_visibility');
});

test('migration backfills the matrix from shipment_visibility and drops the old column', function () {
    // Recreate the pre-migration schema shape, seed one branch per
    // old visibility value, then run the migration's up().
    Schema::table('branches', function (Blueprint $table): void {
        $table->dropColumn('shipment_permissions');
        $table->string('shipment_visibility')->default('own');
    });

    $city = City::query()->create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    foreach (['own', 'warehouse', 'district', 'all'] as $visibility) {
        DB::table('branches')->insert([
            'name' => 'فرع '.$visibility,
            'status' => 'active',
            'city_id' => $city->id,
            'shipment_visibility' => $visibility,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $migration = require database_path(
        'migrations/2026_12_17_170000_add_shipment_permissions_to_branches_table.php',
    );
    $migration->up();

    expect(Schema::hasColumn('branches', 'shipment_visibility'))->toBeFalse()
        ->and(Schema::hasColumn('branches', 'shipment_permissions'))->toBeTrue();

    $expectedView = [
        'own' => ['branch'],
        'warehouse' => ['warehouse'],
        'district' => ['district'],
        'all' => ['all'],
    ];
    foreach ($expectedView as $visibility => $view) {
        $branch = Branch::query()->where('name', 'فرع '.$visibility)->firstOrFail();
        expect($branch->normalizedShipmentPermissions())->toBe([
            'view' => $view,
            'create' => ['branch'],
            'edit' => ['branch'],
            'delete' => ['branch'],
        ]);
    }
});

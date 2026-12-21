<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Fleet\Domain\Enums\VehicleStatus;
use App\Features\Fleet\Infrastructure\Persistence\Models\Vehicle;
use App\Features\Permissions\Infrastructure\Persistence\Models\UserPermission;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('a branch manager lists active couriers by name and phone for the assignment dropdowns', function () {
    $courier = User::factory()->courier()->create([
        'full_name' => 'موصل نشط',
        'phone' => '777111222',
    ]);
    Employee::factory()->create(['user_id' => $courier->id, 'branch_id' => tripsSourceBranch()->id]);
    Sanctum::actingAs(tripsManagerFor(tripsSourceBranch()));

    $this->getJson('/api/branch-manager/couriers')
        ->assertOk()
        ->assertJsonPath('couriers', [[
            'id' => $courier->id,
            'full_name' => 'موصل نشط',
            'phone' => '777111222',
        ]]);
});

test('the courier roster returns only active users with the courier role', function () {
    $active = User::factory()->courier()->create();
    Employee::factory()->create(['user_id' => $active->id, 'branch_id' => tripsSourceBranch()->id]);
    User::factory()->courier()->suspended()->create();
    User::factory()->courier()->create(['status' => UserStatus::Inactive]);
    User::factory()->driver()->create();
    User::factory()->employee()->create();
    User::factory()->create(); // customer
    Sanctum::actingAs(tripsManagerFor(tripsSourceBranch()));

    $ids = collect($this->getJson('/api/branch-manager/couriers')->assertOk()->json('couriers'))
        ->pluck('id')->all();

    expect($ids)->toBe([$active->id]);
});

test('a branch manager lists active drivers with their vehicles embedded for the trip form', function () {
    $driver = User::factory()->driver()->create([
        'full_name' => 'سائق نشط',
        'phone' => '777333444',
    ]);
    $truck = Vehicle::factory()->create([
        'user_id' => $driver->id,
        'type' => 'truck',
        'model' => 'Mitsubishi Canter',
        'plate_number' => '123456',
        'status' => VehicleStatus::Active,
    ]);
    $hilux = Vehicle::factory()->create([
        'user_id' => $driver->id,
        'type' => 'hilux',
        'model' => 'Toyota Hilux',
        'plate_number' => '654321',
        'status' => VehicleStatus::Maintenance,
    ]);
    $driverWithoutVehicle = User::factory()->driver()->create([
        'full_name' => 'سائق بلا مركبة',
        'phone' => '777555666',
    ]);
    Employee::factory()->create(['user_id' => $driver->id, 'branch_id' => tripsSourceBranch()->id]);
    Employee::factory()->create(['user_id' => $driverWithoutVehicle->id, 'branch_id' => tripsSourceBranch()->id]);
    Sanctum::actingAs(tripsManagerFor(tripsSourceBranch()));

    $drivers = collect($this->getJson('/api/branch-manager/drivers')->assertOk()->json('drivers'))
        ->keyBy('id');

    expect($drivers->get($driver->id))->toBe([
        'id' => $driver->id,
        'full_name' => 'سائق نشط',
        'phone' => '777333444',
        'vehicles' => [
            [
                'id' => $truck->id,
                'type' => 'truck',
                'model' => 'Mitsubishi Canter',
                'plate_number' => '123456',
                'status' => 'active',
            ],
            [
                'id' => $hilux->id,
                'type' => 'hilux',
                'model' => 'Toyota Hilux',
                'plate_number' => '654321',
                'status' => 'maintenance',
            ],
        ],
    ])->and($drivers->get($driverWithoutVehicle->id)['vehicles'])->toBe([]);
});

test('the driver roster returns only active users with the driver role', function () {
    $active = User::factory()->driver()->create();
    Employee::factory()->create(['user_id' => $active->id, 'branch_id' => tripsSourceBranch()->id]);
    $suspended = User::factory()->driver()->suspended()->create();
    Vehicle::factory()->create(['user_id' => $suspended->id]);
    User::factory()->driver()->create(['status' => UserStatus::Inactive]);
    User::factory()->courier()->create();
    User::factory()->employee()->create();
    Sanctum::actingAs(tripsManagerFor(tripsSourceBranch()));

    $ids = collect($this->getJson('/api/branch-manager/drivers')->assertOk()->json('drivers'))
        ->pluck('id')->all();

    expect($ids)->toBe([$active->id]);
});

test('a plain employee without the roster permissions is forbidden', function () {
    // Employees hold both permissions by role default, so revoke them
    // per-user: without the permission the rosters must refuse.
    $employee = tripsEmployeeFor(tripsSourceBranch());
    foreach (['shipments.assign_courier', 'trips.manage'] as $code) {
        UserPermission::query()->create([
            'user_id' => $employee->id,
            'permission_code' => $code,
            'granted' => false,
        ]);
    }
    Sanctum::actingAs($employee);

    $this->getJson('/api/branch-manager/couriers')->assertForbidden();
    $this->getJson('/api/branch-manager/drivers')->assertForbidden();
});

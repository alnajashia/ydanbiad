<?php

use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Create a scheduled trip through the real API as an admin.
 *
 * @return array<string, mixed>
 */
function tripsApiCreateTrip(User $driver, ?int $sourceBranchId = null, ?int $destinationBranchId = null): array
{
    Sanctum::actingAs(User::factory()->admin()->create());

    return test()->postJson('/api/trips', [
        'source_branch_id' => $sourceBranchId ?? tripsSourceBranch()->id,
        'destination_branch_id' => $destinationBranchId ?? tripsDestinationBranch()->id,
        'driver_user_id' => $driver->id,
    ])->assertCreated()->json('trip');
}

test('a source-branch employee assigns an eligible shipment without changing its status', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = tripsApiCreateTrip($driver, $source->id, $destination->id);
    $shipment = tripsShipment($source, $destination, 'at_source_branch', 4.25);

    Sanctum::actingAs(tripsEmployeeFor($source));

    $this->postJson("/api/trips/{$trip['id']}/shipments", ['shipment_id' => $shipment->id])
        ->assertOk()
        ->assertJsonPath('trip.shipments_count', 1)
        ->assertJsonPath('trip.total_weight', 4.25);

    $shipment->refresh();
    expect($shipment->trip_id)->toBe($trip['id'])
        ->and($shipment->status->value)->toBe('at_source_branch');
});

test('an admin can assign a shipment, and warehouse shipments are eligible too', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = tripsApiCreateTrip($driver, $source->id, $destination->id);
    $shipment = tripsShipment($source, $destination, 'at_source_branch');

    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson("/api/trips/{$trip['id']}/shipments", ['shipment_id' => $shipment->id])
        ->assertOk()
        ->assertJsonPath('trip.shipments_count', 1);
});

test('an employee of another branch and a driver cannot assign shipments', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = tripsApiCreateTrip($driver, $source->id, $destination->id);
    $shipment = tripsShipment($source, $destination);

    Sanctum::actingAs(tripsEmployeeFor(tripsThirdBranch()));
    $this->postJson("/api/trips/{$trip['id']}/shipments", ['shipment_id' => $shipment->id])
        ->assertForbidden();

    Sanctum::actingAs($driver);
    $this->postJson("/api/trips/{$trip['id']}/shipments", ['shipment_id' => $shipment->id])
        ->assertForbidden();
});

test('a shipment located at another branch cannot be assigned', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = tripsApiCreateTrip($driver, $source->id, $destination->id);
    // Physically at the destination branch (its sender branch is the destination).
    $shipment = tripsShipment($destination, $source, 'at_source_branch');

    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson("/api/trips/{$trip['id']}/shipments", ['shipment_id' => $shipment->id])
        ->assertUnprocessable()->assertJsonValidationErrors('shipment_id');
});

test('a shipment that is not at a branch yet cannot be assigned', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = tripsApiCreateTrip($driver, $source->id, $destination->id);
    $shipment = tripsShipment($source, $destination, 'awaiting_pickup');

    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson("/api/trips/{$trip['id']}/shipments", ['shipment_id' => $shipment->id])
        ->assertUnprocessable()->assertJsonValidationErrors('shipment_id');
});

test('a shipment already assigned to another trip cannot be double-assigned', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $first = tripsApiCreateTrip($driver, $source->id, $destination->id);
    $second = tripsApiCreateTrip($driver, $source->id, $destination->id);
    $shipment = tripsShipment($source, $destination);

    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson("/api/trips/{$first['id']}/shipments", ['shipment_id' => $shipment->id])->assertOk();
    $this->postJson("/api/trips/{$second['id']}/shipments", ['shipment_id' => $shipment->id])
        ->assertUnprocessable()->assertJsonValidationErrors('shipment_id');
});

test('shipments cannot be assigned to a trip that already departed', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = Trip::factory()->inProgress()->create([
        'source_branch_id' => $source->id,
        'destination_branch_id' => $destination->id,
        'driver_user_id' => $driver->id,
    ]);
    $shipment = tripsShipment($source, $destination);

    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson("/api/trips/{$trip->id}/shipments", ['shipment_id' => $shipment->id])
        ->assertUnprocessable()->assertJsonValidationErrors('trip');
});

test('unassigning removes a shipment cleanly; a foreign shipment is a 404', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = tripsApiCreateTrip($driver, $source->id, $destination->id);
    $shipment = tripsShipment($source, $destination);
    $foreign = tripsShipment($source, $destination);

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->postJson("/api/trips/{$trip['id']}/shipments", ['shipment_id' => $shipment->id])->assertOk();

    $this->deleteJson("/api/trips/{$trip['id']}/shipments/{$shipment->id}")
        ->assertOk()
        ->assertJsonPath('trip.shipments_count', 0);

    expect($shipment->fresh()->trip_id)->toBeNull();

    $this->deleteJson("/api/trips/{$trip['id']}/shipments/{$foreign->id}")->assertNotFound();
});

test('the assigned driver departs the trip and every shipment goes in transit', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = tripsApiCreateTrip($driver, $source->id, $destination->id);
    $shipment = tripsShipment($source, $destination);

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->postJson("/api/trips/{$trip['id']}/shipments", ['shipment_id' => $shipment->id])->assertOk();

    Sanctum::actingAs($driver);
    $this->postJson("/api/trips/{$trip['id']}/depart")
        ->assertOk()
        ->assertJsonPath('trip.status', 'in_progress')
        ->assertJsonPath('trip.shipments_count', 1);

    $stored = Trip::query()->findOrFail($trip['id']);
    expect($stored->departed_at)->not->toBeNull()
        ->and($shipment->fresh()->status->value)->toBe('in_transit');

    // A second departure is a wrong-state transition.
    $this->postJson("/api/trips/{$trip['id']}/depart")
        ->assertUnprocessable()->assertJsonValidationErrors('status');
});

test('a source-branch employee can depart, but destination staff and admins cannot', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = tripsApiCreateTrip($driver, $source->id, $destination->id);

    Sanctum::actingAs(tripsEmployeeFor($destination));
    $this->postJson("/api/trips/{$trip['id']}/depart")->assertForbidden();

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->postJson("/api/trips/{$trip['id']}/depart")->assertForbidden();

    Sanctum::actingAs(tripsEmployeeFor($source));
    $this->postJson("/api/trips/{$trip['id']}/depart")
        ->assertOk()
        ->assertJsonPath('trip.status', 'in_progress');
});

test('arrival completes the trip and moves shipments to the destination branch state', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = tripsApiCreateTrip($driver, $source->id, $destination->id);
    $shipment = tripsShipment($source, $destination);

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->postJson("/api/trips/{$trip['id']}/shipments", ['shipment_id' => $shipment->id])->assertOk();

    // Arrival before departure is a wrong-state transition (a code is
    // supplied so the request reaches the state check).
    Sanctum::actingAs(tripsEmployeeFor($destination));
    $this->postJson("/api/trips/{$trip['id']}/arrive", ['code' => '000000'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');

    Sanctum::actingAs($driver);
    $otpCode = $this->postJson("/api/trips/{$trip['id']}/depart")->assertOk()->json('otp_code');

    // The destination employee receives the trip with the same OTP the
    // driver shows — arrival IS the destination-branch receipt.
    Sanctum::actingAs(tripsEmployeeFor($destination));
    $this->postJson("/api/trips/{$trip['id']}/arrive", ['code' => $otpCode])
        ->assertOk()
        ->assertJsonPath('trip.status', 'completed');

    $stored = Trip::query()->findOrFail($trip['id']);
    expect($stored->arrived_at)->not->toBeNull()
        ->and($shipment->fresh()->status->value)->toBe('at_destination_branch');
});

test('the driver can also confirm arrival', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = Trip::factory()->inProgress()->create([
        'source_branch_id' => $source->id,
        'destination_branch_id' => $destination->id,
        'driver_user_id' => $driver->id,
        'otp_code' => \Illuminate\Support\Facades\Hash::make('445566'),
    ]);

    Sanctum::actingAs($driver);
    $this->postJson("/api/trips/{$trip->id}/arrive", ['code' => '445566'])
        ->assertOk()
        ->assertJsonPath('trip.status', 'completed');
});

test('cancelling a scheduled trip releases its shipments; a departed trip cannot be cancelled', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $trip = tripsApiCreateTrip($driver, $source->id, $destination->id);
    $shipment = tripsShipment($source, $destination);

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->postJson("/api/trips/{$trip['id']}/shipments", ['shipment_id' => $shipment->id])->assertOk();

    // Another branch's employee cannot cancel.
    Sanctum::actingAs(tripsEmployeeFor(tripsThirdBranch()));
    $this->postJson("/api/trips/{$trip['id']}/cancel")->assertForbidden();

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->postJson("/api/trips/{$trip['id']}/cancel")
        ->assertOk()
        ->assertJsonPath('trip.status', 'cancelled')
        ->assertJsonPath('trip.shipments_count', 0);

    expect($shipment->fresh()->trip_id)->toBeNull()
        ->and($shipment->fresh()->status->value)->toBe('at_source_branch');

    $active = Trip::factory()->inProgress()->create([
        'source_branch_id' => $source->id,
        'destination_branch_id' => $destination->id,
    ]);
    $this->postJson("/api/trips/{$active->id}/cancel")
        ->assertUnprocessable()->assertJsonValidationErrors('status');
});

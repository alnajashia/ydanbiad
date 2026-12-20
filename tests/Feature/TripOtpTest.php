<?php

use App\Features\Customers\Domain\Enums\VerificationType;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\CustomerNotification;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function tripOtpTrip(Branch $source, Branch $destination, User $driver, int $shipmentCount = 1): array
{
    Sanctum::actingAs(User::factory()->admin()->create());

    $trip = test()->postJson('/api/trips', [
        'source_branch_id' => $source->id,
        'destination_branch_id' => $destination->id,
        'driver_user_id' => $driver->id,
    ])->assertCreated()->json('trip');

    $shipments = [];

    for ($i = 0; $i < $shipmentCount; $i++) {
        $shipment = tripsShipment($source, $destination, 'at_source_branch');
        test()->postJson("/api/trips/{$trip['id']}/shipments", [
            'shipment_id' => $shipment->id,
        ])->assertOk();
        $shipments[] = $shipment;
    }

    return [$trip, $shipments];
}

function tripOtpDepart(array $trip, User $actor): string
{
    Sanctum::actingAs($actor);

    return test()->postJson("/api/trips/{$trip['id']}/depart")
        ->assertOk()
        ->assertJsonPath('trip.status', 'in_progress')
        ->json('otp_code');
}

test('departing a trip generates one OTP and notifies the driver with it', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    [$trip] = tripOtpTrip($source, $destination, $driver);

    $otpCode = tripOtpDepart($trip, $driver);

    expect($otpCode)->toBeString()->toHaveLength(6);
    // DB-004: only a hash of the OTP is stored, never the plain code.
    $storedOtp = Trip::query()->findOrFail($trip['id'])->otp_code;
    expect($storedOtp)->not->toBe($otpCode)
        ->and(\Illuminate\Support\Facades\Hash::check($otpCode, $storedOtp))->toBeTrue();

    // The driver now gets two notifications: one at creation ("لديك رحلة
    // توصيل جديدة") and one at depart carrying the OTP.
    $notification = CustomerNotification::query()
        ->where('user_id', $driver->id)
        ->where('title', 'like', 'بدأت الرحلة%')
        ->firstOrFail();
    expect($notification->body)->toContain($otpCode);

    // The OTP is never part of the general trip resource.
    Sanctum::actingAs($driver);
    $this->getJson("/api/driver/trips/{$trip['id']}")
        ->assertOk()
        ->assertJsonMissing(['otp_code']);
});

test('the same trip OTP verifies the source handover and the destination receipt', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    [$trip, $shipments] = tripOtpTrip($source, $destination, $driver);
    $otpCode = tripOtpDepart($trip, $driver);
    $keeper = tripsKeeperFor($source);

    // Source handover: the keeper verifies the code the driver shows.
    Sanctum::actingAs($keeper);
    $this->postJson("/api/trips/{$trip['id']}/verify-driver-handover", ['code' => $otpCode])
        ->assertOk()
        ->assertJsonPath('trip.status', 'in_progress');
    expect(Trip::query()->findOrFail($trip['id'])->otp_handed_over_at)->not->toBeNull();

    // Destination receipt: the destination employee verifies the SAME code.
    Sanctum::actingAs(tripsEmployeeFor($destination));
    $this->postJson("/api/trips/{$trip['id']}/arrive", ['code' => $otpCode])
        ->assertOk()
        ->assertJsonPath('trip.status', 'completed');
    expect(Trip::query()->findOrFail($trip['id'])->otp_received_at)->not->toBeNull()
        ->and(Shipment::query()->findOrFail($shipments[0]->id)->status->value)->toBe('at_destination_branch');
});

test('a wrong trip OTP is rejected at handover and at arrival', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    [$trip] = tripOtpTrip($source, $destination, $driver);
    tripOtpDepart($trip, $driver);

    Sanctum::actingAs(tripsKeeperFor($source));
    $this->postJson("/api/trips/{$trip['id']}/verify-driver-handover", ['code' => '000000'])
        ->assertUnprocessable()->assertJsonValidationErrors('code');

    Sanctum::actingAs(tripsEmployeeFor($destination));
    $this->postJson("/api/trips/{$trip['id']}/arrive", ['code' => '000000'])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
});

test('a handover cannot be verified before the trip departs or twice', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    [$trip] = tripOtpTrip($source, $destination, $driver);
    $keeper = tripsKeeperFor($source);

    Sanctum::actingAs($keeper);
    $this->postJson("/api/trips/{$trip['id']}/verify-driver-handover", ['code' => '123456'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');

    $otpCode = tripOtpDepart($trip, $driver);

    Sanctum::actingAs($keeper);
    $this->postJson("/api/trips/{$trip['id']}/verify-driver-handover", ['code' => $otpCode])->assertOk();
    $this->postJson("/api/trips/{$trip['id']}/verify-driver-handover", ['code' => $otpCode])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
});

test('only a source-branch employee or keeper verifies the handover', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    [$trip] = tripOtpTrip($source, $destination, $driver);
    $otpCode = tripOtpDepart($trip, $driver);

    // The branch manager is not a handover party.
    Sanctum::actingAs(tripsManagerFor($source));
    $this->postJson("/api/trips/{$trip['id']}/verify-driver-handover", ['code' => $otpCode])
        ->assertForbidden();

    // A keeper of another branch is refused.
    Sanctum::actingAs(tripsKeeperFor($destination));
    $this->postJson("/api/trips/{$trip['id']}/verify-driver-handover", ['code' => $otpCode])
        ->assertForbidden();

    // A source-branch employee may verify it too.
    Sanctum::actingAs(tripsEmployeeFor($source));
    $this->postJson("/api/trips/{$trip['id']}/verify-driver-handover", ['code' => $otpCode])
        ->assertOk();
});

test('arrival notifies the customer and stores an SMS row with the delivery code', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    [$trip, $shipments] = tripOtpTrip($source, $destination, $driver);
    $otpCode = tripOtpDepart($trip, $driver);

    Sanctum::actingAs(tripsEmployeeFor($destination));
    $this->postJson("/api/trips/{$trip['id']}/arrive", ['code' => $otpCode])->assertOk();

    $shipment = Shipment::query()->findOrFail($shipments[0]->id);
    $deliveryCode = $shipment->verifications()
        ->where('verification_type', VerificationType::DeliveryToRecipient)
        ->whereNull('verified_at')
        ->value('code');

    $customerUserId = $shipment->customer->user_id;

    $notification = CustomerNotification::query()
        ->where('user_id', $customerUserId)
        ->where('shipment_id', $shipment->id)
        ->firstOrFail();
    expect($notification->body)->toContain($deliveryCode)
        ->and($notification->body)->toContain($destination->name);

    $sms = SmsMessage::query()
        ->where('shipment_id', $shipment->id)
        ->where('purpose', 'arrival')
        ->firstOrFail();
    expect($sms->body)->toBe($notification->body)
        ->and($sms->status)->toBe('queued')
        ->and($sms->recipient_phone)->toBe(User::query()->findOrFail($customerUserId)->phone);
});

test('a branch manager creates and starts trips for their own branch only', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();
    $manager = tripsManagerFor($source);

    Sanctum::actingAs($manager);
    $trip = $this->postJson('/api/trips', [
        'source_branch_id' => $source->id,
        'destination_branch_id' => $destination->id,
        'driver_user_id' => $driver->id,
    ])->assertCreated()->json('trip');

    // "بدء الرحلة" — the manager starts the trip and receives the OTP.
    $otpCode = $this->postJson("/api/trips/{$trip['id']}/depart")
        ->assertOk()
        ->assertJsonPath('trip.status', 'in_progress')
        ->json('otp_code');
    expect($otpCode)->toBeString()->toHaveLength(6);

    // Another branch is out of reach, for creation and for departure.
    $this->postJson('/api/trips', [
        'source_branch_id' => $destination->id,
        'destination_branch_id' => $source->id,
        'driver_user_id' => $driver->id,
    ])->assertForbidden();

    Sanctum::actingAs(tripsManagerFor($destination));
    $this->postJson("/api/trips/{$trip['id']}/depart")->assertForbidden();
});

test('a driver cannot create trips', function () {
    $source = tripsSourceBranch();
    $destination = tripsDestinationBranch();
    $driver = User::factory()->driver()->create();

    Sanctum::actingAs($driver);
    $this->postJson('/api/trips', [
        'source_branch_id' => $source->id,
        'destination_branch_id' => $destination->id,
        'driver_user_id' => $driver->id,
    ])->assertForbidden();
});

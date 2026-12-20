<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Database\Seeders\CustomerReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * @return array<string, mixed>
 */
function statusActionsPayload(array $overrides = []): array
{
    return array_merge([
        'recipient_name' => 'محمد عبدالله',
        'recipient_phone' => '777123456',
        'pickup_branch' => 'فرع تعز - المدينة',
        'pickup_method' => 'another_address',
        ...pickupLocationPayload(),
        'pickup_person' => 'أحمد علي',
        'pickup_address' => 'صنعاء - شارع الزبيري',
        'pickup_date' => '2026-12-20',
        'pickup_slot' => 'afternoon',
        'parcels' => [
            [
                'type' => 'documents',
                'description' => 'ملفات جامعية',
                'item_count' => 2,
                'weight' => 1.5,
                'is_fragile' => false,
                'has_chemicals' => false,
            ],
        ],
    ], $overrides);
}

function statusActionsShipment(): Shipment
{
    $created = test()->postJson('/api/customer/shipments', statusActionsPayload())
        ->assertCreated()
        ->json('shipment');

    return Shipment::query()->findOrFail($created['id']);
}

beforeEach(function () {
    $this->seed(CustomerReferenceSeeder::class);
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user);
});

test('the sender edits his shipment while it is still with him, still without branch, weight or price', function () {
    $shipment = statusActionsShipment();
    expect($shipment->sender_branch_id)->toBeNull()
        ->and($shipment->total_weight)->toBeNull()
        ->and($shipment->total_price)->toBeNull()
        ->and($shipment->pickup_branch_name)->toBeNull();

    $this->putJson("/api/customer/shipments/{$shipment->id}", statusActionsPayload([
        'recipient_name' => 'سارة خالد',
        'parcels' => [
            [
                'type' => 'documents',
                'description' => 'ملفات جامعية',
                'item_count' => 2,
                'weight' => 4.0,
                'is_fragile' => false,
                'has_chemicals' => false,
            ],
        ],
    ]))->assertOk()
        ->assertJsonPath('shipment.recipient_name', 'سارة خالد')
        ->assertJsonPath('shipment.status', 'awaiting_pickup')
        ->assertJsonPath('shipment.tracking_number', $shipment->tracking_number);

    $shipment->refresh();
    expect($shipment->sender_branch_id)->toBeNull()
        ->and($shipment->total_weight)->toBeNull()
        ->and($shipment->total_price)->toBeNull()
        ->and($shipment->parcels)->toHaveCount(1)
        ->and($shipment->parcels->first()->weight)->toBeNull();
});

test('the sender deletes his shipment while it is still with him', function () {
    $shipment = statusActionsShipment();

    $this->deleteJson("/api/customer/shipments/{$shipment->id}")->assertOk();

    // DB-003: soft delete — gone from normal queries, row retained.
    expect(Shipment::query()->find($shipment->id))->toBeNull();
    $this->assertSoftDeleted('shipments', ['id' => $shipment->id]);
});

test('cancel keeps the shipment in the database and the sender can undo it', function () {
    $shipment = statusActionsShipment();

    $this->postJson("/api/customer/shipments/{$shipment->id}/cancel")
        ->assertOk()
        ->assertJsonPath('shipment.status', 'cancelled')
        ->assertJsonPath('shipment.status_label', 'ملغاة');

    $shipment->refresh();
    expect($shipment->status->value)->toBe('cancelled')
        ->and($shipment->previous_status->value)->toBe('awaiting_pickup');

    $this->postJson("/api/customer/shipments/{$shipment->id}/uncancel")
        ->assertOk()
        ->assertJsonPath('shipment.status', 'awaiting_pickup');

    expect($shipment->refresh()->previous_status)->toBeNull();
});

test('edit delete and cancel are refused once the courier has collected the shipment', function () {
    $shipment = statusActionsShipment();
    $shipment->update(['status' => 'to_source_branch']);

    $this->putJson("/api/customer/shipments/{$shipment->id}", statusActionsPayload())
        ->assertUnprocessable();
    $this->deleteJson("/api/customer/shipments/{$shipment->id}")
        ->assertUnprocessable();
    $this->postJson("/api/customer/shipments/{$shipment->id}/cancel")
        ->assertUnprocessable();

    expect(Shipment::query()->find($shipment->id))->not->toBeNull();
});

test('another customer cannot touch someone else\'s shipment', function () {
    $shipment = statusActionsShipment();

    Sanctum::actingAs(User::factory()->create());

    $this->putJson("/api/customer/shipments/{$shipment->id}", statusActionsPayload())->assertNotFound();
    $this->deleteJson("/api/customer/shipments/{$shipment->id}")->assertNotFound();
    $this->postJson("/api/customer/shipments/{$shipment->id}/cancel")->assertNotFound();
});

test('the admin holds a shipment and resuming restores its previous status', function () {
    $shipment = statusActionsShipment();
    $shipment->update(['status' => 'in_transit']);

    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson("/api/admin/shipments/{$shipment->id}/hold")
        ->assertOk()
        ->assertJsonPath('shipment.status', 'on_hold')
        ->assertJsonPath('shipment.status_label', 'معلقة');

    expect($shipment->refresh()->previous_status->value)->toBe('in_transit');

    $this->postJson("/api/admin/shipments/{$shipment->id}/resume")
        ->assertOk()
        ->assertJsonPath('shipment.status', 'in_transit');

    expect($shipment->refresh()->previous_status)->toBeNull();
});

test('an admin cancellation mid-journey cannot be undone by the sender, only by the admin', function () {
    $shipment = statusActionsShipment();
    $shipment->update(['status' => 'at_source_branch']);

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->postJson("/api/admin/shipments/{$shipment->id}/cancel")
        ->assertOk()
        ->assertJsonPath('shipment.status', 'cancelled');

    Sanctum::actingAs($this->user);
    $this->postJson("/api/customer/shipments/{$shipment->id}/uncancel")
        ->assertUnprocessable();

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->postJson("/api/admin/shipments/{$shipment->id}/uncancel")
        ->assertOk()
        ->assertJsonPath('shipment.status', 'at_source_branch');
});

<?php

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('sms live revision changes when a message status changes', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $message = SmsMessage::query()->create([
        'recipient_phone' => '777123456',
        'body' => 'test',
        'purpose' => 'gateway_test',
        'status' => 'queued',
        'attempts' => 0,
    ]);

    $before = $this->getJson('/api/admin/sms-gateway/live')
        ->assertOk()
        ->assertJsonStructure(['revision', 'online', 'server_time'])
        ->json('revision');

    $message->update(['status' => 'sent', 'sent_at' => now()]);

    $after = $this->getJson('/api/admin/sms-gateway/live')
        ->assertOk()
        ->json('revision');

    expect($after)->not->toBe($before);
});

test('sms live revision is admin only', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/admin/sms-gateway/live')->assertForbidden();
});

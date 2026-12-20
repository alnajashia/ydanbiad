<?php

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewayDevice;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewaySetting;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.sms_gateway.key' => 'test-gateway-key']);
});

function smsDeviceHeaders(?string $uuid = null): array
{
    $headers = ['X-SMS-GATEWAY-KEY' => 'test-gateway-key'];
    if ($uuid !== null) {
        $headers['X-SMS-DEVICE-ID'] = $uuid;
    }

    return $headers;
}

function smsRegisterDevice($test, string $uuid, array $payload = [])
{
    return $test->withHeaders(smsDeviceHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/register', array_merge([
            'device_uuid' => $uuid,
            'name' => 'هاتف الإرسال',
            'available_sims' => [['slot' => 1, 'carrier' => 'Yemen Mobile']],
            'app_version' => '1.0.0',
            'platform' => 'android',
        ], $payload));
}

function smsQueuedMessage(array $attributes = []): SmsMessage
{
    return SmsMessage::query()->create(array_merge([
        'recipient_phone' => '777123456',
        'body' => 'رسالة',
        'purpose' => 'gateway_test',
        'status' => 'queued',
        'attempts' => 0,
    ], $attributes));
}

test('register auto-creates a device with defaults copied from global settings', function () {
    SmsGatewaySetting::current()->update([
        'enabled' => true,
        'preferred_sim_slot' => 2,
        'lock_sim_selection' => true,
        'poll_interval_seconds' => 7,
        'send_delay_ms' => 2000,
    ]);

    $uuid = '11111111-1111-4111-8111-111111111111';

    smsRegisterDevice($this, $uuid)
        ->assertOk()
        ->assertJsonPath('device.device_uuid', $uuid)
        ->assertJsonPath('device.name', 'هاتف الإرسال')
        ->assertJsonPath('device.enabled', true)
        ->assertJsonPath('device.connection_blocked', false)
        ->assertJsonPath('device.is_connected', true)
        ->assertJsonPath('device.app_version', '1.0.0')
        ->assertJsonPath('settings.enabled', true)
        ->assertJsonPath('settings.preferred_sim_slot', 2)
        ->assertJsonPath('settings.lock_sim_selection', true)
        ->assertJsonPath('settings.poll_interval_seconds', 7)
        ->assertJsonPath('settings.send_delay_ms', 2000);

    // Re-registering the same phone updates it instead of duplicating.
    smsRegisterDevice($this, $uuid, [
        'name' => 'هاتف الفرع',
        'available_sims' => json_encode([['slot' => 2, 'carrier' => 'MTN']]),
        'app_version' => '1.0.1',
    ])->assertOk()->assertJsonPath('device.name', 'هاتف الفرع');

    expect(SmsGatewayDevice::query()->count())->toBe(1)
        ->and(SmsGatewayDevice::query()->first()->available_sims[0]['slot'])->toBe(2)
        ->and(SmsGatewayDevice::query()->first()->app_version)->toBe('1.0.1');
});

test('unknown device header auto-registers on pending', function () {
    $uuid = '22222222-2222-4222-8222-222222222222';

    $this->withHeaders(smsDeviceHeaders($uuid))
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->assertJsonPath('device.device_uuid', $uuid)
        ->assertJsonPath('messages', []);

    expect(SmsGatewayDevice::query()->where('device_uuid', $uuid)->exists())->toBeTrue();
});

test('blocked device gets 403 connection_blocked and no heartbeat update', function () {
    $uuid = '33333333-3333-4333-8333-333333333333';
    smsRegisterDevice($this, $uuid)->assertOk();

    $device = SmsGatewayDevice::query()->first();
    $device->update([
        'connection_blocked' => true,
        'last_heartbeat_at' => now()->subHour(),
    ]);

    smsRegisterDevice($this, $uuid)
        ->assertForbidden()
        ->assertJsonPath('code', 'connection_blocked');

    $this->withHeaders(smsDeviceHeaders($uuid))
        ->getJson('/api/sms-gateway/pending')
        ->assertForbidden()
        ->assertJsonPath('code', 'connection_blocked');

    expect($device->refresh()->last_heartbeat_at->lt(now()->subMinutes(30)))->toBeTrue();
});

test('global connection block refuses registration with connection_blocked', function () {
    SmsGatewaySetting::current()->update(['connection_blocked' => true]);

    $uuid = '44444444-4444-4444-8444-444444444444';
    smsRegisterDevice($this, $uuid)
        ->assertForbidden()
        ->assertJsonPath('code', 'connection_blocked');

    expect(SmsGatewayDevice::query()->count())->toBe(0);
});

test('deleted device cannot re-register or poll', function () {
    $uuid = '55555555-5555-4555-8555-555555555555';
    smsRegisterDevice($this, $uuid)->assertOk();
    $device = SmsGatewayDevice::query()->first();

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->deleteJson("/api/admin/sms-gateway/devices/{$device->id}")->assertOk();

    expect($device->refresh()->trashed())->toBeTrue()
        ->and($device->connection_blocked)->toBeTrue();

    smsRegisterDevice($this, $uuid)
        ->assertForbidden()
        ->assertJsonPath('code', 'device_deleted');

    $this->withHeaders(smsDeviceHeaders($uuid))
        ->getJson('/api/sms-gateway/pending')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_deleted');
});

test('devices claim only unassigned or own messages and pre-assigned test goes to its device', function () {
    $uuidA = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $uuidB = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    smsRegisterDevice($this, $uuidA, ['name' => 'جهاز أ'])->assertOk();
    smsRegisterDevice($this, $uuidB, ['name' => 'جهاز ب'])->assertOk();
    $deviceB = SmsGatewayDevice::query()->where('device_uuid', $uuidB)->first();

    $general = smsQueuedMessage(['body' => 'عامة']);

    Sanctum::actingAs(User::factory()->admin()->create());
    $testId = $this->postJson("/api/admin/sms-gateway/devices/{$deviceB->id}/test", [
        'phone' => '777123456',
    ])->assertCreated()->json('sms.id');

    expect(SmsMessage::query()->find($testId)->gateway_device_id)->toBe($deviceB->id);

    // Device A claims the shared message, never B's test message.
    $claimedByA = $this->withHeaders(smsDeviceHeaders($uuidA))
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->json('messages');

    expect(collect($claimedByA)->pluck('id')->all())->toBe([$general->id])
        ->and($general->refresh()->gateway_device_id)
        ->toBe(SmsGatewayDevice::query()->where('device_uuid', $uuidA)->first()->id)
        ->and(SmsMessage::query()->find($testId)->status)->toBe('queued');

    // Device B then claims its pre-assigned test message.
    $claimedByB = $this->withHeaders(smsDeviceHeaders($uuidB))
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->json('messages');

    expect(collect($claimedByB)->pluck('id')->all())->toBe([$testId]);
});

test('report by the wrong device is rejected and by the owner succeeds', function () {
    $uuidA = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1';
    $uuidB = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb1';
    smsRegisterDevice($this, $uuidA)->assertOk();
    smsRegisterDevice($this, $uuidB)->assertOk();
    $deviceB = SmsGatewayDevice::query()->where('device_uuid', $uuidB)->first();

    $message = smsQueuedMessage([
        'gateway_device_id' => $deviceB->id,
        'status' => 'sending',
        'attempts' => 1,
    ]);

    $this->withHeaders(smsDeviceHeaders($uuidA))
        ->postJson("/api/sms-gateway/{$message->id}/report", ['status' => 'sent', 'sim_slot' => 1])
        ->assertForbidden()
        ->assertJsonPath('code', 'device_mismatch');

    expect($message->refresh()->status)->toBe('sending');

    $this->withHeaders(smsDeviceHeaders($uuidB))
        ->postJson("/api/sms-gateway/{$message->id}/report", ['status' => 'sent', 'sim_slot' => 2])
        ->assertOk()
        ->assertJsonPath('status', 'sent');

    expect($message->refresh()->sim_slot_used)->toBe(2);
});

test('disabled device and disabled global both stop claiming via effective settings', function () {
    $uuid = '66666666-6666-4666-8666-666666666666';
    smsRegisterDevice($this, $uuid)->assertOk();
    $message = smsQueuedMessage();

    SmsGatewayDevice::query()->first()->update(['enabled' => false]);

    $this->withHeaders(smsDeviceHeaders($uuid))
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->assertJsonPath('settings.enabled', false)
        ->assertJsonPath('messages', []);

    expect($message->refresh()->status)->toBe('queued');

    SmsGatewayDevice::query()->first()->update(['enabled' => true]);
    SmsGatewaySetting::current()->update(['enabled' => false]);

    $this->withHeaders(smsDeviceHeaders($uuid))
        ->getJson('/api/sms-gateway/config')
        ->assertOk()
        ->assertJsonPath('settings.enabled', false);
});

test('admin can list update and delete devices with counts', function () {
    $uuid = '77777777-7777-4777-8777-777777777777';
    smsRegisterDevice($this, $uuid, ['name' => 'هاتف صنعاء'])->assertOk();
    $device = SmsGatewayDevice::query()->first();

    smsQueuedMessage(['gateway_device_id' => $device->id, 'status' => 'sent', 'sent_at' => now()]);
    smsQueuedMessage(['gateway_device_id' => $device->id, 'status' => 'failed', 'failed_at' => now()]);
    $queued = smsQueuedMessage(['gateway_device_id' => $device->id]);

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/admin/sms-gateway/devices')->assertForbidden();

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->getJson('/api/admin/sms-gateway/devices')
        ->assertOk()
        ->assertJsonPath('data.0.id', $device->id)
        ->assertJsonPath('data.0.name', 'هاتف صنعاء')
        ->assertJsonPath('data.0.is_connected', true)
        ->assertJsonPath('data.0.sent_count', 1)
        ->assertJsonPath('data.0.failed_count', 1)
        ->assertJsonStructure(['data' => [[
            'id', 'device_uuid', 'name', 'enabled', 'connection_blocked',
            'preferred_sim_slot', 'lock_sim_selection', 'poll_interval_seconds',
            'send_delay_ms', 'available_sims', 'app_version', 'platform',
            'last_heartbeat_at', 'is_connected', 'sent_count', 'failed_count',
        ]]]);

    $this->putJson("/api/admin/sms-gateway/devices/{$device->id}", [
        'name' => 'هاتف عدن',
        'enabled' => false,
        'preferred_sim_slot' => 2,
        'lock_sim_selection' => true,
        'poll_interval_seconds' => 10,
        'send_delay_ms' => 3000,
    ])->assertOk()
        ->assertJsonPath('device.name', 'هاتف عدن')
        ->assertJsonPath('device.enabled', false)
        ->assertJsonPath('device.preferred_sim_slot', 2)
        ->assertJsonPath('device.poll_interval_seconds', 10);

    // The log shows which device a message belongs to.
    $this->getJson('/api/admin/sms-gateway/messages')
        ->assertOk()
        ->assertJsonPath('data.0.device_name', 'هاتف عدن');

    $this->deleteJson("/api/admin/sms-gateway/devices/{$device->id}")->assertOk();

    $this->getJson('/api/admin/sms-gateway/devices')
        ->assertOk()
        ->assertJsonPath('data', []);

    // Queued message was released back to the shared queue.
    expect($queued->refresh()->gateway_device_id)->toBeNull()
        ->and($queued->status)->toBe('queued');
});

test('legacy requests without device header still work and never take assigned messages', function () {
    $uuid = '88888888-8888-4888-8888-888888888888';
    smsRegisterDevice($this, $uuid)->assertOk();
    $device = SmsGatewayDevice::query()->first();

    $assigned = smsQueuedMessage(['gateway_device_id' => $device->id, 'body' => 'خاصة']);
    $general = smsQueuedMessage(['body' => 'عامة']);

    $this->withHeaders(smsDeviceHeaders())
        ->getJson('/api/sms-gateway/config')
        ->assertOk()
        ->assertJsonPath('config.enabled', true);

    $claimed = $this->withHeaders(smsDeviceHeaders())
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->json('messages');

    expect(collect($claimed)->pluck('id')->all())->toBe([$general->id])
        ->and($assigned->refresh()->status)->toBe('queued');

    $this->withHeaders(smsDeviceHeaders())
        ->postJson("/api/sms-gateway/{$general->id}/report", ['status' => 'sent'])
        ->assertOk()
        ->assertJsonPath('status', 'sent');
});

test('live revision changes when a device appears or heartbeats', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $before = $this->getJson('/api/admin/sms-gateway/live')->assertOk()->json('revision');

    $device = SmsGatewayDevice::query()->create([
        'device_uuid' => '99999999-9999-4999-8999-999999999999',
        'name' => 'جهاز جديد',
        'last_heartbeat_at' => now()->subHour(),
    ]);

    $afterCreate = $this->getJson('/api/admin/sms-gateway/live')->assertOk()->json('revision');
    expect($afterCreate)->not->toBe($before);

    $device->update(['last_heartbeat_at' => now()]);

    $afterHeartbeat = $this->getJson('/api/admin/sms-gateway/live')->assertOk()->json('revision');
    expect($afterHeartbeat)->not->toBe($afterCreate);
});

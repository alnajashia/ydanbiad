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

function smsDeviceHeaders(?string $uuid = null, ?string $token = null): array
{
    $headers = ['X-SMS-GATEWAY-KEY' => 'test-gateway-key'];
    if ($uuid !== null) {
        $headers['X-SMS-DEVICE-ID'] = $uuid;
    }
    if ($token !== null) {
        $headers['X-SMS-DEVICE-TOKEN'] = $token;
    }

    return $headers;
}

/**
 * Admin creates a device account (auto-allow by default) and the
 * phone logs in with it; returns [admin, device, token].
 */
function smsBoundDevice($test, string $uuid, string $username, bool $autoAllow = true, array $account = []): array
{
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);

    $deviceId = $test->postJson('/api/admin/sms-gateway/devices', array_merge([
        'username' => $username,
        'password' => 'device-password',
        'auto_allow' => $autoAllow,
    ], $account))->assertCreated()->json('device.id');

    $token = $test->withHeaders(smsDeviceHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/login', [
            'username' => $username,
            'password' => 'device-password',
            'device_uuid' => $uuid,
            'name' => 'Samsung Galaxy A14',
            'available_sims' => [['slot' => 1, 'carrier' => 'Yemen Mobile']],
            'app_version' => '2.0.0',
            'platform' => 'android',
        ])->assertOk()->json('device_token');

    return [$admin, SmsGatewayDevice::query()->find($deviceId), $token];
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

test('account defaults copy global settings and login stores the real model', function () {
    SmsGatewaySetting::current()->update([
        'enabled' => true,
        'preferred_sim_slot' => 2,
        'lock_sim_selection' => true,
        'poll_interval_seconds' => 7,
        'send_delay_ms' => 2000,
    ]);

    $uuid = '11111111-1111-4111-8111-111111111111';
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);

    // Fresh account: no phone bound, model name empty.
    $this->postJson('/api/admin/sms-gateway/devices', [
        'username' => 'sender1',
        'password' => 'device-password',
        'auto_allow' => true,
    ])->assertCreated()
        ->assertJsonPath('device.username', 'sender1')
        ->assertJsonPath('device.name', null)
        ->assertJsonPath('device.status', 'not_logged_in')
        ->assertJsonPath('device.preferred_sim_slot', 2)
        ->assertJsonPath('device.lock_sim_selection', true)
        ->assertJsonPath('device.poll_interval_seconds', 7)
        ->assertJsonPath('device.send_delay_ms', 2000);

    $this->withHeaders(smsDeviceHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/login', [
            'username' => 'sender1',
            'password' => 'device-password',
            'device_uuid' => $uuid,
            'name' => 'Samsung Galaxy A14',
            'available_sims' => [['slot' => 1, 'carrier' => 'Yemen Mobile']],
            'app_version' => '2.0.0',
            'platform' => 'android',
        ])->assertOk()
        ->assertJsonPath('status', 'approved')
        ->assertJsonPath('device.device_uuid', $uuid)
        ->assertJsonPath('device.name', 'Samsung Galaxy A14')
        ->assertJsonPath('device.is_connected', true)
        ->assertJsonPath('device.app_version', '2.0.0')
        ->assertJsonPath('settings.enabled', true)
        ->assertJsonPath('settings.preferred_sim_slot', 2)
        ->assertJsonPath('settings.lock_sim_selection', true)
        ->assertJsonPath('settings.poll_interval_seconds', 7)
        ->assertJsonPath('settings.send_delay_ms', 2000);

    // Register is now only a status check for the bound phone; it
    // does not rename the device or create another row.
    $this->withHeaders(smsDeviceHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/register', [
            'device_uuid' => $uuid,
            'name' => 'اسم آخر',
            'available_sims' => json_encode([['slot' => 2, 'carrier' => 'MTN']]),
            'app_version' => '2.0.1',
        ])->assertOk()
        ->assertJsonPath('status', 'approved')
        ->assertJsonPath('device.name', 'Samsung Galaxy A14');

    expect(SmsGatewayDevice::query()->count())->toBe(1)
        ->and(SmsGatewayDevice::query()->first()->available_sims[0]['slot'])->toBe(2)
        ->and(SmsGatewayDevice::query()->first()->app_version)->toBe('2.0.1');
});

test('unknown device header is refused until it logs in with an account', function () {
    $uuid = '22222222-2222-4222-8222-222222222222';

    $this->withHeaders(smsDeviceHeaders($uuid))
        ->getJson('/api/sms-gateway/pending')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');

    $this->withHeaders(smsDeviceHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/register', ['device_uuid' => $uuid])
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');

    // Nothing is auto-created by polling or registering any more.
    expect(SmsGatewayDevice::query()->count())->toBe(0);
});

test('blocked device gets 403 connection_blocked and no heartbeat update', function () {
    $uuid = '33333333-3333-4333-8333-333333333333';
    [, $device, $token] = smsBoundDevice($this, $uuid, 'sender1');

    $device->update([
        'connection_blocked' => true,
        'last_heartbeat_at' => now()->subHour(),
    ]);

    $this->withHeaders(smsDeviceHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/register', ['device_uuid' => $uuid])
        ->assertForbidden()
        ->assertJsonPath('code', 'connection_blocked');

    $this->withHeaders(smsDeviceHeaders($uuid, $token))
        ->getJson('/api/sms-gateway/pending')
        ->assertForbidden()
        ->assertJsonPath('code', 'connection_blocked');

    expect($device->refresh()->last_heartbeat_at->lt(now()->subMinutes(30)))->toBeTrue();
});

test('legacy global connection block is retired and never refuses an allowed device login', function () {
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);
    $this->postJson('/api/admin/sms-gateway/devices', [
        'username' => 'sender1',
        'password' => 'device-password',
        'auto_allow' => true,
    ])->assertCreated();

    SmsGatewaySetting::current()->update(['connection_blocked' => true]);

    $uuid = '44444444-4444-4444-8444-444444444444';
    $this->withHeaders(smsDeviceHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/login', [
            'username' => 'sender1',
            'password' => 'device-password',
            'device_uuid' => $uuid,
        ])->assertOk()
        ->assertJsonPath('status', 'approved')
        ->assertJsonPath('settings.connection_blocked', false);

    expect(SmsGatewayDevice::query()->first()->device_uuid)->toBe($uuid);
});

test('deleting a device is permanent, frees its username and keeps history snapshot', function () {
    $uuid = '55555555-5555-4555-8555-555555555555';
    [$admin, $device, $token] = smsBoundDevice($this, $uuid, 'sender1');

    $sent = smsQueuedMessage([
        'gateway_device_id' => $device->id,
        'status' => 'sent',
        'sent_at' => now(),
    ]);
    $queued = smsQueuedMessage(['gateway_device_id' => $device->id]);

    Sanctum::actingAs($admin);
    $this->deleteJson("/api/admin/sms-gateway/devices/{$device->id}")->assertOk();

    // No tombstone: the row is gone entirely, so the unique
    // username/device_uuid are free again.
    expect(SmsGatewayDevice::query()->find($device->id))->toBeNull()
        ->and(SmsGatewayDevice::query()->where('username', 'sender1')->exists())->toBeFalse();

    // History survives with a name snapshot and a nulled FK; the
    // queued message returns to the shared queue unattributed.
    expect($sent->refresh()->gateway_device_id)->toBeNull()
        ->and($sent->gateway_device_name)->toBe('Samsung Galaxy A14')
        ->and($queued->refresh()->gateway_device_id)->toBeNull()
        ->and($queued->gateway_device_name)->toBeNull()
        ->and($queued->status)->toBe('queued');

    $this->getJson('/api/admin/sms-gateway/messages')
        ->assertOk()
        ->assertJsonPath('data.0.device_name', 'Samsung Galaxy A14');

    // The deleted account is simply gone: old credentials get the
    // vague invalid-credentials refusal, and its old token/UUID
    // must log in again (there is nothing to poll as).
    $this->withHeaders(smsDeviceHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/login', [
            'username' => 'sender1',
            'password' => 'device-password',
            'device_uuid' => $uuid,
        ])->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_credentials');

    $this->withHeaders(smsDeviceHeaders($uuid, $token))
        ->getJson('/api/sms-gateway/pending')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');

    // The admin can immediately re-create the same username and the
    // same phone can log in with the fresh account.
    Sanctum::actingAs($admin);
    $this->postJson('/api/admin/sms-gateway/devices', [
        'username' => 'sender1',
        'password' => 'new-device-password',
        'auto_allow' => true,
    ])->assertCreated()
        ->assertJsonPath('device.username', 'sender1');

    $this->withHeaders(smsDeviceHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/login', [
            'username' => 'sender1',
            'password' => 'new-device-password',
            'device_uuid' => $uuid,
            'name' => 'Samsung Galaxy A14',
        ])->assertOk()
        ->assertJsonPath('status', 'approved');
});

test('devices claim only unassigned or own messages and pre-assigned test goes to its device', function () {
    $uuidA = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $uuidB = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    [, , $tokenA] = smsBoundDevice($this, $uuidA, 'sender-a');
    [$admin, $deviceB, $tokenB] = smsBoundDevice($this, $uuidB, 'sender-b');

    $general = smsQueuedMessage(['body' => 'عامة']);

    Sanctum::actingAs($admin);
    // No automatic text: the admin must write the test message.
    $this->postJson("/api/admin/sms-gateway/devices/{$deviceB->id}/test", [
        'phone' => '777123456',
    ])->assertUnprocessable()->assertJsonValidationErrors('body');
    $this->postJson("/api/admin/sms-gateway/devices/{$deviceB->id}/test", [
        'phone' => '777123456',
        'body' => '   ',
    ])->assertUnprocessable()->assertJsonValidationErrors('body');

    $testId = $this->postJson("/api/admin/sms-gateway/devices/{$deviceB->id}/test", [
        'phone' => '777123456',
        'body' => 'نص كتبه المدير بنفسه',
    ])->assertCreated()->json('sms.id');

    expect(SmsMessage::query()->find($testId)->gateway_device_id)->toBe($deviceB->id)
        ->and(SmsMessage::query()->find($testId)->body)->toBe('نص كتبه المدير بنفسه');

    // Device A claims the shared message, never B's test message.
    $claimedByA = $this->withHeaders(smsDeviceHeaders($uuidA, $tokenA))
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->json('messages');

    expect(collect($claimedByA)->pluck('id')->all())->toBe([$general->id])
        ->and($general->refresh()->gateway_device_id)
        ->toBe(SmsGatewayDevice::query()->where('device_uuid', $uuidA)->first()->id)
        ->and(SmsMessage::query()->find($testId)->status)->toBe('queued');

    // Device B then claims its pre-assigned test message.
    $claimedByB = $this->withHeaders(smsDeviceHeaders($uuidB, $tokenB))
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->json('messages');

    expect(collect($claimedByB)->pluck('id')->all())->toBe([$testId]);
});

test('report by the wrong device is rejected and by the owner succeeds', function () {
    $uuidA = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1';
    $uuidB = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb1';
    [, , $tokenA] = smsBoundDevice($this, $uuidA, 'sender-a');
    [, $deviceB, $tokenB] = smsBoundDevice($this, $uuidB, 'sender-b');

    $message = smsQueuedMessage([
        'gateway_device_id' => $deviceB->id,
        'status' => 'sending',
        'attempts' => 1,
    ]);

    $this->withHeaders(smsDeviceHeaders($uuidA, $tokenA))
        ->postJson("/api/sms-gateway/{$message->id}/report", ['status' => 'sent', 'sim_slot' => 1])
        ->assertForbidden()
        ->assertJsonPath('code', 'device_mismatch');

    expect($message->refresh()->status)->toBe('sending');

    $this->withHeaders(smsDeviceHeaders($uuidB, $tokenB))
        ->postJson("/api/sms-gateway/{$message->id}/report", ['status' => 'sent', 'sim_slot' => 2])
        ->assertOk()
        ->assertJsonPath('status', 'sent');

    expect($message->refresh()->sim_slot_used)->toBe(2);
});

test('disabled device stops claiming while retired disabled global does not', function () {
    $uuid = '66666666-6666-4666-8666-666666666666';
    [, $device, $token] = smsBoundDevice($this, $uuid, 'sender1');
    $message = smsQueuedMessage();

    $device->update(['enabled' => false]);

    $this->withHeaders(smsDeviceHeaders($uuid, $token))
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->assertJsonPath('settings.enabled', false)
        ->assertJsonPath('messages', []);

    expect($message->refresh()->status)->toBe('queued');

    $device->update(['enabled' => true]);
    SmsGatewaySetting::current()->update(['enabled' => false]);

    // Per-device control is authoritative: the retired global
    // switch must not stop this allowed device.
    $this->withHeaders(smsDeviceHeaders($uuid, $token))
        ->getJson('/api/sms-gateway/config')
        ->assertOk()
        ->assertJsonPath('settings.enabled', true);
});

test('admin can list update and delete device accounts with counts', function () {
    $uuid = '77777777-7777-4777-8777-777777777777';
    [$admin, $device] = smsBoundDevice($this, $uuid, 'sanaa-sender');

    smsQueuedMessage(['gateway_device_id' => $device->id, 'status' => 'sent', 'sent_at' => now()]);
    smsQueuedMessage(['gateway_device_id' => $device->id, 'status' => 'failed', 'failed_at' => now()]);
    $queued = smsQueuedMessage(['gateway_device_id' => $device->id]);

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/admin/sms-gateway/devices')->assertForbidden();

    Sanctum::actingAs($admin);
    $this->getJson('/api/admin/sms-gateway/devices')
        ->assertOk()
        ->assertJsonPath('data.0.id', $device->id)
        ->assertJsonPath('data.0.username', 'sanaa-sender')
        ->assertJsonPath('data.0.name', 'Samsung Galaxy A14')
        ->assertJsonPath('data.0.status', 'approved')
        ->assertJsonPath('data.0.is_connected', true)
        ->assertJsonPath('data.0.sent_count', 1)
        ->assertJsonPath('data.0.failed_count', 1)
        ->assertJsonStructure(['data' => [[
            'id', 'device_uuid', 'username', 'has_password', 'name', 'enabled',
            'connection_blocked', 'auto_allow', 'bound', 'status',
            'preferred_sim_slot', 'lock_sim_selection', 'poll_interval_seconds',
            'send_delay_ms', 'available_sims', 'app_version', 'platform',
            'last_heartbeat_at', 'last_login_at', 'approved_at', 'approved_by',
            'is_connected', 'sent_count', 'failed_count',
        ]]]);

    $this->putJson("/api/admin/sms-gateway/devices/{$device->id}", [
        'enabled' => false,
        'preferred_sim_slot' => 2,
        'lock_sim_selection' => true,
        'poll_interval_seconds' => 10,
        'send_delay_ms' => 3000,
    ])->assertOk()
        ->assertJsonPath('device.name', 'Samsung Galaxy A14')
        ->assertJsonPath('device.enabled', false)
        ->assertJsonPath('device.preferred_sim_slot', 2)
        ->assertJsonPath('device.poll_interval_seconds', 10);

    // The log shows which device a message belongs to, and can be
    // filtered to this device alone.
    $this->getJson('/api/admin/sms-gateway/messages')
        ->assertOk()
        ->assertJsonPath('data.0.device_name', 'Samsung Galaxy A14');

    $this->getJson("/api/admin/sms-gateway/messages?gateway_device_id={$device->id}")
        ->assertOk()
        ->assertJsonCount(3, 'data');

    $this->deleteJson("/api/admin/sms-gateway/devices/{$device->id}")->assertOk();

    $this->getJson('/api/admin/sms-gateway/devices')
        ->assertOk()
        ->assertJsonPath('data', []);

    // Permanent delete: no tombstone row remains.
    expect(SmsGatewayDevice::query()->count())->toBe(0);

    // Queued message was released back to the shared queue, and
    // sent/failed history keeps the device name snapshot.
    expect($queued->refresh()->gateway_device_id)->toBeNull()
        ->and($queued->status)->toBe('queued');

    $this->getJson('/api/admin/sms-gateway/messages')
        ->assertOk()
        ->assertJsonPath('data.0.device_name', 'Samsung Galaxy A14')
        ->assertJsonPath('data.0.gateway_device_id', null);

    // Same username can be created again right away.
    $this->postJson('/api/admin/sms-gateway/devices', [
        'username' => 'sanaa-sender',
        'password' => 'device-password',
        'auto_allow' => true,
    ])->assertCreated()
        ->assertJsonPath('device.username', 'sanaa-sender');
});

test('legacy requests without device header or token are refused and take nothing', function () {
    $uuid = '88888888-8888-4888-8888-888888888888';
    [, $device] = smsBoundDevice($this, $uuid, 'sender1');

    $assigned = smsQueuedMessage(['gateway_device_id' => $device->id, 'body' => 'خاصة']);
    $general = smsQueuedMessage(['body' => 'عامة']);

    // The shared gateway key alone no longer connects: the old app
    // must update and log in with its device account.
    $this->withHeaders(smsDeviceHeaders())
        ->getJson('/api/sms-gateway/config')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');

    $this->withHeaders(smsDeviceHeaders())
        ->getJson('/api/sms-gateway/pending')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');

    $this->withHeaders(smsDeviceHeaders())
        ->postJson("/api/sms-gateway/{$general->id}/report", ['status' => 'sent'])
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');

    expect($general->refresh()->status)->toBe('queued')
        ->and($assigned->refresh()->status)->toBe('queued');
});

test('live revision changes when a device account appears or heartbeats', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $before = $this->getJson('/api/admin/sms-gateway/live')->assertOk()->json('revision');

    $device = SmsGatewayDevice::query()->create([
        'username' => 'new-sender',
        'last_heartbeat_at' => now()->subHour(),
    ]);

    $afterCreate = $this->getJson('/api/admin/sms-gateway/live')->assertOk()->json('revision');
    expect($afterCreate)->not->toBe($before);

    $device->update(['last_heartbeat_at' => now()]);

    $afterHeartbeat = $this->getJson('/api/admin/sms-gateway/live')->assertOk()->json('revision');
    expect($afterHeartbeat)->not->toBe($afterCreate);
});

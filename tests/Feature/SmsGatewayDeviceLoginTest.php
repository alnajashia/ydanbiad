<?php

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewayDevice;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.sms_gateway.key' => 'test-gateway-key']);
});

function smsLoginHeaders(?string $uuid = null, ?string $token = null): array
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
 * Admin creates a device account; returns [admin, device id].
 */
function smsCreateAccount($test, string $username = 'sender1', bool $autoAllow = false, array $extra = []): array
{
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);

    $deviceId = $test->postJson('/api/admin/sms-gateway/devices', array_merge([
        'username' => $username,
        'password' => 'device-password',
        'auto_allow' => $autoAllow,
    ], $extra))->assertCreated()->json('device.id');

    return [$admin, $deviceId];
}

function smsAccountLogin($test, string $uuid, string $username = 'sender1', string $password = 'device-password', array $extra = [])
{
    return $test->withHeaders(smsLoginHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/login', array_merge([
            'username' => $username,
            'password' => $password,
            'device_uuid' => $uuid,
            'name' => 'Samsung Galaxy A14',
            'available_sims' => [['slot' => 1, 'carrier' => 'Yemen Mobile']],
            'app_version' => '2.0.0',
            'platform' => 'android',
        ], $extra));
}

function smsLoginQueued(array $attributes = []): SmsMessage
{
    return SmsMessage::query()->create(array_merge([
        'recipient_phone' => '777123456',
        'body' => 'رسالة',
        'purpose' => 'gateway_test',
        'status' => 'queued',
        'attempts' => 0,
    ], $attributes));
}

test('admin creates a device account with empty model name and no password exposed', function () {
    [$admin, $deviceId] = smsCreateAccount($this, 'Sender.One', false, [
        'preferred_sim_slot' => 2,
        'poll_interval_seconds' => 9,
    ]);

    $device = SmsGatewayDevice::query()->find($deviceId);
    expect($device->username)->toBe('sender.one')
        ->and($device->name)->toBeNull()
        ->and($device->device_uuid)->toBeNull()
        ->and($device->password_hash)->not->toBe('device-password')
        ->and($device->approvalStatus())->toBe('not_logged_in');

    Sanctum::actingAs($admin);
    $response = $this->getJson('/api/admin/sms-gateway/devices')
        ->assertOk()
        ->assertJsonPath('data.0.username', 'sender.one')
        ->assertJsonPath('data.0.name', null)
        ->assertJsonPath('data.0.has_password', true)
        ->assertJsonPath('data.0.auto_allow', false)
        ->assertJsonPath('data.0.status', 'not_logged_in')
        ->assertJsonPath('data.0.bound', false)
        ->assertJsonPath('data.0.preferred_sim_slot', 2)
        ->assertJsonPath('data.0.poll_interval_seconds', 9)
        ->assertJsonStructure(['data' => [[
            'username', 'has_password', 'name', 'auto_allow', 'status',
            'bound', 'last_login_at', 'last_heartbeat_at', 'sent_count', 'failed_count',
        ]]]);

    // Neither the password nor its hash ever leaves the server.
    expect($response->getContent())->not->toContain('device-password')
        ->and($response->getContent())->not->toContain($device->password_hash)
        ->and($response->json('data.0'))->not->toHaveKeys(['password', 'password_hash', 'device_token_hash']);

    // Duplicate username and short password are rejected; non-admin cannot create.
    $this->postJson('/api/admin/sms-gateway/devices', [
        'username' => 'sender.one',
        'password' => 'another-password',
    ])->assertUnprocessable();

    Sanctum::actingAs(User::factory()->employee()->create());
    $this->postJson('/api/admin/sms-gateway/devices', [
        'username' => 'sender2',
        'password' => 'device-password',
    ])->assertForbidden();
});

test('wrong password and unknown username get the same vague 401', function () {
    smsCreateAccount($this);
    $uuid = '11111111-2222-4333-8444-555555555501';

    $wrong = smsAccountLogin($this, $uuid, 'sender1', 'wrong-password')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_credentials');

    $unknown = smsAccountLogin($this, $uuid, 'nobody', 'device-password')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_credentials');

    expect($wrong->json('message'))->toBe($unknown->json('message'))
        ->and(SmsGatewayDevice::query()->first()->device_uuid)->toBeNull();
});

test('auto allow login binds the phone, stores the real model and may send at once', function () {
    smsCreateAccount($this, 'sender1', true);
    $uuid = '11111111-2222-4333-8444-555555555502';
    $message = smsLoginQueued();

    $response = smsAccountLogin($this, $uuid)
        ->assertOk()
        ->assertJsonPath('status', 'approved')
        ->assertJsonPath('settings.enabled', true)
        ->assertJsonPath('device.name', 'Samsung Galaxy A14')
        ->assertJsonPath('device.bound', true);

    $token = $response->json('device_token');
    $device = SmsGatewayDevice::query()->first();
    expect($device->device_uuid)->toBe($uuid)
        ->and($device->name)->toBe('Samsung Galaxy A14')
        ->and($device->last_login_at)->not->toBeNull()
        ->and($device->approved_at)->not->toBeNull()
        ->and($device->device_token_hash)->toBe(hash('sha256', $token));

    $claimed = $this->withHeaders(smsLoginHeaders($uuid, $token))
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->json('messages');

    expect(collect($claimed)->pluck('id')->all())->toBe([$message->id]);
});

test('without auto allow login stays pending until the admin approves', function () {
    [$admin, $deviceId] = smsCreateAccount($this, 'sender1', false);
    $uuid = '11111111-2222-4333-8444-555555555503';
    $message = smsLoginQueued();

    $token = smsAccountLogin($this, $uuid)
        ->assertOk()
        ->assertJsonPath('status', 'pending_approval')
        ->assertJsonPath('settings.enabled', false)
        ->assertJsonPath('device.name', 'Samsung Galaxy A14')
        ->json('device_token');

    $this->withHeaders(smsLoginHeaders($uuid, $token))
        ->getJson('/api/sms-gateway/pending')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_pending_approval');
    expect($message->refresh()->status)->toBe('queued');

    // Test SMS to a not-yet-allowed device is refused.
    Sanctum::actingAs($admin);
    $this->postJson("/api/admin/sms-gateway/devices/{$deviceId}/test", ['phone' => '777123456'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'device_pending_approval');

    // Non-admin cannot approve; admin approval lets it claim.
    Sanctum::actingAs(User::factory()->employee()->create());
    $this->postJson("/api/admin/sms-gateway/devices/{$deviceId}/approve")->assertForbidden();

    Sanctum::actingAs($admin);
    $this->postJson("/api/admin/sms-gateway/devices/{$deviceId}/approve")
        ->assertOk()
        ->assertJsonPath('device.status', 'approved')
        ->assertJsonPath('device.approved_by', $admin->id);

    $claimed = $this->withHeaders(smsLoginHeaders($uuid, $token))
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->assertJsonPath('settings.enabled', true)
        ->json('messages');

    expect(collect($claimed)->pluck('id')->all())->toBe([$message->id]);
});

test('switching auto allow on for a pending logged in device approves it', function () {
    [$admin, $deviceId] = smsCreateAccount($this, 'sender1', false);
    $uuid = '11111111-2222-4333-8444-555555555504';
    $token = smsAccountLogin($this, $uuid)->assertOk()->json('device_token');

    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/sms-gateway/devices/{$deviceId}", ['auto_allow' => true])
        ->assertOk()
        ->assertJsonPath('device.status', 'approved')
        ->assertJsonPath('device.auto_allow', true);

    $this->withHeaders(smsLoginHeaders($uuid, $token))
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->assertJsonPath('settings.enabled', true);
});

test('a different phone cannot log in to a bound account until binding is reset', function () {
    [$admin, $deviceId] = smsCreateAccount($this, 'sender1', true);
    $uuidA = '11111111-2222-4333-8444-555555555505';
    $uuidB = '11111111-2222-4333-8444-555555555506';

    smsAccountLogin($this, $uuidA)->assertOk();

    smsAccountLogin($this, $uuidB)
        ->assertForbidden()
        ->assertJsonPath('code', 'device_mismatch');

    // Admin resets the binding for the replacement phone.
    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/sms-gateway/devices/{$deviceId}", ['reset_binding' => true])
        ->assertOk()
        ->assertJsonPath('device.bound', false)
        ->assertJsonPath('device.name', null)
        ->assertJsonPath('device.status', 'not_logged_in');

    smsAccountLogin($this, $uuidB, 'sender1', 'device-password', ['name' => 'Xiaomi Redmi 12'])
        ->assertOk()
        ->assertJsonPath('status', 'approved')
        ->assertJsonPath('device.name', 'Xiaomi Redmi 12');
});

test('password reset changes the login password and username can be edited', function () {
    [$admin, $deviceId] = smsCreateAccount($this, 'sender1', true);
    $uuid = '11111111-2222-4333-8444-555555555507';

    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/sms-gateway/devices/{$deviceId}", [
        'username' => 'branch.sender',
        'password' => 'new-device-password',
    ])->assertOk()
        ->assertJsonPath('device.username', 'branch.sender')
        ->assertJsonPath('device.has_password', true);

    smsAccountLogin($this, $uuid, 'sender1', 'device-password')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_credentials');

    smsAccountLogin($this, $uuid, 'branch.sender', 'device-password')
        ->assertUnauthorized();

    smsAccountLogin($this, $uuid, 'branch.sender', 'new-device-password')
        ->assertOk()
        ->assertJsonPath('status', 'approved');
});

test('revoke blocks sending until the admin allows the device again', function () {
    [$admin, $deviceId] = smsCreateAccount($this, 'sender1', true);
    $uuid = '11111111-2222-4333-8444-555555555508';
    $token = smsAccountLogin($this, $uuid)->assertOk()->json('device_token');

    Sanctum::actingAs(User::factory()->employee()->create());
    $this->postJson("/api/admin/sms-gateway/devices/{$deviceId}/revoke")->assertForbidden();

    Sanctum::actingAs($admin);
    $this->postJson("/api/admin/sms-gateway/devices/{$deviceId}/revoke")
        ->assertOk()
        ->assertJsonPath('device.status', 'pending_approval')
        ->assertJsonPath('device.auto_allow', false)
        ->assertJsonPath('device.approved_at', null);

    // Old token is dead, and even a fresh login stays pending.
    $this->withHeaders(smsLoginHeaders($uuid, $token))
        ->getJson('/api/sms-gateway/pending')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');

    smsAccountLogin($this, $uuid)
        ->assertOk()
        ->assertJsonPath('status', 'pending_approval')
        ->assertJsonPath('settings.enabled', false);
});

test('blocked device cannot log in, and a permanently deleted account is gone', function () {
    [$admin, $deviceId] = smsCreateAccount($this, 'sender1', true);
    $uuid = '11111111-2222-4333-8444-555555555509';
    smsAccountLogin($this, $uuid)->assertOk();

    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/sms-gateway/devices/{$deviceId}", ['connection_blocked' => true])
        ->assertOk()
        ->assertJsonPath('device.status', 'blocked');

    smsAccountLogin($this, $uuid)
        ->assertForbidden()
        ->assertJsonPath('code', 'connection_blocked');

    Sanctum::actingAs($admin);
    $this->deleteJson("/api/admin/sms-gateway/devices/{$deviceId}")->assertOk();

    // Permanent delete: the account no longer exists, so even the
    // correct old credentials get the vague refusal — and the
    // username is free for a fresh account.
    expect(SmsGatewayDevice::query()->find($deviceId))->toBeNull();

    smsAccountLogin($this, $uuid)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_credentials');

    Sanctum::actingAs($admin);
    $this->postJson('/api/admin/sms-gateway/devices', [
        'username' => 'sender1',
        'password' => 'device-password',
        'auto_allow' => true,
    ])->assertCreated();
});

test('register and legacy requests never create or enable a device', function () {
    $uuid = '11111111-2222-4333-8444-555555555510';
    $message = smsLoginQueued();

    // Unknown phone registering: refused, nothing auto-created.
    $this->withHeaders(smsLoginHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/register', ['device_uuid' => $uuid, 'name' => 'هاتف'])
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');
    expect(SmsGatewayDevice::query()->count())->toBe(0);

    // Legacy no-header requests are refused everywhere.
    $this->withHeaders(smsLoginHeaders())
        ->getJson('/api/sms-gateway/config')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');
    $this->withHeaders(smsLoginHeaders())
        ->getJson('/api/sms-gateway/pending')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');
    $this->withHeaders(smsLoginHeaders())
        ->postJson("/api/sms-gateway/{$message->id}/report", ['status' => 'sent'])
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');

    expect($message->refresh()->status)->toBe('queued');
});

test('bad or missing device token is refused after approval', function () {
    smsCreateAccount($this, 'sender1', true);
    $uuid = '11111111-2222-4333-8444-555555555511';
    smsAccountLogin($this, $uuid)->assertOk();

    $this->withHeaders(smsLoginHeaders($uuid, 'wrong-token'))
        ->getJson('/api/sms-gateway/pending')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');

    $this->withHeaders(smsLoginHeaders($uuid))
        ->getJson('/api/sms-gateway/config')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required');
});

test('admin message log can be filtered by device', function () {
    [$admin, $deviceId] = smsCreateAccount($this, 'sender1', true);
    [, $otherId] = smsCreateAccount($this, 'sender2', true);

    smsLoginQueued(['gateway_device_id' => $deviceId, 'body' => 'من الجهاز الأول']);
    smsLoginQueued(['gateway_device_id' => $otherId, 'body' => 'من الجهاز الثاني']);
    smsLoginQueued(['body' => 'عامة']);

    Sanctum::actingAs($admin);
    $rows = $this->getJson("/api/admin/sms-gateway/messages?gateway_device_id={$deviceId}")
        ->assertOk()
        ->json('data');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['body'])->toBe('من الجهاز الأول')
        ->and($rows[0]['gateway_device_id'])->toBe($deviceId)
        ->and($rows[0])->toHaveKey('device_name');

    $this->getJson('/api/admin/sms-gateway/messages')
        ->assertOk()
        ->assertJsonCount(3, 'data');
});

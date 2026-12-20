<?php

use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewayDevice;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewaySetting;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.sms_gateway.key' => 'test-gateway-key']);
});

function smsBlockHeaders(?string $uuid = null, ?string $token = null): array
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

function smsBlockCreateDevice(array $attributes = []): SmsGatewayDevice
{
    return SmsGatewayDevice::query()->create(array_merge([
        'username' => 'hassan',
        'password_hash' => Hash::make('device-password'),
        'auto_allow' => true,
        'enabled' => true,
        'connection_blocked' => false,
        'poll_interval_seconds' => 5,
        'send_delay_ms' => 1500,
    ], $attributes));
}

test('legacy global block never stops an allowed device from logging in and sending', function () {
    // The exact production failure: the retired global switches were
    // left armed after their admin UI was deleted, while this device
    // account itself is auto-allow + sending on + not blocked.
    SmsGatewaySetting::current()->update([
        'connection_blocked' => true,
        'enabled' => false,
    ]);
    $device = smsBlockCreateDevice();
    $uuid = '11111111-2222-4333-8444-555555555601';

    $login = $this->withHeaders(smsBlockHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/login', [
            'username' => 'hassan',
            'password' => 'device-password',
            'device_uuid' => $uuid,
            'name' => 'Samsung Galaxy A14',
            'available_sims' => [['slot' => 1, 'carrier' => 'Yemen Mobile']],
            'app_version' => '2.0.0',
            'platform' => 'android',
        ])
        ->assertOk()
        ->assertJsonPath('status', 'approved')
        ->assertJsonPath('settings.enabled', true)
        ->assertJsonPath('settings.connection_blocked', false)
        ->assertJsonPath('device.connection_blocked', false);

    $token = $login->json('device_token');
    expect($token)->not->toBeEmpty();

    $this->withHeaders(smsBlockHeaders($uuid, $token))
        ->getJson('/api/sms-gateway/config')
        ->assertOk()
        ->assertJsonPath('status', 'approved')
        ->assertJsonPath('config.enabled', true)
        ->assertJsonPath('config.connection_blocked', false);

    $this->withHeaders(smsBlockHeaders($uuid, $token))
        ->getJson('/api/sms-gateway/pending')
        ->assertOk()
        ->assertJsonPath('config.enabled', true);

    expect($device->refresh()->approvalStatus())->toBe('approved');
});

test('legacy global block does not mask the distinct login-required state', function () {
    SmsGatewaySetting::current()->update(['connection_blocked' => true]);

    // No device login yet: the app must hear "log in first", never
    // "the admin stopped this device".
    $this->withHeaders(smsBlockHeaders())
        ->getJson('/api/sms-gateway/config')
        ->assertForbidden()
        ->assertJsonPath('code', 'device_login_required')
        ->assertJsonPath('status', 'login_required');
});

test('per-device block still stops only that device with its own message', function () {
    smsBlockCreateDevice(['connection_blocked' => true]);
    $uuid = '11111111-2222-4333-8444-555555555602';

    $this->withHeaders(smsBlockHeaders($uuid))
        ->postJson('/api/sms-gateway/devices/login', [
            'username' => 'hassan',
            'password' => 'device-password',
            'device_uuid' => $uuid,
            'name' => 'Samsung Galaxy A14',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'connection_blocked')
        ->assertJsonPath('status', 'blocked')
        ->assertJsonPath('message', 'أوقف مدير النظام الاتصال بهذا الجهاز تحديداً. لن يتصل هذا الجهاز ولن يرسل حتى يسمح له مدير النظام من إدارة الأجهزة.');
});

test('admin cannot re-arm the retired global block through settings', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->patchJson('/api/admin/sms-gateway/settings', [
        'connection_blocked' => true,
        'enabled' => false,
    ])
        ->assertOk()
        ->assertJsonPath('settings.connection_blocked', false)
        ->assertJsonPath('settings.enabled', true);

    $setting = SmsGatewaySetting::current();
    expect($setting->connection_blocked)->toBeFalse()
        ->and($setting->enabled)->toBeTrue();
});

test('non admin cannot change sms gateway settings', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->patchJson('/api/admin/sms-gateway/settings', ['connection_blocked' => true])
        ->assertForbidden();
    expect(SmsGatewaySetting::current()->connection_blocked)->toBeFalse();
});

test('wrong gateway key is a distinct state, never admin-blocked or login-required', function () {
    $this->withHeaders(['X-SMS-GATEWAY-KEY' => 'wrong-key'])
        ->getJson('/api/sms-gateway/config')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_gateway_key');

    config(['services.sms_gateway.key' => '']);
    $this->withHeaders(['X-SMS-GATEWAY-KEY' => 'anything'])
        ->getJson('/api/sms-gateway/config')
        ->assertStatus(503)
        ->assertJsonPath('code', 'gateway_key_not_configured');
});

<?php

use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewaySetting;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.sms_gateway.key' => 'test-gateway-key']);
});

test('admin total stop blocks every sms app endpoint and heartbeat', function () {
    $setting = SmsGatewaySetting::current();
    $setting->update(['last_heartbeat_at' => now()->subHour()]);

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->patchJson('/api/admin/sms-gateway/settings', ['connection_blocked' => true])
        ->assertOk()
        ->assertJsonPath('settings.connection_blocked', true)
        ->assertJsonPath('settings.online', false);

    $headers = ['X-SMS-GATEWAY-KEY' => 'test-gateway-key'];
    $this->withHeaders($headers)->getJson('/api/sms-gateway/config')
        ->assertForbidden()->assertJsonPath('code', 'connection_blocked');
    $this->withHeaders($headers)->getJson('/api/sms-gateway/pending')
        ->assertForbidden()->assertJsonPath('code', 'connection_blocked');
    $this->withHeaders($headers)->postJson('/api/sms-gateway/1/report', ['status' => 'sent'])
        ->assertForbidden()->assertJsonPath('code', 'connection_blocked');

    expect($setting->refresh()->last_heartbeat_at->lt(now()->subMinutes(30)))->toBeTrue();
});

test('admin can allow the sms app to connect again', function () {
    SmsGatewaySetting::current()->update(['connection_blocked' => true]);

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->patchJson('/api/admin/sms-gateway/settings', ['connection_blocked' => false])
        ->assertOk()->assertJsonPath('settings.connection_blocked', false);

    // The total stop is lifted (no longer connection_blocked); a
    // legacy request without device login is now refused with
    // device_login_required instead.
    $this->withHeaders(['X-SMS-GATEWAY-KEY' => 'test-gateway-key'])
        ->getJson('/api/sms-gateway/config')
        ->assertForbidden()->assertJsonPath('code', 'device_login_required');
});

test('non admin cannot block the sms app connection', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->patchJson('/api/admin/sms-gateway/settings', ['connection_blocked' => true])
        ->assertForbidden();
    expect(SmsGatewaySetting::current()->connection_blocked)->toBeFalse();
});

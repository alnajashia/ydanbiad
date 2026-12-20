<?php

use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewayDevice;
use App\Features\Users\Infrastructure\Persistence\Models\PasswordResetCode;
use App\Features\Users\Infrastructure\Persistence\Models\PhoneVerification;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** The one 429 contract every auth endpoint must return. */
function assertAuthTooManyAttempts($response, int $maxWindowSeconds): void
{
    $response->assertStatus(429)
        ->assertJsonPath('code', 'too_many_attempts');

    $retryAfter = $response->json('retry_after_seconds');
    expect($retryAfter)->toBeInt()
        ->and($retryAfter)->toBeGreaterThan(0)
        ->and($retryAfter)->toBeLessThanOrEqualTo($maxWindowSeconds)
        ->and($response->headers->get('Retry-After'))->toBe((string) $retryAfter)
        ->and($response->json('message'))->toContain((string) $retryAfter)
        ->and($response->json('message'))->toContain('ثانية');
}

test('login blocks only the failing phone, with the exact wait, and others on the same network still log in', function () {
    User::factory()->create(['phone' => '777123456']);
    User::factory()->create(['phone' => '777999888']);

    // Validation errors never count, however many.
    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/login', ['phone' => '777123456'])->assertUnprocessable();
    }

    // Five wrong passwords (mixed phone formats — one normalized
    // bucket) are plain credential errors…
    foreach (['777123456', '+967777123456', '0777123456', '967777123456', '777123456'] as $phone) {
        $this->postJson('/api/login', ['phone' => $phone, 'password' => 'wrong-password'])
            ->assertUnprocessable();
    }

    // …then even the correct password waits, told exactly how long.
    assertAuthTooManyAttempts(
        $this->postJson('/api/login', ['phone' => '777123456', 'password' => 'password']),
        600,
    );

    // A different phone from the same IP is unaffected.
    $this->postJson('/api/login', ['phone' => '777999888', 'password' => 'password'])
        ->assertOk();
});

test('a successful login clears the phone failure bucket', function () {
    User::factory()->create(['phone' => '777123456']);

    for ($round = 0; $round < 2; $round++) {
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', ['phone' => '777123456', 'password' => 'wrong-password'])
                ->assertUnprocessable();
        }
        $this->postJson('/api/login', ['phone' => '777123456', 'password' => 'password'])
            ->assertOk();
    }
});

test('otp verify blocks only that phone after five wrong codes; malformed codes never count', function () {
    foreach (['777123456', '777999888'] as $phone) {
        PhoneVerification::factory()->create([
            'phone' => $phone,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(15),
            'last_sent_at' => now()->subMinutes(20),
            'attempts' => 0,
        ]);
    }

    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/auth/phone/verify', ['phone' => '777123456', 'code' => '123'])
            ->assertUnprocessable();
    }

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/auth/phone/verify', ['phone' => '777123456', 'code' => '000000'])
            ->assertUnprocessable();
    }

    assertAuthTooManyAttempts(
        $this->postJson('/api/auth/phone/verify', ['phone' => '777123456', 'code' => '123456']),
        600,
    );

    $this->postJson('/api/auth/phone/verify', ['phone' => '777999888', 'code' => '123456'])
        ->assertOk();
});

test('otp send allows five codes per phone per hour, then tells the exact wait', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/auth/phone/send-code', ['phone' => '777123456'])->assertOk();
        // Step past the 60-second resend interval for the next code.
        PhoneVerification::query()->where('phone', '777123456')
            ->update(['last_sent_at' => now()->subSeconds(61)]);
    }

    assertAuthTooManyAttempts(
        $this->postJson('/api/auth/phone/send-code', ['phone' => '777123456']),
        3600,
    );

    // Another phone on the same network can still request a code.
    $this->postJson('/api/auth/phone/send-code', ['phone' => '777999888'])->assertOk();
});

test('forgot password is capped per phone without revealing whether it is registered', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/auth/forgot-password', ['phone' => '777123456'])->assertOk();
    }

    assertAuthTooManyAttempts(
        $this->postJson('/api/auth/forgot-password', ['phone' => '+967777123456']),
        3600,
    );

    $this->postJson('/api/auth/forgot-password', ['phone' => '777999888'])->assertOk();
});

test('reset password blocks only that phone after five wrong codes; form errors never count', function () {
    $user = User::factory()->create(['phone' => '777123456']);
    PasswordResetCode::query()->create([
        'user_id' => $user->id,
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(15),
        'attempts' => 0,
    ]);

    // Mismatched new password is a form error — never counted.
    for ($i = 0; $i < 8; $i++) {
        $this->postJson('/api/auth/reset-password', [
            'phone' => '777123456',
            'code' => '000000',
            'new_password' => 'newpassword123',
            'new_password_confirmation' => 'different123',
        ])->assertUnprocessable();
    }

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/auth/reset-password', [
            'phone' => '777123456',
            'code' => '000000',
            'new_password' => 'newpassword123',
            'new_password_confirmation' => 'newpassword123',
        ])->assertUnprocessable();
    }

    assertAuthTooManyAttempts(
        $this->postJson('/api/auth/reset-password', [
            'phone' => '777123456',
            'code' => '123456',
            'new_password' => 'newpassword123',
            'new_password_confirmation' => 'newpassword123',
        ]),
        600,
    );
});

test('sms device login blocks only the failing username', function () {
    config(['services.sms_gateway.key' => 'test-gateway-key']);
    foreach (['sender1', 'sender2'] as $username) {
        SmsGatewayDevice::query()->create([
            'username' => $username,
            'password_hash' => Hash::make('device-password'),
            'auto_allow' => true,
        ]);
    }
    $headers = ['X-SMS-GATEWAY-KEY' => 'test-gateway-key'];
    $login = fn (string $username, string $password, string $uuid) => $this->withHeaders($headers)
        ->postJson('/api/sms-gateway/devices/login', [
            'username' => $username,
            'password' => $password,
            'device_uuid' => $uuid,
        ]);

    // Validation errors never count.
    for ($i = 0; $i < 8; $i++) {
        $this->withHeaders($headers)->postJson('/api/sms-gateway/devices/login', [
            'username' => 'sender1',
        ])->assertUnprocessable();
    }

    for ($i = 0; $i < 5; $i++) {
        $login('Sender1', 'wrong-password', 'uuid-1')->assertUnauthorized();
    }

    assertAuthTooManyAttempts($login('sender1', 'device-password', 'uuid-1'), 600);

    // The other device account on the same network still logs in.
    $login('sender2', 'device-password', 'uuid-2')->assertOk();
});

test('refresh failures are limited per token, not per shared network', function () {
    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/auth/refresh', ['refresh_token' => 'not-a-real-token'])
            ->assertUnprocessable();
    }

    assertAuthTooManyAttempts(
        $this->postJson('/api/auth/refresh', ['refresh_token' => 'not-a-real-token']),
        600,
    );

    // A different token is judged on its own, not blocked by the IP.
    $this->postJson('/api/auth/refresh', ['refresh_token' => 'another-token'])
        ->assertUnprocessable();
});

test('change password blocks only that phone after five wrong current passwords', function () {
    $user = User::factory()->create(['phone' => '777123456']);
    Sanctum::actingAs($user);

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/me/password', [
            'current_password' => 'wrong-password',
            'new_password' => 'newpassword123',
            'new_password_confirmation' => 'newpassword123',
        ])->assertUnprocessable();
    }

    assertAuthTooManyAttempts(
        $this->postJson('/api/me/password', [
            'current_password' => 'password',
            'new_password' => 'newpassword123',
            'new_password_confirmation' => 'newpassword123',
        ]),
        600,
    );
});

test('customer otp verify shares the per-phone limit', function () {
    $user = User::factory()->create(['phone' => '777123456']);
    PhoneVerification::factory()->create([
        'phone' => '777123456',
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(15),
        'last_sent_at' => now()->subMinutes(20),
        'attempts' => 0,
    ]);
    Sanctum::actingAs($user);

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/customer/phone/verify-otp', ['code' => '000000'])
            ->assertUnprocessable();
    }

    assertAuthTooManyAttempts(
        $this->postJson('/api/customer/phone/verify-otp', ['code' => '123456']),
        600,
    );
});

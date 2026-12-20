<?php

use App\Features\Users\Infrastructure\Persistence\Models\PhoneVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    RateLimiter::clear('auth:register:ip:'.hash('sha256', '127.0.0.1'));
});

/** A valid registration payload with a directly-seeded verified phone. */
function rateLimitPayload(string $phone, string $identityNumber): array
{
    PhoneVerification::query()->updateOrCreate(['phone' => $phone], [
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(15),
        'last_sent_at' => now()->subMinutes(20),
        'attempts' => 0,
        'verified_at' => now(),
        'verification_token_hash' => Hash::make('verified-token'),
        'token_expires_at' => now()->addMinutes(15),
    ]);

    return [
        'full_name' => 'Rate Limit Test',
        'phone' => $phone,
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'gender' => 'male',
        'identity_type' => 'national_id',
        'identity_number' => $identityNumber,
        'identity_front_image' => UploadedFile::fake()->image('front.jpg'),
        'identity_back_image' => UploadedFile::fake()->image('back.jpg'),
        'identity_expiry_date' => '2030-01-01',
        'phone_verification_token' => 'verified-token',
    ];
}

test('validation failures never burn registration attempts', function () {
    Storage::fake('public');

    // Far more than the old 10-per-minute per-IP bucket, all invalid:
    // every answer must stay a plain 422 the user can fix, never 429.
    for ($i = 0; $i < 15; $i++) {
        $this->postJson('/api/register', ['phone' => '777123456'])
            ->assertUnprocessable();
    }

    // And a correct submission right after still succeeds.
    $this->post('/api/register', rateLimitPayload('777123456', '1234567890'))
        ->assertCreated();
});

test('different phones on one shared network do not block each other', function () {
    Storage::fake('public');

    // 12 registrations from the same IP (carrier NAT / shared Wi-Fi)
    // with different phones: the old per-IP throttle rejected #11.
    for ($i = 0; $i < 12; $i++) {
        $phone = '7770000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        $this->post('/api/register', rateLimitPayload($phone, '20000000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)))
            ->assertCreated();
    }
});

test('repeated valid attempts for one phone are limited with an exact wait', function () {
    Storage::fake('public');

    // First registration succeeds; the same phone can never validate
    // again (duplicate), so exhaust the phone bucket directly through
    // the limiter the controller uses, then prove the response shape.
    $limiter = app(\App\Features\Users\Application\Services\RegistrationRateLimiter::class);
    for ($i = 0; $i < 5; $i++) {
        expect($limiter->checkRegister('777123456', '127.0.0.1'))->toBeNull();
    }

    $response = $limiter->checkRegister('777123456', '127.0.0.1');
    expect($response)->not->toBeNull()
        ->and($response->getStatusCode())->toBe(429);

    $body = json_decode($response->getContent(), true);
    expect($body['code'])->toBe('too_many_attempts')
        ->and($body['retry_after_seconds'])->toBeGreaterThan(0)
        ->and($body['retry_after_seconds'])->toBeLessThanOrEqualTo(600)
        ->and($response->headers->get('Retry-After'))->toBe((string) $body['retry_after_seconds'])
        ->and($body['message'])->toContain((string) $body['retry_after_seconds']);

    // A different phone on the same network is unaffected.
    expect($limiter->checkRegister('777999888', '127.0.0.1'))->toBeNull();

    // The same phone cannot escape its limit by switching networks:
    // the bucket is the phone number only.
    $fromElsewhere = $limiter->checkRegister('777123456', '10.0.0.9');
    expect($fromElsewhere)->not->toBeNull()
        ->and($fromElsewhere->getStatusCode())->toBe(429);
});

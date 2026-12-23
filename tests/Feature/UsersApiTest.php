<?php

use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Database\Seeders\YemenDistrictsSeeder;
use Database\Seeders\YemenGovernoratesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function registerPayload(array $overrides = []): array
{
    $payload = array_merge([
        'full_name' => 'Ahmed Test',
        'phone' => '777123456',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'gender' => 'male',
        'identity_type' => 'national_id',
        'identity_number' => '1234567890',
        'identity_front_image' => UploadedFile::fake()->image('front.jpg'),
        'identity_back_image' => UploadedFile::fake()->image('back.jpg'),
        'identity_expiry_date' => '2030-01-01',
    ], $overrides);

    // Registration requires a verified phone: run the phone flow unless
    // the caller supplied (or explicitly removed) the token.
    if (! array_key_exists('phone_verification_token', $overrides)) {
        $payload['phone_verification_token'] = verifiedPhoneToken($payload['phone']);
    }

    return $payload;
}

test('a user can register with a phone number and waits for activation', function () {
    Storage::fake('public');

    $response = $this->post('/api/register', registerPayload());

    $response->assertCreated()
        ->assertJsonPath('user.phone', '777123456')
        ->assertJsonPath('user.status', 'suspended')
        ->assertJsonPath('user.identity_type', 'national_id')
        ->assertJsonStructure(['user' => ['id', 'full_name', 'phone'], 'message'])
        ->assertJsonMissing(['token']);

    $this->assertDatabaseHas('users', ['phone' => '777123456', 'status' => 'suspended']);
});

test('registration rejects a duplicate phone number', function () {
    Storage::fake('public');
    User::factory()->create(['phone' => '777123456']);

    $this->post('/api/register', registerPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('phone');
});

test('registration rejects an unsupported identity type', function () {
    Storage::fake('public');

    $this->post('/api/register', registerPayload(['identity_type' => 'driving_license']))
        ->assertUnprocessable()->assertJsonValidationErrors('identity_type');
});

test('registration cannot grant an admin role or an active status', function () {
    Storage::fake('public');

    $this->post('/api/register', registerPayload(['role' => 'admin', 'status' => 'active']))
        ->assertCreated();

    $this->assertDatabaseHas('users', ['phone' => '777123456', 'role' => 'customer', 'status' => 'suspended']);
});

test('a user can login with phone and password', function () {
    User::factory()->create(['phone' => '777123456']);

    $this->postJson('/api/login', [
        'phone' => '777123456',
        'password' => 'password',
    ])->assertOk()->assertJsonStructure(['user', 'access_token', 'refresh_token', 'token_type', 'expires_in']);
});

test('login fails with a wrong password', function () {
    User::factory()->create(['phone' => '777123456']);

    $this->postJson('/api/login', [
        'phone' => '777123456',
        'password' => 'wrong-password',
    ])->assertUnprocessable();
});

test('login fails for a suspended account', function () {
    User::factory()->suspended()->create(['phone' => '777123456']);

    $this->postJson('/api/login', [
        'phone' => '777123456',
        'password' => 'password',
    ])->assertUnprocessable()->assertJsonValidationErrors('phone')
        ->assertJsonPath('errors.phone.0', 'حسابك موقوف. تواصل مع الإدارة.');
});

test('users endpoints require authentication', function () {
    $this->getJson('/api/users')->assertUnauthorized();
    $this->getJson('/api/customers')->assertUnauthorized();
    $this->getJson('/api/me')->assertUnauthorized();
});

test('a non-admin user cannot manage users', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/users')->assertForbidden();
});

test('an authenticated admin can manage users and customers', function () {
    Storage::fake('public');
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->seed(YemenGovernoratesSeeder::class);
    $this->seed(YemenDistrictsSeeder::class);

    $sanaa = City::query()->where('code', 'sanaa')->firstOrFail();
    $hamdan = District::query()->where('code', 'hamdan')->where('city_id', $sanaa->id)->firstOrFail();

    $created = $this->post('/api/users', [
        'full_name' => 'Managed User',
        'phone' => '777999888',
        'password' => 'password123',
        'gender' => 'male',
        'identity_type' => 'national_id',
        'identity_number' => '9876543210',
        'identity_front_image' => UploadedFile::fake()->image('front.jpg'),
        'identity_back_image' => UploadedFile::fake()->image('back.jpg'),
        'identity_expiry_date' => '2030-01-01',
        'role' => 'customer',
    ])->assertCreated()->json('user');

    $this->getJson('/api/users')->assertOk();
    $this->getJson("/api/users/{$created['id']}")->assertOk()
        ->assertJsonPath('user.phone', '777999888');

    // Ahmed (2026-12-23): a system admin must not edit a
    // customer's personal data (privacy) — creation above stays
    // allowed, editing the name is refused.
    $this->putJson("/api/users/{$created['id']}", [
        'full_name' => 'Updated Name',
    ])->assertForbidden();

    $customer = $this->postJson('/api/customers', [
        'user_id' => $created['id'],
        'city_id' => $sanaa->id,
        'district_id' => $hamdan->id,
        'latitude' => 15.3694,
        'longitude' => 44.1910,
    ])->assertCreated()->json('customer');

    $this->getJson("/api/customers/{$customer['id']}")->assertOk()
        ->assertJsonPath('customer.city_id', $sanaa->id)
        ->assertJsonPath('customer.city_code', 'sanaa');

    $this->deleteJson("/api/customers/{$customer['id']}")->assertOk();
    $this->deleteJson("/api/users/{$created['id']}")->assertOk();

    // DB-003: users/customers are soft-deleted, not hard-deleted.
    $this->assertSoftDeleted('users', ['id' => $created['id']]);
    $this->assertSoftDeleted('customers', ['id' => $customer['id']]);
});

test('a customer profile is unique per user', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $customer = Customer::factory()->create();

    $this->postJson('/api/customers', [
        'user_id' => $customer->user_id,
    ])->assertUnprocessable()->assertJsonValidationErrors('user_id');
});

test('an admin can activate a suspended user so they can log in', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $user = User::factory()->suspended()->create(['phone' => '777111222']);

    $this->patchJson("/api/users/{$user->id}/activate")
        ->assertOk()->assertJsonPath('user.status', 'active');

    $this->postJson('/api/login', [
        'phone' => '777111222',
        'password' => 'password',
    ])->assertOk();
});

test('an admin can suspend an active user so they cannot log in', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $user = User::factory()->create(['phone' => '777111222']);

    $this->patchJson("/api/users/{$user->id}/suspend")
        ->assertOk()->assertJsonPath('user.status', 'suspended');

    $this->postJson('/api/login', [
        'phone' => '777111222',
        'password' => 'password',
    ])->assertUnprocessable();
});

test('two people with the same full name can both register', function () {
    Storage::fake('public');
    User::factory()->create(['full_name' => 'Ahmed Test', 'phone' => '777000001', 'identity_number' => '1111111111']);

    $this->post('/api/register', registerPayload())
        ->assertCreated()
        ->assertJsonPath('user.full_name', 'Ahmed Test');
});

test('a deleted account does not block re-registering the same phone and identity', function () {
    Storage::fake('public');
    $deleted = User::factory()->create(['phone' => '777123456', 'identity_number' => '1234567890']);
    $deleted->delete();

    $this->post('/api/register', registerPayload())
        ->assertCreated()
        ->assertJsonPath('user.phone', '777123456');
});

test('an active account still blocks a duplicate identity number', function () {
    Storage::fake('public');
    User::factory()->create(['phone' => '777000002', 'identity_number' => '1234567890']);

    $this->post('/api/register', registerPayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('identity_number')
        ->assertJsonPath('errors.identity_number.0', 'رقم الهوية مسجل مسبقاً لحساب آخر.');
});

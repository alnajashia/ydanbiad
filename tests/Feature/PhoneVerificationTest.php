<?php

use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Users\Infrastructure\Persistence\Models\PhoneVerification;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function phoneVerificationRow(string $phone, array $overrides = []): PhoneVerification
{
    return PhoneVerification::factory()->create(array_merge([
        'phone' => $phone,
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(15),
        'last_sent_at' => now()->subMinutes(20),
    ], $overrides));
}

test('a code can be requested for a phone and verified to receive a token', function () {
    $response = $this->postJson('/api/auth/phone/send-code', [
        'phone' => '777123456',
    ])->assertOk()
        ->assertJsonPath('retry_after_seconds', 0)
        ->assertJsonPath('expires_in_seconds', 900);

    expect($response->json('message'))->toBeString();

    $record = PhoneVerification::query()->where('phone', '777123456')->firstOrFail();
    // The code is stored hashed, never in plain text.
    expect($record->code_hash)->toStartWith('$2y$');

    // The queued SMS row is stored with the code (storage only).
    $this->assertDatabaseHas('sms_messages', [
        'recipient_phone' => '777123456',
        'purpose' => 'phone_verification',
        'status' => 'queued',
    ]);

    // The stored code is random; verify through a known seeded row.
    phoneVerificationRow('777999888');

    $this->postJson('/api/auth/phone/verify', [
        'phone' => '777999888',
        'code' => '123456',
    ])->assertOk()
        ->assertJsonStructure(['message', 'verification_token', 'expires_in_seconds']);
});

test('a second code cannot be requested within one minute', function () {
    phoneVerificationRow('777123456', ['last_sent_at' => now()->subSeconds(10)]);

    $this->postJson('/api/auth/phone/send-code', [
        'phone' => '777123456',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('phone')
        ->assertJsonPath('retry_after_seconds', fn (int $seconds): bool => $seconds > 0 && $seconds <= 60);

    // A refused resend stores no SMS row.
    expect(SmsMessage::query()->count())->toBe(0);
});

test('resend after one minute stores a fresh code and a new SMS row', function () {
    phoneVerificationRow('777123456', ['last_sent_at' => now()->subSeconds(61)]);

    $this->postJson('/api/auth/phone/send-code', [
        'phone' => '777123456',
    ])->assertOk()->assertJsonPath('retry_after_seconds', 0);

    $this->assertDatabaseHas('sms_messages', [
        'recipient_phone' => '777123456',
        'purpose' => 'phone_verification',
        'status' => 'queued',
    ]);
});

test('an already registered phone gets a clear Arabic message and no SMS row', function () {
    User::factory()->create(['phone' => '777123456']);

    $this->postJson('/api/auth/phone/send-code', [
        'phone' => '777123456',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'phone_already_registered')
        ->assertJsonPath('message', 'رقم الهاتف مسجل مسبقاً في النظام، لا يمكنك إنشاء حساب جديد به. سجّل الدخول أو استخدم رقماً آخر.');

    expect(SmsMessage::query()->count())->toBe(0)
        ->and(PhoneVerification::query()->count())->toBe(0);
});

test('a phone typed with Arabic-Indic digits is normalized and stored', function () {
    $this->postJson('/api/auth/phone/send-code', [
        'phone' => '٧٧٧١٢٣٤٥٦',
    ])->assertOk();

    $this->assertDatabaseHas('sms_messages', [
        'recipient_phone' => '777123456',
        'purpose' => 'phone_verification',
        'status' => 'queued',
    ]);
});

test('a wrong code is rejected and the user stays on the same step', function () {
    phoneVerificationRow('777123456');

    $this->postJson('/api/auth/phone/verify', [
        'phone' => '777123456',
        'code' => '000000',
    ])->assertUnprocessable()->assertJsonValidationErrors('code');

    expect(PhoneVerification::query()->where('phone', '777123456')->value('attempts'))->toBe(1)
        ->and(PhoneVerification::query()->where('phone', '777123456')->value('verified_at'))->toBeNull();
});

test('an expired code is rejected', function () {
    phoneVerificationRow('777123456', ['expires_at' => now()->subMinute()]);

    $this->postJson('/api/auth/phone/verify', [
        'phone' => '777123456',
        'code' => '123456',
    ])->assertUnprocessable()->assertJsonValidationErrors('code');
});

test('too many wrong attempts lock the code until a new one is requested', function () {
    phoneVerificationRow('777123456', ['attempts' => 5]);

    $this->postJson('/api/auth/phone/verify', [
        'phone' => '777123456',
        'code' => '123456',
    ])->assertUnprocessable()->assertJsonValidationErrors('code');
});

test('registration without a verified phone is rejected', function () {
    Storage::fake('public');

    $this->post('/api/register', registerPayload(['phone_verification_token' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('phone_verification_token');
});

test('registration with a wrong verification token is rejected', function () {
    Storage::fake('public');

    $this->post('/api/register', registerPayload(['phone_verification_token' => 'not-a-real-token']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('phone_verification_token');
});

test('registration with a verified phone stores the normalized address', function () {
    Storage::fake('public');

    $city = City::query()->create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $district = District::query()->create(['city_id' => $city->id, 'name_ar' => 'حدة', 'name_en' => 'Haddah']);

    $this->post('/api/register', registerPayload([
        'city_id' => $city->id,
        'district_id' => $district->id,
        'residence_address' => 'شارع الزبيري، جوار الجامعة',
    ]))->assertCreated();

    $this->assertDatabaseHas('customers', [
        'city_id' => $city->id,
        'district_id' => $district->id,
        'current_address' => 'شارع الزبيري، جوار الجامعة',
    ]);
    expect(Customer::query()->where('city_id', $city->id)->value('phone_verified_at'))->not->toBeNull();
});

test('registration rejects a district that belongs to another city', function () {
    Storage::fake('public');

    $sanaa = City::query()->create(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
    $taiz = City::query()->create(['name_ar' => 'تعز', 'name_en' => 'Taiz']);
    $taizDistrict = District::query()->create(['city_id' => $taiz->id, 'name_ar' => 'المدينة', 'name_en' => 'City']);

    $this->post('/api/register', registerPayload([
        'city_id' => $sanaa->id,
        'district_id' => $taizDistrict->id,
    ]))->assertUnprocessable()->assertJsonValidationErrors('district_id');
});

test('a phone stored in international form is still recognised as registered', function () {
    User::factory()->create(['phone' => '+967777123456']);

    $this->postJson('/api/auth/phone/send-code', [
        'phone' => '777123456',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'phone_already_registered');

    expect(SmsMessage::query()->count())->toBe(0);
});

test('verifying a code for an already registered phone gives the duplicate reason', function () {
    User::factory()->create(['phone' => '777123456']);
    phoneVerificationRow('777123456');

    $this->postJson('/api/auth/phone/verify', [
        'phone' => '777123456',
        'code' => '123456',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'phone_already_registered')
        ->assertJsonPath('message', 'رقم الهاتف مسجل مسبقاً في النظام، لا يمكنك إنشاء حساب جديد به. سجّل الدخول أو استخدم رقماً آخر.');
});

test('wrong, expired and locked codes each carry their own Arabic reason and code', function () {
    phoneVerificationRow('777123456');

    $this->postJson('/api/auth/phone/verify', [
        'phone' => '777123456',
        'code' => '000000',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'phone_code_wrong')
        ->assertJsonPath('message', 'رمز التحقق غير صحيح، تحقق من الرمز المدخل وحاول مجدداً.');

    phoneVerificationRow('777999888', ['expires_at' => now()->subMinute()]);

    $this->postJson('/api/auth/phone/verify', [
        'phone' => '777999888',
        'code' => '123456',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'phone_code_expired')
        ->assertJsonPath('message', 'انتهت صلاحية رمز التحقق، اطلب رمزاً جديداً ثم أدخله.');

    phoneVerificationRow('777555444', ['attempts' => 5]);

    $this->postJson('/api/auth/phone/verify', [
        'phone' => '777555444',
        'code' => '123456',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'phone_code_locked')
        ->assertJsonPath('message', 'تجاوزت عدد محاولات إدخال الرمز المسموح، اطلب رمزاً جديداً ثم حاول مجدداً.');
});

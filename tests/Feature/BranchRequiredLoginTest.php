<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const STAFF_WITHOUT_BRANCH_MESSAGE = 'حسابك غير مرتبط بأي فرع بعد، لذلك لا يمكنك تسجيل الدخول. تواصل مع مدير النظام لتعيين فرع لك، ثم حاول مجدداً.';

test('every staff role without a branch is refused login with the exact reason and no token', function (string $state) {
    $staff = User::factory()->{$state}(withProfile: false)->create(['phone' => '777123456']);

    $this->postJson('/api/login', [
        'phone' => '777123456',
        'password' => 'password',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'staff_without_branch')
        ->assertJsonPath('errors.phone.0', STAFF_WITHOUT_BRANCH_MESSAGE)
        ->assertJsonMissingPath('access_token');

    expect(DB::table('personal_access_tokens')->where('tokenable_id', $staff->id)->count())->toBe(0)
        ->and(DB::table('refresh_tokens')->where('user_id', $staff->id)->count())->toBe(0);
})->with(['employee', 'branchManager', 'warehouseKeeper', 'courier', 'driver']);

test('staff with an employee profile but no branch assigned is refused login', function () {
    $staff = User::factory()->employee(withProfile: false)->create(['phone' => '777123456']);
    Employee::factory()->create(['user_id' => $staff->id, 'branch_id' => null]);

    $this->postJson('/api/login', [
        'phone' => '777123456',
        'password' => 'password',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'staff_without_branch');
});

test('staff assigned to a branch logs in normally', function () {
    $staff = User::factory()->courier()->create(['phone' => '777123456']);
    Employee::factory()->create(['user_id' => $staff->id]);

    $this->postJson('/api/login', [
        'phone' => '777123456',
        'password' => 'password',
    ])->assertOk()->assertJsonStructure(['user', 'access_token', 'refresh_token']);
});

test('admin and customer need no branch to log in', function () {
    User::factory()->admin()->create(['phone' => '777111111']);
    User::factory()->create(['phone' => '777222222']); // customer

    $this->postJson('/api/login', ['phone' => '777111111', 'password' => 'password'])
        ->assertOk()->assertJsonStructure(['access_token']);
    $this->postJson('/api/login', ['phone' => '777222222', 'password' => 'password'])
        ->assertOk()->assertJsonStructure(['access_token']);
});

test('branchless staff with a wrong password still gets the generic message', function () {
    User::factory()->employee(withProfile: false)->create(['phone' => '777123456']);

    $this->postJson('/api/login', [
        'phone' => '777123456',
        'password' => 'wrong-password',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_credentials')
        ->assertJsonPath('errors.phone.0', 'رقم الهاتف أو كلمة المرور غير صحيحة.');
});

test('english branch message follows Accept-Language', function () {
    User::factory()->employee(withProfile: false)->create(['phone' => '777123456']);

    $this->withHeader('Accept-Language', 'en')->postJson('/api/login', [
        'phone' => '777123456',
        'password' => 'password',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'staff_without_branch')
        ->assertJsonPath('errors.phone.0', 'Your account is not assigned to any branch yet, so you cannot log in. Ask the system admin to assign you to a branch, then try again.');
});

test('clearing the branch stops an existing token and its refresh', function () {
    $staff = User::factory()->employee(withProfile: false)->create(['phone' => '777123456']);
    $profile = Employee::factory()->create(['user_id' => $staff->id]);

    $login = $this->postJson('/api/login', [
        'phone' => '777123456',
        'password' => 'password',
    ])->assertOk();

    $this->withToken($login->json('access_token'))->getJson('/api/me')->assertOk();

    $profile->update(['branch_id' => null]);
    auth()->forgetGuards(); // next real request re-reads the user

    $this->withToken($login->json('access_token'))->getJson('/api/me')
        ->assertForbidden()
        ->assertJsonPath('code', 'staff_without_branch')
        ->assertJsonPath('message', STAFF_WITHOUT_BRANCH_MESSAGE);

    $this->postJson('/api/auth/refresh', [
        'refresh_token' => $login->json('refresh_token'),
    ])->assertUnprocessable();

    // Assigning a branch again lets him log in.
    $profile->update(['branch_id' => Employee::factory()->create()->branch_id]);

    $this->postJson('/api/login', [
        'phone' => '777123456',
        'password' => 'password',
    ])->assertOk();
});

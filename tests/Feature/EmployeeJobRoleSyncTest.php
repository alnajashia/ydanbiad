<?php

use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Regression (Ahmed, 2026-12-20): a branch manager added an employee
 * with the «موصل» job, he appeared in the employees list, yet the
 * courier assignment page said «لا يوجد موصلون مسجلون بعد» — creation
 * mapped only manager/keeper jobs to roles, so the courier got the
 * plain employee role the roster filters out. The job now decides
 * the role on every path, and the rosters follow the job too.
 */
function jobRolePayload(string $phone): array
{
    return [
        'full_name' => 'شخص للاختبار',
        'phone' => $phone,
        'password' => 'password123',
        'gender' => 'male',
        'identity_type' => 'national_id',
        'identity_number' => '9876543210',
        'identity_front_image' => UploadedFile::fake()->image('front.jpg'),
        'identity_back_image' => UploadedFile::fake()->image('back.jpg'),
        'identity_expiry_date' => '2030-01-01',
    ];
}

test('a courier-job employee created by the branch manager gets the courier role and appears in the assignment roster', function () {
    Storage::fake('public');
    $own = tripsSourceBranch();
    $job = Job::query()->firstOrCreate(['name' => 'موصل']);
    Sanctum::actingAs(tripsManagerFor($own));

    $this->post('/api/branch-manager/employees', [...jobRolePayload('777000888'), 'job_id' => $job->id])
        ->assertCreated()
        ->assertJsonPath('user.role', 'courier')
        ->assertJsonPath('employee.branch_id', $own->id);

    $phones = collect($this->getJson('/api/branch-manager/couriers')->assertOk()->json('couriers'))
        ->pluck('phone')->all();
    expect($phones)->toContain('777000888');
});

test('a driver-job employee gets the driver role and appears in the trip roster', function () {
    Storage::fake('public');
    $own = tripsSourceBranch();
    $job = Job::query()->firstOrCreate(['name' => 'سائق']);
    Sanctum::actingAs(tripsManagerFor($own));

    $this->post('/api/branch-manager/employees', [...jobRolePayload('777000999'), 'job_id' => $job->id])
        ->assertCreated()
        ->assertJsonPath('user.role', 'driver');

    $phones = collect($this->getJson('/api/branch-manager/drivers')->assertOk()->json('drivers'))
        ->pluck('phone')->all();
    expect($phones)->toContain('777000999');
});

test('a legacy courier-job employee with a stale employee role appears in his branch roster and is healed, other branches are not shown', function () {
    $own = tripsSourceBranch();
    $other = tripsDestinationBranch();
    $job = Job::query()->firstOrCreate(['name' => 'موصّل']);

    $legacy = User::factory()->employee()->create(['phone' => '777000888']);
    Employee::factory()->create(['user_id' => $legacy->id, 'branch_id' => $own->id, 'job_id' => $job->id]);

    $foreign = User::factory()->employee()->create(['phone' => '777000777']);
    Employee::factory()->create(['user_id' => $foreign->id, 'branch_id' => $other->id, 'job_id' => $job->id]);

    Sanctum::actingAs(tripsManagerFor($own));
    $phones = collect($this->getJson('/api/branch-manager/couriers')->assertOk()->json('couriers'))
        ->pluck('phone')->all();

    expect($phones)->toContain('777000888')
        ->and($phones)->not->toContain('777000777')
        ->and($legacy->refresh()->role)->toBe(UserRole::Courier);
});

test('assigning an existing account the driver job makes it a driver account', function () {
    $own = tripsSourceBranch();
    $job = Job::query()->firstOrCreate(['name' => 'سائق']);
    $account = User::factory()->employee(withProfile: false)->create();
    Sanctum::actingAs(tripsManagerFor($own));

    $this->postJson('/api/branch-manager/employees/existing', [
        'user_id' => $account->id,
        'job_id' => $job->id,
    ])->assertCreated()->assertJsonPath('user.role', 'driver');

    expect($account->refresh()->role)->toBe(UserRole::Driver);
});

test('changing an employee job changes the account role with it', function () {
    $own = tripsSourceBranch();
    $courierJob = Job::query()->firstOrCreate(['name' => 'موصل']);
    $receptionJob = Job::query()->firstOrCreate(['name' => 'موظف استقبال']);
    $user = User::factory()->employee()->create();
    $employee = Employee::factory()->create([
        'user_id' => $user->id, 'branch_id' => $own->id, 'job_id' => $receptionJob->id,
    ]);
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->putJson("/api/employees/{$employee->id}", ['job_id' => $courierJob->id])->assertOk();
    expect($user->refresh()->role)->toBe(UserRole::Courier);

    $this->putJson("/api/employees/{$employee->id}", ['job_id' => $receptionJob->id])->assertOk();
    expect($user->refresh()->role)->toBe(UserRole::Employee);
});

test('undoing a cancellation records the tracking title «أقرت الشحنة»', function () {
    $shipment = tripsShipment(tripsSourceBranch(), tripsDestinationBranch(), 'cancelled');
    $shipment->update(['previous_status' => 'awaiting_pickup']);
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson("/api/admin/shipments/{$shipment->id}/uncancel")->assertOk();

    expect($shipment->trackingEvents()->latest('id')->first()?->title)->toBe('أقرت الشحنة');
});

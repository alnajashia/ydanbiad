<?php

use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Database\Seeders\ProductionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

// TEMPORARY: covers the hard-coded system admin (owner request 2026-12-20).
// Remove this test together with the hard-coded credentials.
test('production seeder creates the temporary hard-coded system admin', function () {
    $this->seed(ProductionSeeder::class);

    $admin = User::query()->where('phone', '781628009')->firstOrFail();

    expect($admin->role)->toBe(UserRole::Admin)
        ->and($admin->status)->toBe(UserStatus::Active)
        ->and(Hash::check('password', $admin->password))->toBeTrue();
});

test('production seeder resets the temporary admin password and role on re-run', function () {
    $this->seed(ProductionSeeder::class);

    User::query()->where('phone', '781628009')->update([
        'password' => Hash::make('changed-by-someone'),
        'role' => UserRole::Customer,
        'status' => UserStatus::Suspended,
    ]);

    $this->seed(ProductionSeeder::class);

    $admin = User::query()->where('phone', '781628009')->firstOrFail();

    expect(User::query()->where('phone', '781628009')->count())->toBe(1)
        ->and($admin->role)->toBe(UserRole::Admin)
        ->and($admin->status)->toBe(UserStatus::Active)
        ->and(Hash::check('password', $admin->password))->toBeTrue();
});

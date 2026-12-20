<?php

namespace Database\Seeders;

use App\Features\Users\Domain\Enums\Gender;
use App\Features\Users\Domain\Enums\IdentityType;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Database\Seeder;

/**
 * Idempotent reference-data seeding for production deploys (the entrypoint
 * runs this on first boot, or when RUN_SEEDER_ON_BOOT=true). Safe to re-run: every child seeder upserts, and
 * the admin account is created only when ADMIN_PHONE/ADMIN_PASSWORD are set
 * and no user with that phone exists yet.
 */
class ProductionSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(YemenGovernoratesSeeder::class);
        $this->call(YemenDistrictsSeeder::class);
        $this->call(ParcelTypesSeeder::class);
        $this->call(VehicleTypesSeeder::class);
        $this->call(PermissionsSeeder::class);

        $phone = env('ADMIN_PHONE');
        $password = env('ADMIN_PASSWORD');

        if ($phone && $password) {
            User::firstOrCreate(
                ['phone' => $phone],
                [
                    'full_name' => env('ADMIN_NAME', 'مدير النظام'),
                    'password' => $password,
                    'gender' => Gender::tryFrom(env('ADMIN_GENDER', 'male')) ?? Gender::Male,
                    'identity_type' => IdentityType::NationalId,
                    'identity_number' => env('ADMIN_IDENTITY_NUMBER', '0000000000'),
                    'identity_front_image' => '',
                    'identity_back_image' => '',
                    'identity_expiry_date' => now()->addYears(5)->toDateString(),
                    'role' => UserRole::Admin,
                    'status' => UserStatus::Active,
                    'account_verified_at' => now(),
                ],
            );
        }
    }
}

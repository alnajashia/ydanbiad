<?php

namespace Database\Seeders;

use App\Features\Users\Domain\Enums\Gender;
use App\Features\Users\Domain\Enums\IdentityType;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Database\Seeder;

/**
 * Idempotent reference-data seeding for production deploys.
 * Safe to re-run: every child seeder upserts.
 *
 * TEMPORARY (owner request 2026-12-20): the system-admin account below is
 * hard-coded so the owner can sign in once, create his real admin account,
 * and then ask for this hard-coded account to be removed. Remove the
 * hard-coded credentials (and the every-boot seeding in docker/entrypoint.sh)
 * as soon as he confirms.
 */
class ProductionSeeder extends Seeder
{
    // TEMPORARY hard-coded system admin — remove on owner confirmation.
    private const ADMIN_PHONE = '781628009';

    private const ADMIN_PASSWORD = 'password';

    public function run(): void
    {
        $this->call(YemenGovernoratesSeeder::class);
        $this->call(YemenDistrictsSeeder::class);
        $this->call(ParcelTypesSeeder::class);
        $this->call(VehicleTypesSeeder::class);
        $this->call(PermissionsSeeder::class);

        $admin = User::query()->firstOrNew(['phone' => self::ADMIN_PHONE]);

        if (! $admin->exists) {
            $admin->fill([
                'full_name' => 'مدير النظام',
                'gender' => Gender::Male,
                'identity_type' => IdentityType::NationalId,
                'identity_number' => '0000000000',
                'identity_front_image' => '',
                'identity_back_image' => '',
                'identity_expiry_date' => now()->addYears(5)->toDateString(),
            ]);
        }

        // TEMPORARY: always reset to the hard-coded password/role on boot so
        // the owner can sign in even if the account already existed.
        $admin->fill([
            'password' => self::ADMIN_PASSWORD,
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
            'account_verified_at' => $admin->account_verified_at ?? now(),
        ])->save();
    }
}

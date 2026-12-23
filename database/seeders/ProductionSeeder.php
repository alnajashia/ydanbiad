<?php

namespace Database\Seeders;

use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Permissions\Domain\PermissionCatalog;
use App\Features\Users\Domain\Enums\Gender;
use App\Features\Users\Domain\Enums\IdentityType;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
            $admin = User::firstOrCreate(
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

            // The system admin is one of the employees (2026-12-23):
            // his «مدير نظام» record exists from the first boot, with
            // no branch. Idempotent for an already-seeded admin too.
            if (Schema::hasTable('employees') && Schema::hasTable('jobs')) {
                JobRoleResolver::ensureEmployeeProfile($admin);
            }

            // Account protection requires an explicit
            // permissions.manage grant, not just the admin role.
            // A freshly seeded main admin receives it here; an
            // existing admin is never re-granted by reseeding, so a
            // deliberate revocation survives reboots.
            if ($admin->wasRecentlyCreated
                && Schema::hasTable('permissions')
                && Schema::hasTable('user_permissions')) {
                $meta = PermissionCatalog::all()['permissions.manage'];
                DB::table('permissions')->insertOrIgnore([
                    'code' => 'permissions.manage',
                    'label_ar' => $meta['label'],
                    'group_name' => $meta['group'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('user_permissions')->insertOrIgnore([
                    'user_id' => $admin->id,
                    'permission_code' => 'permissions.manage',
                    'granted' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
}

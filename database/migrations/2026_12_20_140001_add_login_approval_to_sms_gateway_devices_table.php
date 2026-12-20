<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin-created SMS device accounts + login approval.
 *
 * The admin creates a device account in the panel (username +
 * password, like an employee account) and hands the credentials to
 * the person holding the sender phone. On first open the app logs
 * in with those credentials; that login binds the phone
 * (device_uuid), stores the real phone model in `name` (empty until
 * then), and issues a device token.
 *
 * - username: unique login name chosen by the admin. Null only on
 *   legacy auto-registered devices from before this change; those
 *   can no longer send (no account, no approval).
 * - password_hash: hashed device-account password. Never returned
 *   by any endpoint; the admin can only reset it.
 * - auto_allow: at creation the admin chooses whether the device
 *   may connect/send immediately after login (true) or stays
 *   blocked pending approval until the admin allows it (false).
 * - device_uuid / name become nullable: both are empty on a fresh
 *   account and are filled by the first login (bound phone UUID and
 *   its real model name).
 * - approved_at / approved_by: when the device was allowed to
 *   connect/send and by whom (approved_by null = auto-allowed at
 *   login). Null = not allowed yet.
 * - device_token_hash: SHA-256 of the random device token issued at
 *   login (plaintext returned once, never stored). The app sends it
 *   as X-SMS-DEVICE-TOKEN on every poll/report.
 * - last_login_at: last successful in-app login.
 *
 * Existing devices are deliberately left UNAPPROVED with no account:
 * after this migration the admin must create a device account for
 * each sender phone and the phone must log in before it can send
 * again. That is the secure default — no phone keeps sending on the
 * shared gateway key alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sms_gateway_devices')) {
            return;
        }

        Schema::table('sms_gateway_devices', function (Blueprint $table): void {
            if (! Schema::hasColumn('sms_gateway_devices', 'username')) {
                $table->string('username', 64)->nullable()->unique();
            }

            if (! Schema::hasColumn('sms_gateway_devices', 'password_hash')) {
                $table->string('password_hash')->nullable();
            }

            if (! Schema::hasColumn('sms_gateway_devices', 'auto_allow')) {
                $table->boolean('auto_allow')->default(false);
            }

            if (! Schema::hasColumn('sms_gateway_devices', 'approved_at')) {
                $table->timestamp('approved_at')->nullable();
            }

            if (! Schema::hasColumn('sms_gateway_devices', 'approved_by')) {
                $table->foreignId('approved_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('sms_gateway_devices', 'device_token_hash')) {
                $table->string('device_token_hash', 64)->nullable();
            }

            if (! Schema::hasColumn('sms_gateway_devices', 'last_login_at')) {
                $table->timestamp('last_login_at')->nullable();
            }
        });

        // A fresh account has no bound phone and no model name yet;
        // both are filled by the first login.
        Schema::table('sms_gateway_devices', function (Blueprint $table): void {
            $table->string('device_uuid', 64)->nullable()->change();
            $table->string('name', 120)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('sms_gateway_devices')) {
            return;
        }

        Schema::table('sms_gateway_devices', function (Blueprint $table): void {
            if (Schema::hasColumn('sms_gateway_devices', 'approved_by')) {
                $table->dropConstrainedForeignId('approved_by');
            }

            foreach (['username', 'password_hash', 'auto_allow', 'approved_at', 'device_token_hash', 'last_login_at'] as $column) {
                if (Schema::hasColumn('sms_gateway_devices', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};

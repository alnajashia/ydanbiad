<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retire the legacy GLOBAL sms gateway switches.
 *
 * Control moved to per-device accounts and the global settings UI
 * was deleted, but a stale global connection_blocked=true (or
 * enabled=false) kept stopping every phone — including device
 * login — with no screen left to lift it. Reset the stored flags
 * to their permissive values; the code now ignores them entirely
 * and only each device's own switches decide.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sms_gateway_settings')) {
            DB::table('sms_gateway_settings')->update([
                'connection_blocked' => false,
                'enabled' => true,
            ]);
        }
    }

    public function down(): void
    {
        // Intentionally a no-op: restoring a global stop that no
        // admin screen can lift would re-break every device.
    }
};

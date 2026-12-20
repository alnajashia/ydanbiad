<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting an SMS device account is permanent.
 *
 * Before this, deletion was a soft-delete tombstone: the row stayed
 * in sms_gateway_devices, so its unique username (and device_uuid)
 * stayed reserved forever and the admin could not re-create an
 * account with the same username ("already exists").
 *
 * Now:
 * - sms_messages gains `gateway_device_name`, a snapshot of the
 *   device name taken when the device is deleted, so sent/failed
 *   history stays readable after the device row is gone (the FK
 *   already nulls gateway_device_id on delete).
 * - Devices that were already soft-deleted under the old behaviour
 *   are purged for real — snapshot their history, release their
 *   queued/sending messages back to the shared queue, then remove
 *   the rows — freeing their usernames immediately.
 * - The `deleted_at` column is dropped; there is no tombstone
 *   anymore.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sms_messages') && ! Schema::hasColumn('sms_messages', 'gateway_device_name')) {
            Schema::table('sms_messages', function (Blueprint $table): void {
                $table->string('gateway_device_name', 120)->nullable();
            });
        }

        if (! Schema::hasTable('sms_gateway_devices')) {
            return;
        }

        if (Schema::hasColumn('sms_gateway_devices', 'deleted_at')) {
            $trashed = DB::table('sms_gateway_devices')
                ->whereNotNull('deleted_at')
                ->get(['id', 'name', 'username']);

            foreach ($trashed as $device) {
                if (Schema::hasTable('sms_messages')) {
                    DB::table('sms_messages')
                        ->where('gateway_device_id', $device->id)
                        ->whereIn('status', ['sent', 'failed'])
                        ->update([
                            'gateway_device_name' => $device->name ?? $device->username,
                        ]);

                    DB::table('sms_messages')
                        ->where('gateway_device_id', $device->id)
                        ->where('status', 'sending')
                        ->update([
                            'gateway_device_id' => null,
                            'gateway_device_name' => null,
                            'status' => 'queued',
                        ]);

                    DB::table('sms_messages')
                        ->where('gateway_device_id', $device->id)
                        ->where('status', 'queued')
                        ->update([
                            'gateway_device_id' => null,
                            'gateway_device_name' => null,
                        ]);
                }

                // Hard delete: frees the unique username/device_uuid.
                // Any remaining history rows keep their snapshot with
                // gateway_device_id nulled by the FK (nullOnDelete).
                DB::table('sms_gateway_devices')->where('id', $device->id)->delete();
            }

            Schema::table('sms_gateway_devices', function (Blueprint $table): void {
                $table->dropColumn('deleted_at');
            });
        }
    }

    public function down(): void
    {
        // Permanently deleted device rows cannot be restored; only
        // the schema shape is rolled back.
        if (Schema::hasTable('sms_gateway_devices') && ! Schema::hasColumn('sms_gateway_devices', 'deleted_at')) {
            Schema::table('sms_gateway_devices', function (Blueprint $table): void {
                $table->softDeletes();
            });
        }

        if (Schema::hasTable('sms_messages') && Schema::hasColumn('sms_messages', 'gateway_device_name')) {
            Schema::table('sms_messages', function (Blueprint $table): void {
                $table->dropColumn('gateway_device_name');
            });
        }
    }
};

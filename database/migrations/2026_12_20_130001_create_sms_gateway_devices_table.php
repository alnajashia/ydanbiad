<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-device SMS gateway: every phone running the "يد بيد SMS Sender"
 * app registers as its own device row (identified by a stable
 * device_uuid the app generates once), so the admin can enable, block,
 * configure (SIM slot / lock / poll / delay) or delete each phone
 * separately instead of one global switch for all phones.
 *
 * sms_messages.gateway_device_id records which device a message is
 * assigned to / was claimed by (null = any device may claim it; test
 * messages for a specific device are pre-assigned). Deleting a device
 * is a soft delete tombstone: the row stays (with connection_blocked)
 * so the same device_uuid can never silently re-register.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sms_gateway_devices')) {
            Schema::create('sms_gateway_devices', function (Blueprint $table): void {
                $table->id();
                $table->string('device_uuid', 64)->unique();
                $table->string('name', 120);
                $table->boolean('enabled')->default(true);
                $table->boolean('connection_blocked')->default(false);
                $table->unsignedTinyInteger('preferred_sim_slot')->nullable();
                $table->boolean('lock_sim_selection')->default(false);
                $table->unsignedSmallInteger('poll_interval_seconds')->default(5);
                $table->unsignedInteger('send_delay_ms')->default(1500);
                $table->json('available_sims')->nullable();
                $table->string('app_version', 50)->nullable();
                $table->string('platform', 50)->nullable();
                $table->timestamp('last_heartbeat_at')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('sms_messages', 'gateway_device_id')) {
            Schema::table('sms_messages', function (Blueprint $table): void {
                $table->foreignId('gateway_device_id')
                    ->nullable()
                    ->constrained('sms_gateway_devices')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sms_messages', 'gateway_device_id')) {
            Schema::table('sms_messages', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('gateway_device_id');
            });
        }

        Schema::dropIfExists('sms_gateway_devices');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_messages', function (Blueprint $table): void {
            if (! Schema::hasColumn('sms_messages', 'attempts')) {
                $table->unsignedSmallInteger('attempts')->default(0)->after('status');
            }
            if (! Schema::hasColumn('sms_messages', 'sim_slot_used')) {
                $table->unsignedTinyInteger('sim_slot_used')->nullable()->after('attempts');
            }
            if (! Schema::hasColumn('sms_messages', 'sent_at')) {
                $table->timestamp('sent_at')->nullable()->after('sim_slot_used');
            }
            if (! Schema::hasColumn('sms_messages', 'failed_at')) {
                $table->timestamp('failed_at')->nullable()->after('sent_at');
            }
            if (! Schema::hasColumn('sms_messages', 'error_message')) {
                $table->text('error_message')->nullable()->after('failed_at');
            }
        });

        if (! Schema::hasTable('sms_gateway_settings')) {
            Schema::create('sms_gateway_settings', function (Blueprint $table): void {
                $table->id();
                $table->boolean('enabled')->default(true);
                $table->unsignedTinyInteger('preferred_sim_slot')->nullable()->default(1);
                $table->boolean('lock_sim_selection')->default(false);
                $table->unsignedSmallInteger('poll_interval_seconds')->default(5);
                $table->unsignedInteger('send_delay_ms')->default(1500);
                $table->string('device_name', 120)->nullable();
                $table->json('available_sims')->nullable();
                $table->timestamp('last_heartbeat_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_gateway_settings');

        Schema::table('sms_messages', function (Blueprint $table): void {
            $cols = array_filter(
                ['attempts', 'sim_slot_used', 'sent_at', 'failed_at', 'error_message'],
                fn (string $c): bool => Schema::hasColumn('sms_messages', $c),
            );
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};

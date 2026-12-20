<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_gateway_settings', function (Blueprint $table) {
            // Total stop: when true the SMS app cannot connect at all.
            $table->boolean('connection_blocked')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sms_gateway_settings', function (Blueprint $table) {
            $table->dropColumn('connection_blocked');
        });
    }
};

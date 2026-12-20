<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        // DB-001: Drop global UNIQUE(code) on 6-digit shipment verification codes
        // to eliminate birthday-paradox collisions (~1,100 rows), and scope uniqueness
        // to active unverified rows per shipment + verification_type.
        Schema::table('shipment_verifications', function (Blueprint $table): void {
            $table->dropUnique(['code']);
        });

        if ($driver === 'pgsql') {
            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS shipment_verifications_active_code_unique '
                .'ON shipment_verifications (shipment_id, verification_type, code) '
                .'WHERE verified_at IS NULL'
            );

            // DB-004: PostgreSQL CHECK constraints & NULL-safe global holidays unique index
            DB::statement('ALTER TABLE shipments ADD CONSTRAINT shipments_total_weight_nonneg CHECK (total_weight >= 0)');
            DB::statement('ALTER TABLE shipments ADD CONSTRAINT shipments_total_price_nonneg CHECK (total_price >= 0)');
            DB::statement('ALTER TABLE parcels ADD CONSTRAINT parcels_item_count_pos CHECK (item_count > 0)');
            DB::statement('ALTER TABLE parcels ADD CONSTRAINT parcels_weight_nonneg CHECK (weight >= 0)');
            DB::statement('ALTER TABLE working_days ADD CONSTRAINT working_days_weekday_range CHECK (weekday BETWEEN 0 AND 6)');
            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS holidays_global_date_unique '
                .'ON holidays (date) WHERE branch_id IS NULL'
            );

            // DB-005: Partial indexes for hot SMS gateway & pickup queue polling
            DB::statement("CREATE INDEX IF NOT EXISTS sms_messages_queued_id_idx ON sms_messages (id) WHERE status = 'queued'");
            DB::statement("CREATE INDEX IF NOT EXISTS sms_messages_sending_updated_idx ON sms_messages (updated_at) WHERE status = 'sending'");
            DB::statement("CREATE INDEX IF NOT EXISTS sms_messages_sent_at_idx ON sms_messages (sent_at) WHERE status = 'sent'");
            DB::statement('CREATE INDEX IF NOT EXISTS sms_messages_updated_id_desc_idx ON sms_messages (updated_at DESC, id DESC)');
            DB::statement(
                "CREATE INDEX IF NOT EXISTS shipments_pickup_queue_idx ON shipments (created_at) "
                ."WHERE status = 'awaiting_pickup' AND pickup_courier_id IS NULL"
            );
            DB::statement(
                "CREATE UNIQUE INDEX IF NOT EXISTS warehouse_transfers_one_pending_per_shipment "
                ."ON warehouse_transfers (shipment_id) WHERE status = 'pending'"
            );
        } else {
            Schema::table('shipment_verifications', function (Blueprint $table): void {
                $table->index(['shipment_id', 'verification_type', 'code'], 'shipment_verifications_scoped_code_idx');
            });
        }

        // DB-005: Missing FK indexes
        Schema::table('refresh_tokens', function (Blueprint $table): void {
            $table->index('user_id');
            $table->index('access_token_id');
        });
        Schema::table('customer_notifications', function (Blueprint $table): void {
            $table->index('shipment_id');
        });
        Schema::table('sms_messages', function (Blueprint $table): void {
            $table->index('shipment_id');
            $table->index('user_id');
        });
        Schema::table('branches', function (Blueprint $table): void {
            $table->index('city_id');
            $table->index('district_id');
        });
        Schema::table('trips', function (Blueprint $table): void {
            $table->index('vehicle_id');
        });
        Schema::table('customers', function (Blueprint $table): void {
            $table->index('city_id');
            $table->index('district_id');
        });
        Schema::table('shipments', function (Blueprint $table): void {
            $table->index('price_id');
        });

        // DB-007: Drop redundant indexes
        Schema::table('customer_addresses', function (Blueprint $table): void {
            $table->dropIndex('customer_addresses_customer_id_is_default_index');
        });
        Schema::table('customer_notifications', function (Blueprint $table): void {
            $table->dropIndex('customer_notifications_is_read_index');
        });
        Schema::table('activity_logs', function (Blueprint $table): void {
            $table->dropIndex('activity_logs_action_index');
        });
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS shipment_verifications_active_code_unique');
            DB::statement('ALTER TABLE shipments DROP CONSTRAINT IF EXISTS shipments_total_weight_nonneg');
            DB::statement('ALTER TABLE shipments DROP CONSTRAINT IF EXISTS shipments_total_price_nonneg');
            DB::statement('ALTER TABLE parcels DROP CONSTRAINT IF EXISTS parcels_item_count_pos');
            DB::statement('ALTER TABLE parcels DROP CONSTRAINT IF EXISTS parcels_weight_nonneg');
            DB::statement('ALTER TABLE working_days DROP CONSTRAINT IF EXISTS working_days_weekday_range');
            DB::statement('DROP INDEX IF EXISTS holidays_global_date_unique');
            DB::statement('DROP INDEX IF EXISTS sms_messages_queued_id_idx');
            DB::statement('DROP INDEX IF EXISTS sms_messages_sending_updated_idx');
            DB::statement('DROP INDEX IF EXISTS sms_messages_sent_at_idx');
            DB::statement('DROP INDEX IF EXISTS sms_messages_updated_id_desc_idx');
            DB::statement('DROP INDEX IF EXISTS shipments_pickup_queue_idx');
            DB::statement('DROP INDEX IF EXISTS warehouse_transfers_one_pending_per_shipment');
        } else {
            Schema::table('shipment_verifications', function (Blueprint $table): void {
                $table->dropIndex('shipment_verifications_scoped_code_idx');
            });
        }

        Schema::table('shipment_verifications', function (Blueprint $table): void {
            $table->unique('code');
        });

        Schema::table('refresh_tokens', function (Blueprint $table): void {
            $table->dropIndex(['user_id']);
            $table->dropIndex(['access_token_id']);
        });
        Schema::table('customer_notifications', function (Blueprint $table): void {
            $table->dropIndex(['shipment_id']);
            $table->index('is_read');
        });
        Schema::table('sms_messages', function (Blueprint $table): void {
            $table->dropIndex(['shipment_id']);
            $table->dropIndex(['user_id']);
        });
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropIndex(['city_id']);
            $table->dropIndex(['district_id']);
        });
        Schema::table('trips', function (Blueprint $table): void {
            $table->dropIndex(['vehicle_id']);
        });
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropIndex(['city_id']);
            $table->dropIndex(['district_id']);
        });
        Schema::table('shipments', function (Blueprint $table): void {
            $table->dropIndex(['price_id']);
        });
        Schema::table('customer_addresses', function (Blueprint $table): void {
            $table->index(['customer_id', 'is_default']);
        });
        Schema::table('activity_logs', function (Blueprint $table): void {
            $table->index('action');
        });
    }
};

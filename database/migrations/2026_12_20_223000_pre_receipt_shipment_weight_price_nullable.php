<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-receipt shipments must not carry a sender branch, an actual
 * weight, or a price (Ahmed, 2026-12-20): a shipment still
 * awaiting_pickup showed a sender branch, 2kg and 1000 although the
 * customer never entered a weight. The weight was invented at
 * creation (1kg default per parcel) and priced immediately, and
 * pickup_branch_name was filled with the RECEIVER branch's name,
 * which read as the sender branch.
 *
 * Rules now:
 *  - sender_branch_id is assigned only when a branch employee
 *    confirms physical receipt (status at_source_branch);
 *  - total_weight / parcels.weight stay null until the courier or
 *    branch employee records the ACTUAL weight;
 *  - total_price / price_id stay null until that weight exists.
 *
 * Existing rows in awaiting_pickup / to_source_branch (or on_hold
 * from one of those) are clearly pre-receipt: no actual-weight entry
 * existed before this change, so their weight/price can only be the
 * invented creation values, and any sender branch on them was never
 * confirmed by receipt. They are nulled so the shipment can be
 * weighed and priced for real at pickup/receipt. There is no payment
 * record anywhere in the system (no paid/payment columns), so no
 * collected amount is affected. Rows at or past at_source_branch are
 * untouched — receipt already happened there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->decimal('total_weight', 10, 2)->nullable()->default(null)->change();
            $table->decimal('total_price', 10, 2)->nullable()->default(null)->change();
        });

        Schema::table('parcels', function (Blueprint $table): void {
            $table->decimal('weight', 10, 2)->nullable()->default(null)->change();
        });

        $preReceipt = function ($query): void {
            $query->whereIn('status', ['awaiting_pickup', 'to_source_branch'])
                ->orWhere(function ($held): void {
                    $held->where('status', 'on_hold')
                        ->whereIn('previous_status', ['awaiting_pickup', 'to_source_branch']);
                });
        };

        DB::table('parcels')
            ->whereIn('shipment_id', function ($query) use ($preReceipt): void {
                $query->select('id')->from('shipments')->where($preReceipt);
            })
            ->update(['weight' => null]);

        DB::table('shipments')
            ->where($preReceipt)
            ->update([
                'sender_branch_id' => null,
                'pickup_branch_name' => null,
                'price_id' => null,
                'total_weight' => null,
                'total_price' => null,
            ]);
    }

    public function down(): void
    {
        // The nulled pre-receipt values were invented at creation and
        // cannot be restored; only the schema shape is reverted.
        DB::table('shipments')->whereNull('total_weight')->update(['total_weight' => 0]);
        DB::table('shipments')->whereNull('total_price')->update(['total_price' => 0]);
        DB::table('parcels')->whereNull('weight')->update(['weight' => 0]);

        Schema::table('shipments', function (Blueprint $table): void {
            $table->decimal('total_weight', 10, 2)->nullable(false)->default(0)->change();
            $table->decimal('total_price', 10, 2)->nullable(false)->default(0)->change();
        });

        Schema::table('parcels', function (Blueprint $table): void {
            $table->decimal('weight', 10, 2)->nullable(false)->default(0)->change();
        });
    }
};

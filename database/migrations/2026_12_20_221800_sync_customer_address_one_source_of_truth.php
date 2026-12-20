<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One source of truth for the customer's address.
     *
     * The app edits customer_addresses, while admin/customer
     * payloads read the mirrored city/district/current_address on
     * customers — the two drifted apart. The saved address (the
     * customer's latest edit) wins and is copied onto the customer
     * row; customers without a saved address get one created from
     * their registration fields. The label is fixed to «المنزل».
     */
    public function up(): void
    {
        if (! Schema::hasTable('customers') || ! Schema::hasTable('customer_addresses')) {
            return;
        }

        DB::table('customer_addresses')->update(['label' => 'المنزل']);

        DB::table('customer_addresses')->orderBy('id')->chunkById(200, function ($addresses) {
            foreach ($addresses as $address) {
                DB::table('customers')->where('id', $address->customer_id)->update([
                    'city_id' => $address->city_id,
                    'district_id' => $address->district_id,
                    'current_address' => $address->address_line,
                    'latitude' => $address->latitude,
                    'longitude' => $address->longitude,
                ]);
            }
        });

        $withAddress = DB::table('customer_addresses')->pluck('customer_id');
        DB::table('customers')
            ->whereNotIn('id', $withAddress)
            ->where(function ($q) {
                $q->whereNotNull('city_id')->orWhereNotNull('current_address');
            })
            ->orderBy('id')
            ->chunkById(200, function ($customers) {
                foreach ($customers as $customer) {
                    DB::table('customer_addresses')->insert([
                        'customer_id' => $customer->id,
                        'label' => 'المنزل',
                        'city_id' => $customer->city_id,
                        'district_id' => $customer->district_id,
                        'address_line' => $customer->current_address,
                        'latitude' => $customer->latitude,
                        'longitude' => $customer->longitude,
                        'is_default' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Data reconciliation only; nothing to roll back.
    }
};

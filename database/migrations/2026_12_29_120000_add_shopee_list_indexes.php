<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pesanan Shopee was slow for big sellers (70k orders, 35k Pengiriman Kilat reservations): every tab count,
 * the order list and the Kilat list filtered on columns no index covered, so MySQL read tens of thousands of
 * wide rows per query (2-3 s each, >20 s per page under load). These match the page's filters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            // Shopee tabs: user + channel + external_status, newest first.
            $t->index(['user_id', 'channel', 'external_status', 'created_at'], 'orders_user_channel_status_created_index');
            // Jasa Kirim filter choices (DISTINCT courier) without reading the rows.
            $t->index(['user_id', 'channel', 'courier_service', 'courier'], 'orders_user_channel_courier_index');
        });
        Schema::table('shopee_bookings', function (Blueprint $t) {
            // Pengiriman Kilat list / counts per status, sorted by booked_at.
            $t->index(['user_id', 'booking_status', 'booked_at'], 'shopee_bookings_user_status_booked_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropIndex('orders_user_channel_status_created_index');
            $t->dropIndex('orders_user_channel_courier_index');
        });
        Schema::table('shopee_bookings', function (Blueprint $t) {
            $t->dropIndex('shopee_bookings_user_status_booked_index');
        });
    }
};

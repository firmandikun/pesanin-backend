<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Data tambahan untuk upload ke Shopee: kategori, merek, spesifikasi, varian, kondisi, pre-order.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collected_products', function (Blueprint $t) {
            $t->json('meta')->nullable()->after('images');
        });
    }

    public function down(): void
    {
        Schema::table('collected_products', function (Blueprint $t) {
            $t->dropColumn('meta');
        });
    }
};

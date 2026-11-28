<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** TikTok Shop (platform = 'tiktok'): API calls address a shop by its cipher; one seller authorisation can cover several shops. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_shops', function (Blueprint $table) {
            $table->string('shop_cipher', 191)->nullable()->after('shop_id');
            $table->string('shop_code', 40)->nullable()->after('shop_cipher');
            $table->string('seller_type', 20)->nullable()->after('shop_code');
            $table->string('open_id', 100)->nullable()->after('seller_type')->index();
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_shops', function (Blueprint $table) {
            $table->dropIndex(['open_id']);
            $table->dropColumn(['shop_cipher', 'shop_code', 'seller_type', 'open_id']);
        });
    }
};

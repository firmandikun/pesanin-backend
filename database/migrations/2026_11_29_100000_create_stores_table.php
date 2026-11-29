<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Toko Online: one storefront per seller (template + theme + sections), with a cart. Cart orders keep every line in
 * orders.items (same shape as Shopee orders) and remember which store they came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stores', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('slug', 60)->unique();
            $t->string('name', 120);
            $t->string('template', 30)->default('umum');
            $t->json('theme')->nullable();
            $t->json('sections')->nullable();
            $t->json('settings')->nullable();
            $t->boolean('is_published')->default(false);
            $t->unsignedBigInteger('views')->default(0);
            $t->timestamps();
        });

        Schema::table('orders', function (Blueprint $t) {
            $t->foreignId('store_id')->nullable()->after('product_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('store_id');
        });
        Schema::dropIfExists('stores');
    }
};

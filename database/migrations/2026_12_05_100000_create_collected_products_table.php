<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Kotak Koleksi (seperti BigSeller): produk yang dikoleksi dari halaman supplier lewat extension,
// diedit/diatur harganya di Pesanin, lalu diterbitkan ke Shopee.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collected_products', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('source_url', 1000);
            $t->string('source_hash', 64);
            $t->string('source_site', 100)->nullable();
            $t->string('name', 255);
            $t->text('description')->nullable();
            $t->unsignedBigInteger('cost_price')->default(0);
            $t->unsignedBigInteger('price')->default(0);
            $t->unsignedInteger('stock')->default(0);
            $t->unsignedInteger('weight')->default(500);
            $t->string('sku', 100)->nullable();
            $t->json('images')->nullable();
            $t->string('status', 20)->default('draft'); // draft | published
            $t->json('published')->nullable(); // [{shop_id, shop_name, item_id, at}]
            $t->timestamps();
            $t->unique(['user_id', 'source_hash']);
            $t->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collected_products');
    }
};

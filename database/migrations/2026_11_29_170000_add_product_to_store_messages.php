<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A store chat message asked from a product page carries that product (snapshot: name, image, price, variant). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_messages', fn (Blueprint $t) => $t->json('product')->nullable()->after('image'));
    }

    public function down(): void
    {
        Schema::table('store_messages', fn (Blueprint $t) => $t->dropColumn('product'));
    }
};

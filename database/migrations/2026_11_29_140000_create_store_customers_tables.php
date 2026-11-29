<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Toko Online buyer accounts: a buyer signs up in one store (phone + password), sees the orders placed while signed in,
 * and chats with the store. The chat shows in the seller's Pesanin inbox (channel "store").
 * Buyer tokens are their own table, never Sanctum: a buyer token must not open the seller API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_customers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('phone', 30);
            $t->string('email', 150)->nullable();
            $t->string('password');
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
            $t->unique(['store_id', 'phone']);
        });
        Schema::create('store_customer_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_customer_id')->constrained()->cascadeOnDelete();
            $t->string('token', 64)->unique();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('store_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->foreignId('store_customer_id')->constrained()->cascadeOnDelete();
            $t->string('direction', 3); // in = from the buyer, out = from the seller
            $t->text('text');
            $t->string('author', 120)->nullable();
            $t->boolean('read')->default(false);
            $t->timestamps();
            $t->index(['store_customer_id', 'id']);
            $t->index(['user_id', 'created_at']);
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->foreignId('store_customer_id')->nullable()->after('store_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropConstrainedForeignId('store_customer_id'));
        Schema::dropIfExists('store_messages');
        Schema::dropIfExists('store_customer_tokens');
        Schema::dropIfExists('store_customers');
    }
};

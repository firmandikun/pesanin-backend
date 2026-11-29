<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Toko Online buyers: "Lupa kata sandi" (code by email, or the buyer sends a code from their own WhatsApp to the
 * store's WhatsApp, which also proves the number is theirs) and images in the store chat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_password_resets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_customer_id')->constrained()->cascadeOnDelete();
            $t->string('request_key', 64)->unique(); // sha256 of the secret the buyer's browser holds
            $t->string('channel', 10);               // email | whatsapp
            $t->string('code', 64);                  // sha256 of the 6-digit code
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('verified_at')->nullable();
            $t->timestamp('used_at')->nullable();
            $t->timestamp('expires_at');
            $t->timestamps();
        });
        Schema::table('store_messages', function (Blueprint $t) {
            $t->string('image', 300)->nullable()->after('text');
            $t->text('text')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('store_messages', fn (Blueprint $t) => $t->dropColumn('image'));
        Schema::dropIfExists('store_password_resets');
    }
};

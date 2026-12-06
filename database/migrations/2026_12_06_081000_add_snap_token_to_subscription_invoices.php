<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Midtrans Snap token of a subscription invoice: the billing page opens the payment popup with it (valid 24 h).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_invoices', fn (Blueprint $t) => $t->string('snap_token', 100)->nullable()->after('payment_url'));
    }

    public function down(): void
    {
        Schema::table('subscription_invoices', fn (Blueprint $t) => $t->dropColumn('snap_token'));
    }
};

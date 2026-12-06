<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Target penjualan bulanan (Dashboard → Target bulan ini): omzet and/or net profit for the whole business.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_targets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->char('month', 7); // YYYY-MM, WIB calendar month
            $t->unsignedBigInteger('revenue_target')->nullable();
            $t->unsignedBigInteger('profit_target')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_targets');
    }
};

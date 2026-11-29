<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopee_ad_campaigns', function (Blueprint $t) {
            $t->text('name')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('shopee_ad_campaigns', function (Blueprint $t) {
            $t->string('name')->nullable()->change();
        });
    }
};

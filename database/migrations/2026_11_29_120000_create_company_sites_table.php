<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Web Company: a seller's company-profile website (template + theme + page blocks), separate from landing pages. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_sites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('slug', 60)->unique();
            $t->string('name', 120);
            $t->string('template', 30)->default('kosong');
            $t->json('theme')->nullable();
            $t->json('sections')->nullable();
            $t->json('settings')->nullable();
            $t->boolean('is_published')->default(false);
            $t->unsignedBigInteger('views')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_sites');
    }
};

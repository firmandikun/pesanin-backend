<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per Shopee user authorised on the "pesanin video" app (a seller authorises each shop's user).
        Schema::create('shopee_video_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('marketplace_shop_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('shopee_user_id');
            $table->unsignedBigInteger('shop_id')->nullable();
            $table->text('access_token');
            $table->text('refresh_token');
            $table->timestamp('access_expires_at')->nullable();
            $table->timestamp('refresh_expires_at')->nullable();
            $table->string('status', 15)->default('active'); // active | expired
            $table->string('last_error')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'shopee_user_id']);
        });

        Schema::create('shopee_videos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('marketplace_shop_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('shopee_video_account_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('item_id')->nullable();
            $table->string('title');
            $table->string('template', 20);
            $table->json('spec');           // texts and image urls the video is rendered from
            $table->string('status', 15)->default('queued')->index(); // queued|rendering|ready|uploading|draft|scheduled|posted|failed
            $table->string('file_path')->nullable();
            $table->unsignedInteger('duration')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('video_upload_id')->nullable();
            $table->string('cover_url', 500)->nullable();
            $table->string('caption', 150)->nullable();
            $table->json('linked_item_ids')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopee_videos');
        Schema::dropIfExists('shopee_video_accounts');
    }
};

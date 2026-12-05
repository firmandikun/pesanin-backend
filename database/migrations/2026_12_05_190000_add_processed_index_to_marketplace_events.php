<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// shopee:push-process (every 5 s) and shopee:queue-check (every 5 min) look up waiting events
// (processed_at IS NULL, oldest created_at first); without an index both scan the whole table.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_events', fn (Blueprint $t) => $t->index(['processed_at', 'created_at'], 'marketplace_events_processed_created_idx'));
    }

    public function down(): void
    {
        Schema::table('marketplace_events', fn (Blueprint $t) => $t->dropIndex('marketplace_events_processed_created_idx'));
    }
};

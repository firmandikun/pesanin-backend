<?php

use App\Support\Shopee\DeletedListings;
use Illuminate\Database\Migrations\Migration;

/**
 * Products already deleted by the seller in Shopee (SELLER_DELETE) were still listed in Pesanin; remove them now.
 * Their HPP is copied onto the past orders first, so laba bersih does not change.
 */
return new class extends Migration
{
    public function up(): void
    {
        DeletedListings::purgeAll();
    }

    public function down(): void
    {
        // Removed listings come back on the next product sync only if they exist again in Shopee.
    }
};

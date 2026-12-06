<?php

use App\Models\PlatformSetting;
use App\Support\Plans;
use Illuminate\Database\Migrations\Migration;

/**
 * Feature lists of the paid Seller Shopee plans, ending with "Dan lain-lainnya" (6 Dec 2026), written into plans_v2 so the database holds
 * the copy the website and the billing page show. A plan whose copy was already edited in Console → Paket & Fitur
 * keeps that edit.
 */
return new class extends Migration
{
    public function up(): void
    {
        $over = PlatformSetting::read('plans_v2', []) ?: [];
        foreach (['starter', 'bisnis', 'pro'] as $id) {
            if (! empty($over['marketplace'][$id]['features'])) {
                continue;
            }
            $default = Plans::CATALOG['marketplace'][$id];
            $over['marketplace'][$id] = array_merge($over['marketplace'][$id] ?? [], ['desc' => $default['desc'], 'features' => $default['features']]);
        }
        PlatformSetting::write('plans_v2', $over);
    }

    public function down(): void
    {
        // Copy is business data: change it in Console → Paket & Fitur.
    }
};

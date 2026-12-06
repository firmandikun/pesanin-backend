<?php

use App\Models\PlatformSetting;
use App\Support\Plans;
use Illuminate\Database\Migrations\Migration;

/**
 * Seller Shopee price list of 6 Dec 2026 (Starter Rp149.000, Bisnis Rp289.000, Pro Rp439.000 per month; Pro with
 * 10 shops & 10 team members), written into plans_v2 so the database, not the code, holds the live prices. Other
 * overrides made in Console → Paket & Fitur (names, other quotas, the social track) are kept. Existing paid
 * invoices are untouched; the new prices apply to new invoices.
 */
return new class extends Migration
{
    public function up(): void
    {
        $over = PlatformSetting::read('plans_v2', []) ?: [];
        foreach (['starter', 'bisnis', 'pro'] as $id) {
            $default = Plans::CATALOG['marketplace'][$id];
            $over['marketplace'][$id] = array_merge($over['marketplace'][$id] ?? [], ['monthly' => $default['monthly']]);
            if ($id === 'pro') {
                $over['marketplace'][$id]['limits'] = array_merge($over['marketplace'][$id]['limits'] ?? [], [
                    'shops' => $default['limits']['shops'], 'team' => $default['limits']['team'],
                ]);
            }
        }
        PlatformSetting::write('plans_v2', $over);
    }

    public function down(): void
    {
        // Prices are business data: to go back, set them again in Console → Paket & Fitur.
    }
};

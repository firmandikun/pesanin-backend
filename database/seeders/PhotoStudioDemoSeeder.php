<?php

namespace Database\Seeders;

use App\Models\MarketplaceListing;
use App\Models\MarketplaceShop;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Satu produk contoh di toko Shopee contoh (is_demo) untuk mencoba Studio Foto Produk di lokal.
 * php artisan db:seed --class=PhotoStudioDemoSeeder   (aman dijalankan ulang)
 * Email akun bisa diganti: PHOTO_DEMO_EMAIL=nama@contoh.id php artisan db:seed --class=PhotoStudioDemoSeeder
 */
class PhotoStudioDemoSeeder extends Seeder
{
    public function run(): void
    {
        $email = env('PHOTO_DEMO_EMAIL', 'admin@pesanin.id');
        $user = User::where('email', $email)->first();
        if (! $user) {
            $this->command?->error("Akun {$email} belum ada. Jalankan dulu: php artisan db:seed --class=AccountsSeeder");

            return;
        }

        $shop = MarketplaceShop::firstOrCreate(
            ['user_id' => $user->id, 'platform' => 'shopee', 'is_demo' => true],
            [
                'shop_id' => 900000000 + $user->id * 10,
                'shop_name' => 'Contoh: '.($user->store_name ?: 'Toko').' Official Shop',
                'status' => 'active', 'products_synced_at' => now(), 'orders_synced_at' => now(),
            ]
        );

        MarketplaceListing::updateOrCreate(
            ['user_id' => $user->id, 'marketplace_shop_id' => $shop->id, 'item_id' => 2299000001, 'model_id' => 0],
            [
                'name' => 'Toner Lemon Brightening 100ml',
                'sku' => 'DEMO-TONER-01', 'price' => 59000, 'stock' => 48, 'status' => 'NORMAL',
                // Foto lokal dari frontend/public, jadi tidak perlu koneksi ke Shopee.
                'image' => '/store-templates/products/toner-lemon.jpg',
            ]
        );

        $this->command?->info("Produk contoh ditambahkan untuk {$email} di toko \"{$shop->shop_name}\".");
    }
}

<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** marketplace:sync-shop (run per shop by the Go scheduler) and the SHOPEE_SYNC_WORKER=go no-op. */
class MarketplaceSyncShopTest extends TestCase
{
    use RefreshDatabase;

    private function shop(): MarketplaceShop
    {
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);

        return MarketplaceShop::create(['user_id' => User::factory()->create()->id, 'platform' => 'shopee', 'shop_id' => 77, 'shop_name' => 'T', 'status' => 'active',
            'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(30)]);
    }

    public function test_sync_shop_runs_products_for_one_shop(): void
    {
        $shop = $this->shop();
        Http::fake(['*' => Http::response(['response' => ['item' => [], 'has_next_page' => false, 'total_count' => 0]])]);
        $this->artisan("marketplace:sync-shop {$shop->id} --what=products")->assertSuccessful();
        $this->assertNotNull($shop->fresh()->products_synced_at);
        $this->artisan('marketplace:sync-shop 999 --what=products')->assertFailed();
    }

    public function test_scheduled_sync_is_noop_when_go_runs_it(): void
    {
        $shop = $this->shop();
        config(['services.shopee.sync_worker' => 'go']);
        Http::fake();
        $this->artisan('marketplace:sync --what=products')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertNull($shop->fresh()->products_synced_at);
        $this->artisan('marketplace:ads-guard')->assertSuccessful();
    }
}

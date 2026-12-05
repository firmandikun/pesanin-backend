<?php

namespace Tests\Feature;

use App\Jobs\SyncShopeeShopOrders;
use App\Models\MarketplaceShop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** "Sinkronkan pesanan": queued off the web request, one job per shop at a time, status polled by the page. */
class ShopeeBackgroundSyncTest extends TestCase
{
    use RefreshDatabase;

    private function shop(User $user): MarketplaceShop
    {
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);

        return MarketplaceShop::create([
            'user_id' => $user->id, 'platform' => 'shopee', 'shop_id' => 7770001, 'shop_name' => 'Glow', 'status' => 'active',
            'access_token' => 'tok', 'refresh_token' => 'ref', 'access_expires_at' => now()->addHours(3), 'orders_synced_at' => now()->subHour(),
        ]);
    }

    public function test_button_queues_one_job_and_reports_status(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $shop = $this->shop($user);

        $this->postJson("/api/marketplace/shops/{$shop->id}/sync", ['what' => 'orders', 'background' => true])
            ->assertOk()->assertJsonPath('queued', true)->assertJsonPath('state.status', 'queued');
        // Clicking again while it waits doesn't queue a second job.
        $this->postJson("/api/marketplace/shops/{$shop->id}/sync", ['what' => 'orders', 'background' => true])->assertOk();
        Queue::assertPushedOn('shopee-sync', SyncShopeeShopOrders::class);
        Queue::assertPushed(SyncShopeeShopOrders::class, 1);

        $this->getJson("/api/marketplace/shops/sync-status?ids={$shop->id}")->assertOk()->assertJsonPath("shops.{$shop->id}.status", 'queued');

        // Another seller's shop is never reported.
        $other = MarketplaceShop::create(['user_id' => User::factory()->create()->id, 'platform' => 'shopee', 'shop_id' => 7770002, 'shop_name' => 'X', 'status' => 'active']);
        $this->getJson("/api/marketplace/shops/sync-status?ids={$other->id}")->assertOk()->assertJsonMissingPath("shops.{$other->id}");
    }

    public function test_job_records_done_and_a_stale_queue_is_reported(): void
    {
        $user = User::factory()->create();
        $shop = $this->shop($user);
        Http::fake(['*' => Http::response(['response' => ['order_list' => [], 'booking_list' => [], 'more' => false]])]);

        (new SyncShopeeShopOrders($shop->id))->handle();
        $this->assertSame('done', SyncShopeeShopOrders::status($shop->id)['status']);

        // Queued 5 minutes ago and never picked up: the page is told the queue worker isn't running.
        cache()->put(SyncShopeeShopOrders::key($shop->id), ['status' => 'queued', 'at' => now()->subMinutes(5)->toIso8601String()], 600);
        $this->assertSame('failed', SyncShopeeShopOrders::status($shop->id)['status']);
    }
}

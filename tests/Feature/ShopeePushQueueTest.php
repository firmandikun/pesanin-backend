<?php

namespace Tests\Feature;

use App\Models\MarketplaceEvent;
use App\Models\MarketplaceShop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Shopee Live Push: the controller still applies events inline; events stored by the Go receiver are applied by shopee:push-process, once. */
class ShopeePushQueueTest extends TestCase
{
    use RefreshDatabase;

    private function shop(): MarketplaceShop
    {
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k', 'services.shopee.push_key' => 'pushkey', 'services.shopee.push_url' => 'https://pesaninn.my.id/api/shopee/push']);
        $user = User::factory()->create();

        return MarketplaceShop::create([
            'user_id' => $user->id, 'platform' => 'shopee', 'shop_id' => 5550001, 'shop_name' => 'Glow', 'status' => 'active',
            'access_token' => 'tok', 'refresh_token' => 'ref', 'access_expires_at' => now()->addHours(3),
        ]);
    }

    private function detailCalls(): int
    {
        return collect(Http::recorded())->filter(fn ($r) => str_contains($r[0]->url(), '/order/get_order_detail'))->count();
    }

    public function test_controller_applies_event_inline(): void
    {
        $this->shop();
        Http::fake(['*' => Http::response(['response' => ['order_list' => []]])]);
        $body = json_encode(['shop_id' => 5550001, 'code' => 3, 'data' => ['ordersn' => 'SN1', 'status' => 'READY_TO_SHIP']]);
        $sig = hash_hmac('sha256', 'https://pesaninn.my.id/api/shopee/push|'.$body, 'pushkey');

        $this->call('POST', '/api/shopee/push', [], [], [], ['HTTP_AUTHORIZATION' => $sig, 'CONTENT_TYPE' => 'application/json'], $body)->assertOk()->assertJson(['ok' => true]);

        $event = MarketplaceEvent::sole();
        $this->assertNotNull($event->processed_at);
        $this->assertSame(1, $this->detailCalls());

        // Already applied: the command leaves it alone.
        $this->artisan('shopee:push-process --seconds=5')->assertSuccessful();
        $this->assertSame(1, $this->detailCalls());
    }

    public function test_bad_signature_is_rejected(): void
    {
        $this->shop();
        $this->call('POST', '/api/shopee/push', [], [], [], ['HTTP_AUTHORIZATION' => 'nope', 'CONTENT_TYPE' => 'application/json'], '{"shop_id":5550001,"code":3}')->assertStatus(401);
        $this->assertSame(0, MarketplaceEvent::count());
    }

    public function test_command_applies_stored_events_once(): void
    {
        $shop = $this->shop();
        Http::fake(['*' => Http::response(['response' => ['order_list' => []]])]);
        // As stored by the Go receiver: payload only, not processed yet.
        $pending = MarketplaceEvent::create(['platform' => 'shopee', 'shop_id' => 5550001, 'code' => 3, 'payload' => ['shop_id' => 5550001, 'code' => 3, 'data' => ['ordersn' => 'SN2']]]);
        $revoked = MarketplaceEvent::create(['platform' => 'shopee', 'shop_id' => 5550001, 'code' => 2, 'payload' => ['shop_id' => 5550001, 'code' => 2]]);
        $old = MarketplaceEvent::create(['platform' => 'shopee', 'shop_id' => 5550001, 'code' => 3, 'payload' => ['shop_id' => 5550001, 'code' => 3, 'data' => ['ordersn' => 'OLD']]]);
        $old->forceFill(['created_at' => now()->subDays(3)])->save();

        $this->artisan('shopee:push-process --seconds=5')->assertSuccessful();

        $this->assertNotNull($pending->fresh()->processed_at);
        $this->assertNotNull($revoked->fresh()->processed_at);
        $this->assertNotNull($old->fresh()->processed_at, 'events older than a day are marked processed (skipped), so model:prune can delete them');
        $this->assertSame('disconnected', $shop->fresh()->status);
        $this->assertSame(1, $this->detailCalls());

        $this->artisan('shopee:push-process --seconds=5')->assertSuccessful();
        $this->assertSame(1, $this->detailCalls(), 'each event is applied once');
    }

    public function test_go_sync_detail_is_applied_without_api_call(): void
    {
        $shop = $this->shop();
        Http::fake(['*' => Http::response(['response' => ['order_list' => [], 'booking_list' => [], 'more' => false]])]);
        $detail = ['order_sn' => 'GO1', 'order_status' => 'READY_TO_SHIP', 'create_time' => now()->timestamp, 'update_time' => now()->timestamp,
            'buyer_username' => 'budi', 'total_amount' => 50000, 'item_list' => [['item_id' => 1, 'model_id' => 0, 'item_name' => 'Kaos', 'model_quantity_purchased' => 1, 'model_discounted_price' => 50000]]];
        MarketplaceEvent::create(['platform' => 'shopee', 'shop_id' => 5550001, 'code' => 1000, 'payload' => ['shop_id' => 5550001, 'code' => 1000, 'data' => ['ordersn' => 'GO1'], 'detail' => $detail]]);

        $this->artisan('shopee:push-process --seconds=5')->assertSuccessful();

        $this->assertSame('READY_TO_SHIP', \App\Models\Order::where('marketplace_shop_id', $shop->id)->where('external_order_sn', 'GO1')->value('external_status'));
        $this->assertSame(0, $this->detailCalls());
    }

    public function test_recent_skips_orders_when_go_worker_polls_them(): void
    {
        $shop = $this->shop();
        config(['services.shopee.sync_worker' => 'go']);
        Http::fake(['*' => Http::response(['response' => ['order_list' => [], 'booking_list' => [], 'more' => false]])]);
        (new \App\Support\Shopee\ShopeeSync)->recent($shop);
        $this->assertCount(0, Http::recorded());

        // Hourly: a shop synced before only gets bookings/returns/settle here; first sync stays fully in Laravel.
        $shop->update(['orders_synced_at' => now()->subHour()]);
        (new \App\Support\Shopee\ShopeeSync)->orders($shop->fresh());
        $this->assertFalse(collect(Http::recorded())->contains(fn ($r) => str_contains($r[0]->url(), '/order/get_order_list')));
        $this->assertTrue(collect(Http::recorded())->contains(fn ($r) => str_contains($r[0]->url(), '/order/get_booking_list')));
    }

    public function test_only_newest_go_sync_snapshot_per_order_is_applied(): void
    {
        $shop = $this->shop();
        Http::fake(['*' => Http::response(['response' => ['order_list' => [], 'booking_list' => [], 'more' => false]])]);
        $detail = fn (string $status) => ['order_sn' => 'GO7', 'order_status' => $status, 'create_time' => now()->timestamp, 'update_time' => now()->timestamp,
            'buyer_username' => 'budi', 'total_amount' => 50000, 'item_list' => [['item_id' => 1, 'model_id' => 0, 'item_name' => 'Kaos', 'model_quantity_purchased' => 1, 'model_discounted_price' => 50000]]];
        $snap = fn (string $status) => MarketplaceEvent::create(['platform' => 'shopee', 'shop_id' => 5550001, 'code' => 1000,
            'payload' => ['shop_id' => 5550001, 'code' => 1000, 'source' => 'go-sync', 'data' => ['ordersn' => 'GO7'], 'detail' => $detail($status)]]);
        $first = $snap('READY_TO_SHIP');
        $second = $snap('PROCESSED');
        $latest = $snap('SHIPPED');
        // A Live Push event for the same order is never skipped by supersede().
        $live = MarketplaceEvent::create(['platform' => 'shopee', 'shop_id' => 5550001, 'code' => 3, 'payload' => ['shop_id' => 5550001, 'code' => 3, 'data' => ['ordersn' => 'GO7']]]);

        $this->assertSame(2, (new \App\Support\Shopee\ShopeePush)->supersede());
        $this->assertNotNull($first->fresh()->processed_at);
        $this->assertNotNull($second->fresh()->processed_at);
        $this->assertNull($latest->fresh()->processed_at);
        $this->assertNull($live->fresh()->processed_at);

        $this->artisan('shopee:push-process --seconds=5')->assertSuccessful();
        $this->assertNotNull($latest->fresh()->processed_at);
        $this->assertNotNull($live->fresh()->processed_at);
        $this->assertSame('SHIPPED', \App\Models\Order::where('marketplace_shop_id', $shop->id)->where('external_order_sn', 'GO7')->value('external_status'));
    }

    public function test_go_sync_booking_detail_is_applied(): void
    {
        $shop = $this->shop();
        Http::fake(['*' => Http::response(['response' => []])]);
        MarketplaceEvent::create(['platform' => 'shopee', 'shop_id' => 5550001, 'code' => 1000, 'payload' => ['shop_id' => 5550001, 'code' => 1000, 'data' => ['booking_sn' => 'BK9'],
            'booking_detail' => ['booking_sn' => 'BK9', 'booking_status' => 'READY_TO_SHIP', 'item_list' => [['item_id' => 1, 'item_name' => 'Kaos', 'model_quantity' => 2]]]]]);
        $this->artisan('shopee:push-process --seconds=5')->assertSuccessful();
        $this->assertSame('READY_TO_SHIP', \App\Models\ShopeeBooking::where('marketplace_shop_id', $shop->id)->where('booking_sn', 'BK9')->value('booking_status'));
        $this->assertFalse(collect(Http::recorded())->contains(fn ($r) => str_contains($r[0]->url(), 'get_booking_detail')));
    }

    public function test_failure_is_recorded_and_not_retried(): void
    {
        $this->shop();
        Http::fake(['*' => Http::response(['error' => 'error_auth', 'message' => 'Invalid access_token'], 403)]);
        $event = MarketplaceEvent::create(['platform' => 'shopee', 'shop_id' => 5550001, 'code' => 3, 'payload' => ['shop_id' => 5550001, 'code' => 3, 'data' => ['ordersn' => 'SN3']]]);

        $this->artisan('shopee:push-process --seconds=5')->assertSuccessful();
        $this->assertNotNull($event->fresh()->error);

        $calls = count(Http::recorded());
        $this->artisan('shopee:push-process --seconds=5')->assertSuccessful();
        $this->assertSame($calls, count(Http::recorded()));
    }
}

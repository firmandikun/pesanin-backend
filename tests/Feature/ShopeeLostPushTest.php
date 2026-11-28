<?php

namespace Tests\Feature;

use App\Models\MarketplaceEvent;
use App\Models\MarketplaceShop;
use App\Models\User;
use App\Support\Shopee\ShopeePush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Lost Live Push messages (v2.push.get_lost_push_message) become normal events, then get confirmed to Shopee. */
class ShopeeLostPushTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);
    }

    private function msg(string $sn, string $status): array
    {
        return ['shop_id' => 727720655, 'code' => 3, 'timestamp' => 1660123127,
            'data' => json_encode(['data' => ['items' => [], 'ordersn' => $sn, 'status' => $status, 'update_time' => 1660123127], 'shop_id' => 727720655, 'code' => 3, 'timestamp' => 1660123127])];
    }

    public function test_lost_messages_are_stored_paged_and_confirmed(): void
    {
        Http::fake([
            '*/api/v2/push/get_lost_push_message*' => Http::sequence()
                ->push(['error' => '-', 'message' => '-', 'response' => ['push_message_list' => [$this->msg('SN1', 'PROCESSED'), $this->msg('SN2', 'SHIPPED')], 'has_next_page' => true, 'last_message_id' => 100]])
                ->push(['error' => '', 'response' => ['push_message_list' => [$this->msg('SN3', 'COMPLETED')], 'has_next_page' => false, 'last_message_id' => 101]]),
            '*/api/v2/push/confirm_consumed_lost_push_message*' => Http::response(['error' => '-', 'message' => '-']),
        ]);

        $this->assertSame(3, (new ShopeePush)->recoverLost());

        $events = MarketplaceEvent::orderBy('id')->get();
        $this->assertSame(['SN1', 'SN2', 'SN3'], $events->map(fn ($e) => $e->payload['data']['ordersn'])->all());
        $this->assertSame([3, 3, 3], $events->pluck('code')->all());
        $this->assertSame(727720655, (int) $events[0]->shop_id);
        $this->assertTrue($events[0]->payload['recovered']);
        $this->assertNull($events[0]->processed_at); // drain() / shopee:push-process applies them

        $confirmed = collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'confirm_consumed'))->map(fn ($p) => $p[0]['last_message_id'])->values()->all();
        $this->assertSame([100, 101], $confirmed);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'get_lost_push_message') && $r->method() === 'GET'
            && str_contains($r->url(), 'partner_id=1') && str_contains($r->url(), 'sign=') && ! str_contains($r->url(), 'shop_id='));
    }

    public function test_recovered_event_updates_the_order_through_the_normal_push_path(): void
    {
        $user = User::factory()->create();
        $shop = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => 727720655, 'shop_name' => 'T', 'status' => 'active', 'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(30)]);
        $shop->user_id = $user->id;
        $shop->save();
        Http::fake([
            '*/api/v2/push/get_lost_push_message*' => Http::response(['response' => ['push_message_list' => [$this->msg('SN1', 'PROCESSED')], 'has_next_page' => false, 'last_message_id' => 5]]),
            '*/api/v2/push/confirm_consumed_lost_push_message*' => Http::response([]),
            '*/api/v2/order/get_order_detail*' => Http::response(['response' => ['order_list' => [['order_sn' => 'SN1', 'order_status' => 'PROCESSED', 'item_list' => [], 'create_time' => time()]]]]),
            '*' => Http::response(['response' => []]),
        ]);

        (new ShopeePush)->recoverLost();
        (new ShopeePush)->drain(5);

        $this->assertSame('PROCESSED', $user->orders()->where('external_order_sn', 'SN1')->value('external_status'));
        $this->assertNotNull(MarketplaceEvent::first()->processed_at);
    }

    public function test_nothing_is_confirmed_when_no_messages_and_errors_are_reported(): void
    {
        Http::fake(['*/api/v2/push/get_lost_push_message*' => Http::response(['response' => ['push_message_list' => [], 'has_next_page' => false]])]);
        $this->assertSame(0, (new ShopeePush)->recoverLost());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'confirm_consumed'));

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response(['error' => 'error_auth', 'message' => 'Invalid partner_id'])]);
        $this->artisan('shopee:push-recover')->expectsOutputToContain('Invalid partner_id')->assertFailed();
        $this->assertSame(0, MarketplaceEvent::count());
    }
}

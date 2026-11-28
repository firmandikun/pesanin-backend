<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\User;
use App\Support\Shopee\ShopeeSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** v2.order.search_package_list: feeds mass shipping (warehouse + split parcels) and keeps "Perlu Dikirim" in step. */
class ShopeePackageListTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MarketplaceShop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);
        $this->user = User::factory()->create();
        $this->shop = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'T', 'status' => 'active', 'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(30)]);
        $this->shop->user_id = $this->user->id;
        $this->shop->save();
    }

    private function order(string $sn, string $status = 'READY_TO_SHIP')
    {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['response' => []])]);
        $o = (new ShopeeSync)->upsertOrder($this->shop, ['order_sn' => $sn, 'order_status' => $status, 'item_list' => [], 'create_time' => time()]);
        Http::swap(new Factory);

        return $o;
    }

    private function pkg(string $sn, string $number, int $channel = 80003, string $loc = 'IDW1'): array
    {
        return ['order_sn' => $sn, 'package_number' => $number, 'logistics_channel_id' => $channel, 'product_location_id' => $loc];
    }

    public function test_mass_ship_uses_package_list_with_warehouse_and_sends_split_parcels_one_by_one(): void
    {
        $a = $this->order('SN1');
        $b = $this->order('SN2');
        $split = $this->order('SN3');
        $pickup = ['address_list' => [['address_id' => 9, 'time_slot_list' => [['pickup_time_id' => 'T1']]]]];
        Http::fake([
            '*/api/v2/order/search_package_list*' => Http::response(['response' => ['packages_list' => [
                $this->pkg('SN1', 'P1'), $this->pkg('SN2', 'P2'), $this->pkg('SN3', 'P3a'), $this->pkg('SN3', 'P3b'), $this->pkg('OTHER', 'PX'),
            ], 'pagination' => ['more' => false, 'next_cursor' => '']]]),
            '*/api/v2/order/get_order_detail*' => Http::response(['response' => ['order_list' => []]]),
            '*/api/v2/logistics/get_mass_shipping_parameter*' => Http::response(['response' => ['info_needed' => ['pickup' => ['address_id', 'pickup_time_id']], 'pickup' => $pickup]]),
            '*/api/v2/logistics/mass_ship_order*' => Http::response(['response' => ['success_list' => [['package_number' => 'P1'], ['package_number' => 'P2']]]]),
            '*/api/v2/logistics/get_mass_tracking_number*' => Http::response(['response' => ['success_list' => []]]),
            '*/api/v2/logistics/get_shipping_parameter*' => Http::response(['response' => ['info_needed' => ['pickup' => ['address_id', 'pickup_time_id']], 'pickup' => $pickup]]),
            '*/api/v2/logistics/ship_order*' => Http::response(['response' => []]),
            '*/api/v2/logistics/get_tracking_number*' => Http::response(['response' => []]),
        ]);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/labels/shopee/ship', ['items' => array_map(fn ($o) => ['order_id' => $o->id, 'method' => 'pickup'], [$a, $b, $split])])
            ->assertOk()->assertJsonCount(3, 'shipped');

        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'search_package_list') && $r['filter'] === ['package_status' => 2]);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'mass_ship_order')
            && array_column($r['package_list'], 'package_number') === ['P1', 'P2'] && $r['product_location_id'] === 'IDW1' && $r['logistics_channel_id'] === 80003);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), '/logistics/ship_order') && $r['order_sn'] === 'SN3');
    }

    public function test_reconcile_adds_missing_and_refreshes_stale_ready_to_ship_orders(): void
    {
        $this->order('SN1');                 // still to ship on Shopee
        $stale = $this->order('SN2');        // arranged in Seller Centre, push missed
        $this->order('SN9', 'SHIPPED');      // not involved
        Http::fake([
            '*/api/v2/order/search_package_list*' => Http::response(['response' => ['packages_list' => [$this->pkg('SN1', 'P1'), $this->pkg('SN5', 'P5')], 'pagination' => ['more' => false]]]),
            '*/api/v2/order/get_order_detail*' => Http::response(['response' => ['order_list' => [
                ['order_sn' => 'SN5', 'order_status' => 'READY_TO_SHIP', 'item_list' => [], 'create_time' => time()],
                ['order_sn' => 'SN2', 'order_status' => 'PROCESSED', 'item_list' => [], 'create_time' => time()],
            ]]]),
            '*' => Http::response(['response' => []]),
        ]);

        $this->assertSame(['missing' => 1, 'stale' => 1], (new ShopeeSync)->reconcileToShip($this->shop));

        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'get_order_detail') && str_contains(urldecode($r->url()), 'SN5,SN2'));
        $this->assertSame('PROCESSED', $stale->fresh()->external_status);
        $this->assertSame('READY_TO_SHIP', $this->user->orders()->where('external_order_sn', 'SN5')->value('external_status'));
    }

    public function test_incomplete_package_list_does_not_mark_orders_stale(): void
    {
        $this->order('SN1');
        Http::fake([
            '*/api/v2/order/search_package_list*' => Http::response(['response' => ['packages_list' => [$this->pkg('SN7', 'P7')], 'pagination' => ['more' => true, 'next_cursor' => 'c']]]),
            '*' => Http::response(['response' => ['order_list' => []]]),
        ]);

        $r = (new ShopeeSync)->reconcileToShip($this->shop);
        $this->assertSame(0, $r['stale']);
    }
}

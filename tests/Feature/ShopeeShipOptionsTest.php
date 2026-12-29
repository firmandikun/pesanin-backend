<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\User;
use App\Support\Shopee\ShopeeSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** "Atur pengiriman" options: one Shopee call per shop + courier, fetched concurrently, every order filled. */
class ShopeeShipOptionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_options_call_shopee_once_per_shop_and_courier_and_fill_every_order(): void
    {
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);
        $user = User::factory()->create();
        $shops = [];
        foreach ([1, 2] as $n) {
            $s = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => $n, 'shop_name' => "Toko {$n}", 'status' => 'active', 'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(30)]);
            $s->user_id = $user->id;
            $s->save();
            $shops[$n] = $s;
        }
        Http::fake(['*' => Http::response(['response' => []])]);
        $ids = [];
        $i = 0;
        // 2 shops × 2 couriers × 5 orders = 20 orders → 4 Shopee calls.
        foreach ($shops as $shop) {
            foreach (['SPX Hemat', 'J&T Express'] as $courier) {
                for ($k = 0; $k < 5; $k++) {
                    $o = (new ShopeeSync)->upsertOrder($shop, ['order_sn' => 'SN'.(++$i), 'order_status' => 'READY_TO_SHIP', 'item_list' => [], 'create_time' => time()]);
                    $o->update(['courier' => $courier]);
                    $ids[] = $o->id;
                }
            }
        }
        Http::swap(new \Illuminate\Http\Client\Factory);
        $pickup = ['address_list' => [['address_id' => 9, 'address' => 'Jl. Mawar', 'city' => 'Jogja', 'address_flag' => ['pickup_address'], 'time_slot_list' => [['pickup_time_id' => 'T1', 'date' => 1800000000]]]]];
        Http::fake(['*/api/v2/logistics/get_shipping_parameter*' => Http::response(['response' => ['info_needed' => ['pickup' => ['address_id', 'pickup_time_id'], 'dropoff' => []], 'pickup' => $pickup]])]);

        Sanctum::actingAs($user);
        $rows = $this->getJson('/api/labels/shopee/options?ids='.implode(',', $ids))->assertOk()->json('orders');

        $this->assertCount(20, $rows);
        foreach ($rows as $r) {
            $this->assertNull($r['error'], $r['code']);
            $this->assertSame(['pickup', 'dropoff'], $r['methods']);
            $this->assertSame('T1', $r['slots'][0]['id']);
        }
        Http::assertSentCount(4);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'shop_id=2') && str_contains($r->url(), 'order_sn=SN16'));
    }

    public function test_a_failing_courier_group_only_marks_its_own_orders(): void
    {
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);
        $user = User::factory()->create();
        $shop = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'T', 'status' => 'active', 'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(30)]);
        $shop->user_id = $user->id;
        $shop->save();
        Http::fake(['*' => Http::response(['response' => []])]);
        $a = (new ShopeeSync)->upsertOrder($shop, ['order_sn' => 'OK1', 'order_status' => 'READY_TO_SHIP', 'item_list' => [], 'create_time' => time()]);
        $a->update(['courier' => 'SPX Hemat']);
        $b = (new ShopeeSync)->upsertOrder($shop, ['order_sn' => 'BAD1', 'order_status' => 'READY_TO_SHIP', 'item_list' => [], 'create_time' => time()]);
        $b->update(['courier' => 'Kurir Rusak']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (ClientRequest $r) {
            return str_contains($r->url(), 'order_sn=BAD1')
                ? Http::response(['error' => 'logistics.error', 'message' => 'Channel tidak tersedia'], 200)
                : Http::response(['response' => ['info_needed' => ['dropoff' => []]]]);
        });

        Sanctum::actingAs($user);
        $rows = collect($this->getJson("/api/labels/shopee/options?ids={$a->id},{$b->id}")->assertOk()->json('orders'))->keyBy('code');

        $this->assertNull($rows['OK1']['error']);
        $this->assertSame(['dropoff'], $rows['OK1']['methods']);
        $this->assertNotNull($rows['BAD1']['error']);
    }
}

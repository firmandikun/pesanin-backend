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

/** Atur pengiriman for several Shopee orders goes through v2.logistics mass_* (one call per 50 parcels). */
class ShopeeMassShipTest extends TestCase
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

    private function order(string $sn)
    {
        Http::fake(['*' => Http::response(['response' => []])]);

        return (new ShopeeSync)->upsertOrder($this->shop, ['order_sn' => $sn, 'order_status' => 'READY_TO_SHIP', 'item_list' => [], 'create_time' => time()]);
    }

    public function test_many_orders_ship_in_one_mass_call_and_get_their_resi(): void
    {
        $a = $this->order('SN1');
        $b = $this->order('SN2');
        $c = $this->order('SN3');
        Http::swap(new \Illuminate\Http\Client\Factory);
        $pickup = ['address_list' => [['address_id' => 9, 'address_flag' => ['pickup_address'], 'time_slot_list' => [['pickup_time_id' => 'T1']]]]];
        Http::fake([
            '*/api/v2/order/get_order_detail*' => Http::response(['response' => ['order_list' => [
                ['order_sn' => 'SN1', 'package_list' => [['package_number' => 'P1', 'logistics_channel_id' => 80003]]],
                ['order_sn' => 'SN2', 'package_list' => [['package_number' => 'P2', 'logistics_channel_id' => 80003]]],
                ['order_sn' => 'SN3', 'package_list' => [['package_number' => 'P3', 'logistics_channel_id' => 80003]]],
            ]]]),
            '*/api/v2/logistics/get_mass_shipping_parameter*' => Http::response(['response' => ['info_needed' => ['pickup' => ['address_id', 'pickup_time_id']], 'pickup' => $pickup]]),
            '*/api/v2/logistics/mass_ship_order*' => Http::response(['response' => ['success_list' => [['package_number' => 'P1'], ['package_number' => 'P2']], 'fail_list' => [['package_number' => 'P3', 'fail_reason' => 'Package is not under the specified fulfilment channel']]]]),
            '*/api/v2/logistics/get_mass_tracking_number*' => Http::response(['response' => ['success_list' => [['package_number' => 'P1', 'tracking_number' => 'SPXID01'], ['package_number' => 'P2', 'tracking_number' => '']]]]),
            // P3 retried alone through the single path:
            '*/api/v2/logistics/get_shipping_parameter*' => Http::response(['response' => ['info_needed' => ['pickup' => ['address_id', 'pickup_time_id']], 'pickup' => $pickup]]),
            '*/api/v2/logistics/ship_order*' => Http::response(['response' => []]),
            '*/api/v2/logistics/get_tracking_number*' => Http::response(['response' => ['tracking_number' => 'SPXID03']]),
        ]);
        Sanctum::actingAs($this->user);

        $r = $this->postJson('/api/labels/shopee/ship', ['items' => array_map(fn ($o) => ['order_id' => $o->id, 'method' => 'pickup'], [$a, $b, $c])])->assertOk();

        $this->assertEqualsCanonicalizing([$a->code, $b->code, $c->code], $r->json('shipped'));
        $this->assertSame([], $r->json('failed'));
        Http::assertSent(fn (ClientRequest $q) => str_contains($q->url(), 'mass_ship_order')
            && array_column($q['package_list'], 'package_number') === ['P1', 'P2', 'P3']
            && $q['pickup'] == ['address_id' => 9, 'pickup_time_id' => 'T1'] && $q['logistics_channel_id'] === 80003);
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'mass_ship_order'))->count());
        $this->assertSame(['PROCESSED', 'SPXID01'], [$a->fresh()->external_status, $a->fresh()->tracking_number]);
        $this->assertSame('PROCESSED', $b->fresh()->external_status);
        $this->assertSame('SPXID03', $c->fresh()->tracking_number); // fell back to ship_order
    }

    public function test_mass_api_failure_falls_back_to_one_by_one(): void
    {
        $a = $this->order('SN1');
        $b = $this->order('SN2');
        Http::swap(new \Illuminate\Http\Client\Factory);
        $pickup = ['address_list' => [['address_id' => 9, 'time_slot_list' => [['pickup_time_id' => 'T1']]]]];
        Http::fake([
            '*/api/v2/order/get_order_detail*' => Http::response(['response' => ['order_list' => [
                ['order_sn' => 'SN1', 'package_list' => [['package_number' => 'P1', 'logistics_channel_id' => 1]]],
                ['order_sn' => 'SN2', 'package_list' => [['package_number' => 'P2', 'logistics_channel_id' => 1]]],
            ]]]),
            '*/api/v2/logistics/get_mass_shipping_parameter*' => Http::response(['error' => 'error_permission', 'message' => 'no permission']),
            '*/api/v2/logistics/get_shipping_parameter*' => Http::response(['response' => ['info_needed' => ['pickup' => ['address_id', 'pickup_time_id']], 'pickup' => $pickup]]),
            '*/api/v2/logistics/ship_order*' => Http::response(['response' => []]),
            '*/api/v2/logistics/get_tracking_number*' => Http::response(['response' => ['tracking_number' => 'X']]),
        ]);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/labels/shopee/ship', ['items' => [['order_id' => $a->id, 'method' => 'pickup'], ['order_id' => $b->id, 'method' => 'pickup']]])
            ->assertOk()->assertJsonCount(2, 'shipped');
        $this->assertSame(2, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), '/logistics/ship_order'))->count());
    }
}

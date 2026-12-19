<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Pesanan Shopee: urutkan berdasarkan SKU, nama produk, jumlah, dan jasa kirim. */
class OrderListSortTest extends TestCase
{
    use RefreshDatabase;

    public function test_shopee_orders_sort_by_sku_product_quantity_and_courier(): void
    {
        $u = User::factory()->create();
        $shop = MarketplaceShop::create(['user_id' => $u->id, 'platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'T', 'status' => 'active']);
        $make = function (string $sn, ?string $sku, string $name, int $qty, string $courier) use ($u, $shop) {
            $o = new Order(['channel' => 'shopee', 'source' => 'marketplace', 'marketplace_shop_id' => $shop->id, 'external_order_sn' => $sn, 'external_status' => 'READY_TO_SHIP',
                'customer_name' => 'B', 'quantity' => $qty, 'unit_price' => 1, 'subtotal' => 1, 'total' => 1, 'payment_method' => 'marketplace', 'payment_status' => 'paid',
                'status' => 'processing', 'shipping_status' => 'not_shipped', 'courier_service' => $courier,
                'items' => [['name' => $name, 'sku' => $sku, 'qty' => $qty, 'price' => 1]]]);
            $o->user_id = $u->id;
            $o->save();
        };
        $make('A1', 'zeta-02', 'apel', 3, 'SPX Hemat');
        $make('A2', 'Alpha-01', 'Mangga', 1, 'Anteraja');
        $make('A3', null, 'belimbing', 2, 'J&T');
        Sanctum::actingAs($u);

        $sns = fn (string $q) => collect($this->getJson("/api/orders?channel=shopee&{$q}")->assertOk()->json('orders.data'))->pluck('external_order_sn')->all();

        $this->assertSame(['A2', 'A1', 'A3'], $sns('sort=sku&dir=asc'));   // case-insensitive, no SKU last
        $this->assertSame(['A1', 'A2', 'A3'], $sns('sort=sku&dir=desc'));  // no SKU still last
        $this->assertSame(['A1', 'A3', 'A2'], $sns('sort=product&dir=asc'));
        $this->assertSame(['A2', 'A3', 'A1'], $sns('sort=quantity&dir=asc'));
        $this->assertSame(['A2', 'A3', 'A1'], $sns('sort=courier&dir=asc'));
    }

    public function test_pengiriman_kilat_follow_the_chosen_sort(): void
    {
        $u = User::factory()->create();
        $shop = MarketplaceShop::create(['user_id' => $u->id, 'platform' => 'shopee', 'shop_id' => 2, 'shop_name' => 'T', 'status' => 'active']);
        foreach ([['K1', 'b-sku', 'SPX'], ['K2', 'a-sku', 'J&T'], ['K3', null, 'Anteraja']] as $i => [$sn, $sku, $carrier]) {
            \App\Models\ShopeeBooking::forceCreate(['user_id' => $u->id, 'marketplace_shop_id' => $shop->id, 'booking_sn' => $sn, 'booking_status' => 'READY_TO_SHIP',
                'shipping_carrier' => $carrier, 'booked_at' => now()->subMinutes($i), 'items' => [['name' => 'x', 'sku' => $sku, 'qty' => 1]]]);
        }
        Sanctum::actingAs($u);
        $sns = fn (string $q) => collect($this->getJson("/api/orders?channel=shopee&shopee_state=to_ship&{$q}")->assertOk()->json('bookings.data'))->pluck('booking_sn')->all();

        $this->assertSame(['K2', 'K1', 'K3'], $sns('sort=sku&dir=asc'));
        $this->assertSame(['K3', 'K2', 'K1'], $sns('sort=courier&dir=asc'));
        $this->assertSame(['K1', 'K2', 'K3'], $sns('sort=created_at&dir=desc'));
        $this->assertSame(['K3', 'K2', 'K1'], $sns('sort=created_at&dir=asc'));
    }
}

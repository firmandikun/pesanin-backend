<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Pesanan Shopee → tab "Instan": parcels still to send with an instant courier (any provider, Prioritas too). */
class ShopeeInstantTabTest extends TestCase
{
    use RefreshDatabase;

    public function test_instan_tab_lists_only_instant_parcels_still_to_send(): void
    {
        $user = User::factory()->create();
        $shop = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'T', 'status' => 'active']);
        $shop->user_id = $user->id;
        $shop->save();
        $mk = function (string $sn, string $status, ?string $courier, ?string $service, bool $auto = false) use ($user, $shop) {
            $o = new Order(['code' => 'X'.$sn, 'channel' => 'shopee', 'source' => 'marketplace', 'marketplace_shop_id' => $shop->id, 'external_order_sn' => $sn,
                'external_status' => $status, 'courier' => $courier, 'courier_service' => $service, 'shopee_auto_ship' => $auto,
                'customer_name' => 'B', 'total' => 10000, 'quantity' => 1, 'status' => 'processing', 'payment_status' => 'paid']);
            $o->user_id = $user->id;
            $o->save();
        };
        $mk('A', 'READY_TO_SHIP', 'SPX Instant', 'Instant');
        $mk('B', 'PROCESSED', 'GrabExpress Instant Prioritas', 'GrabExpress Instant Prioritas');
        $mk('C', 'READY_TO_SHIP', null, 'Instant Prioritas');
        $mk('D', 'READY_TO_SHIP', 'SPX Hemat', 'Hemat Kargo');       // not instant
        $mk('E', 'SHIPPED', 'SPX Instant', 'Instant');                // already sent
        $mk('F', 'READY_TO_SHIP', 'SPX Instant', 'Instant', true);    // Shopee ships it (Advance Fulfilment)
        Sanctum::actingAs($user);

        $sns = collect($this->getJson('/api/orders?channel=shopee&shopee_state=instan&per_page=50')->assertOk()->json('orders.data'))->pluck('external_order_sn')->sort()->values()->all();
        $this->assertSame(['A', 'B', 'C'], $sns);
        // still part of Perlu Dikirim
        $this->assertSame(4, $this->getJson('/api/orders?channel=shopee&shopee_state=perlu_kirim&per_page=1')->json('stats.total_orders'));
    }
}

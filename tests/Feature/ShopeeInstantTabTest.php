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
        // ...and kept out of Perlu Dikirim (own tab, printed separately): only the SPX Hemat order is left there.
        $this->assertSame(['D'], collect($this->getJson('/api/orders?channel=shopee&shopee_state=perlu_kirim&per_page=50')->json('orders.data'))->pluck('external_order_sn')->all());
        $this->assertSame(['D'], collect($this->getJson('/api/orders?channel=shopee&shopee_state=to_ship&per_page=50')->json('orders.data'))->pluck('external_order_sn')->all());
    }

    public function test_print_all_new_labels_leaves_out_instant_and_kilat(): void
    {
        config(['services.shopee.awb_print_worker' => 'go']); // job is only queued
        $user = User::factory()->create();
        $shop = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'T', 'status' => 'active', 'is_demo' => false]);
        $shop->user_id = $user->id;
        $shop->save();
        $ids = [];
        foreach ([['R1', 'SPX Hemat', 'Hemat Kargo'], ['R2', 'SiCepat REG', null], ['I1', 'SPX Instant', 'Instant'], ['I2', null, 'Instant Prioritas']] as [$sn, $c, $svc]) {
            $o = new Order(['code' => 'X'.$sn, 'channel' => 'shopee', 'source' => 'marketplace', 'marketplace_shop_id' => $shop->id, 'external_order_sn' => $sn,
                'external_status' => 'PROCESSED', 'tracking_number' => 'TN'.$sn, 'courier' => $c, 'courier_service' => $svc,
                'customer_name' => 'B', 'total' => 10000, 'quantity' => 1, 'status' => 'processing', 'payment_status' => 'paid']);
            $o->user_id = $user->id;
            $o->save();
            $ids[$sn] = $o->id;
        }
        $b = new \App\Models\ShopeeBooking(['marketplace_shop_id' => $shop->id, 'booking_sn' => 'BK1', 'booking_status' => 'PROCESSED', 'tracking_number' => 'SPXBK', 'items' => []]);
        $b->user_id = $user->id;
        $b->save();
        Sanctum::actingAs($user);

        $this->postJson('/api/labels/shopee/print-jobs', ['scope' => 'new'])->assertCreated();
        $job = \App\Models\AwbPrintJob::sole();
        $this->assertSame('selected', $job->scope);
        $this->assertEqualsCanonicalizing([$ids['R1'], $ids['R2']], $job->order_ids);
        $this->assertEmpty($job->booking_ids);
    }

    public function test_print_all_new_with_only_instant_left_explains_where_to_print(): void
    {
        config(['services.shopee.awb_print_worker' => 'go']);
        $user = User::factory()->create();
        $shop = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'T', 'status' => 'active', 'is_demo' => false]);
        $shop->user_id = $user->id;
        $shop->save();
        $o = new Order(['code' => 'XI', 'channel' => 'shopee', 'source' => 'marketplace', 'marketplace_shop_id' => $shop->id, 'external_order_sn' => 'I', 'external_status' => 'PROCESSED',
            'tracking_number' => 'T', 'courier' => 'SPX Instant', 'customer_name' => 'B', 'total' => 1, 'quantity' => 1, 'status' => 'processing', 'payment_status' => 'paid']);
        $o->user_id = $user->id;
        $o->save();
        Sanctum::actingAs($user);
        $this->postJson('/api/labels/shopee/print-jobs', ['scope' => 'new'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Instan'));
    }
}

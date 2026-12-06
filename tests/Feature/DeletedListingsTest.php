<?php

namespace Tests\Feature;

use App\Models\MarketplaceListing;
use App\Models\MarketplaceShop;
use App\Models\Order;
use App\Models\User;
use App\Support\Analytics;
use App\Support\Shopee\DeletedListings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A product deleted by the seller in Shopee leaves Pesanin, but its HPP stays on the orders that sold it. */
class DeletedListingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_seller_deleted_product_is_removed_and_past_profit_keeps_its_hpp(): void
    {
        $seller = User::factory()->create(['plan' => 'bisnis', 'plan_billing' => 'monthly', 'plan_expires_at' => now()->addMonth()]);
        Sanctum::actingAs($seller);
        $shop = MarketplaceShop::create(['user_id' => $seller->id, 'platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'A', 'status' => 'active',
            'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour()]);
        foreach ([[7, 'SELLER_DELETE', 30000], [8, 'NORMAL', 10000]] as [$item, $status, $cost]) {
            MarketplaceListing::create(['user_id' => $seller->id, 'marketplace_shop_id' => $shop->id, 'item_id' => $item, 'model_id' => 0,
                'name' => "Produk {$item}", 'price' => 50000, 'stock' => 3, 'status' => $status, 'cost_price' => $cost]);
        }
        $o = new Order(['channel' => 'shopee', 'source' => 'marketplace', 'marketplace_shop_id' => $shop->id, 'external_order_sn' => 'SN1',
            'external_status' => 'COMPLETED', 'customer_name' => 'B', 'quantity' => 2, 'unit_price' => 50000, 'subtotal' => 100000, 'total' => 100000,
            'payment_method' => 'marketplace', 'payment_status' => 'paid', 'status' => 'completed', 'shipping_status' => 'delivered',
            'items' => [['item_id' => 7, 'model_id' => 0, 'qty' => 2, 'price' => 50000, 'name' => 'Produk 7']]]);
        $o->user_id = $seller->id;
        $o->save();

        // Hidden from the product list even before the cleanup runs.
        $this->assertSame(1, $this->getJson('/api/marketplace/listings')->json('stats.total'));

        $this->assertSame(1, DeletedListings::purgeAll());
        $this->assertFalse(MarketplaceListing::where('item_id', 7)->exists());
        $this->assertTrue(MarketplaceListing::where('item_id', 8)->exists());
        $this->assertSame(30000, $o->fresh()->items[0]['cost_price']);

        $s = Analytics::profit($seller, now()->subDay(), now()->addDay())['summary'];
        $this->assertSame([60000, 0], [$s['cogs'], $s['missing_cost_orders']]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\MarketplaceListing;
use App\Models\MarketplaceShop;
use App\Models\Order;
use App\Models\StockMaster;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Dashboard "pesanan berisi produk tanpa HPP": list the products, fill HPP, give a SKU (joins Stok Master). */
class MissingCostTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private MarketplaceShop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);
        Http::fake(['*' => Http::response(['response' => ['failure_list' => [], 'success_list' => []]])]);
        $this->seller = User::factory()->create(['plan' => 'bisnis', 'plan_billing' => 'monthly', 'plan_expires_at' => now()->addMonth()]);
        Sanctum::actingAs($this->seller);
        $this->shop = MarketplaceShop::create(['user_id' => $this->seller->id, 'platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'Toko A', 'status' => 'active',
            'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour()]);
    }

    private function listing(int $item, array $extra = []): MarketplaceListing
    {
        return MarketplaceListing::create($extra + ['user_id' => $this->seller->id, 'marketplace_shop_id' => $this->shop->id, 'item_id' => $item, 'model_id' => 0,
            'name' => "Produk {$item}", 'price' => 50000, 'stock' => 7]);
    }

    private function order(string $sn, int $item, int $qty = 1): void
    {
        $o = new Order(['channel' => 'shopee', 'source' => 'marketplace', 'marketplace_shop_id' => $this->shop->id, 'external_order_sn' => $sn,
            'external_status' => 'READY_TO_SHIP', 'customer_name' => 'B', 'quantity' => $qty, 'unit_price' => 50000, 'subtotal' => 50000 * $qty, 'total' => 50000 * $qty,
            'payment_method' => 'marketplace', 'payment_status' => 'paid', 'status' => 'processing', 'shipping_status' => 'not_shipped',
            'items' => [['item_id' => $item, 'model_id' => 0, 'qty' => $qty, 'price' => 50000, 'name' => "Produk {$item}"]]]);
        $o->user_id = $this->seller->id;
        $o->save();
    }

    public function test_lists_products_without_hpp_from_todays_orders(): void
    {
        $this->listing(1);
        $this->listing(2, ['cost_price' => 30000]);
        $this->order('SN1', 1, 2);
        $this->order('SN2', 1);
        $this->order('SN3', 2);

        $r = $this->getJson('/api/marketplace/listings/missing-cost?days=1')->assertOk()->json();
        $this->assertSame(2, $r['orders']);
        $this->assertCount(1, $r['rows']);
        $this->assertSame(['listing', 3, 2, null], [$r['rows'][0]['type'], $r['rows'][0]['qty'], $r['rows'][0]['orders'], $r['rows'][0]['sku']]);
    }

    public function test_report_period_shows_earlier_days(): void
    {
        $this->listing(1);
        $this->order('SN1', 1);
        Order::where('external_order_sn', 'SN1')->update(['created_at' => now()->subDay()]);
        $yesterday = now()->setTimezone(\App\Support\Dates::TZ)->subDay()->toDateString();

        $this->assertSame(0, $this->getJson('/api/marketplace/listings/missing-cost?days=1')->json('orders'));
        $r = $this->getJson("/api/marketplace/listings/missing-cost?from={$yesterday}&to={$yesterday}&channel=shopee")->assertOk()->json();
        $this->assertSame([1, $yesterday], [$r['orders'], $r['from']]);
    }

    public function test_saves_hpp(): void
    {
        $l = $this->listing(1);
        $this->order('SN1', 1);

        $this->postJson('/api/marketplace/listings/missing-cost', ['items' => [['type' => 'listing', 'id' => $l->id, 'cost_price' => 21000]]])
            ->assertOk()->assertJson(['saved' => 1]);
        $this->assertSame(21000, (int) $l->fresh()->cost_price);
        $this->assertSame(0, $this->getJson('/api/marketplace/listings/missing-cost?days=1')->json('orders'));
    }

    public function test_new_sku_that_exists_in_stok_master_joins_it_and_takes_its_stock_and_hpp(): void
    {
        $master = new StockMaster(['sku' => 'KAOS-HTM', 'name' => 'Kaos Hitam', 'stock' => 25]);
        $master->user_id = $this->seller->id;
        $master->save();
        $this->listing(9, ['sku' => 'KAOS-HTM', 'stock_master_id' => $master->id, 'cost_price' => 40000]);
        $l = $this->listing(1);
        $this->order('SN1', 1);

        $rows = $this->getJson('/api/marketplace/listings/missing-cost?days=1')->json();
        $this->assertSame(['KAOS-HTM', 25, 40000], [$rows['masters'][0]['sku'], $rows['masters'][0]['stock'], $rows['masters'][0]['hpp']]);

        $r = $this->postJson('/api/marketplace/listings/missing-cost', ['items' => [['type' => 'listing', 'id' => $l->id, 'sku' => 'kaos-htm']]])->assertOk()->json();
        $this->assertSame(1, $r['skus']);
        $this->assertSame(['sku' => 'KAOS-HTM', 'stock' => 25], $r['joined'][$l->id]);
        $l->refresh();
        $this->assertSame([$master->id, 'KAOS-HTM', 40000], [$l->stock_master_id, $l->sku, (int) $l->cost_price]);
    }

    public function test_new_hpp_drops_the_cached_sales_target_figures(): void
    {
        $l = $this->listing(1);
        $today = now()->setTimezone(\App\Support\Dates::TZ)->toDateString();
        $month = \App\Support\SalesTargets::month();
        \Illuminate\Support\Facades\Cache::put("sales_target:base:{$this->seller->id}:{$today}", ['stale' => true], 3600);
        \Illuminate\Support\Facades\Cache::put("sales_target:pace:{$this->seller->id}:{$month}", ['stale' => true], 120);

        $this->postJson('/api/marketplace/listings/missing-cost', ['items' => [['type' => 'listing', 'id' => $l->id, 'cost_price' => 21000]]])->assertOk();

        $this->assertNull(\Illuminate\Support\Facades\Cache::get("sales_target:base:{$this->seller->id}:{$today}"));
        $this->assertNull(\Illuminate\Support\Facades\Cache::get("sales_target:pace:{$this->seller->id}:{$month}"));
    }

    public function test_bulk_hpp_by_name_shows_sku_and_can_give_one(): void
    {
        $master = new StockMaster(['sku' => 'KBL-20', 'name' => 'Kabel 20m', 'stock' => 12]);
        $master->user_id = $this->seller->id;
        $master->save();
        $this->listing(1, ['sku' => 'SAKLAR-1']);
        $l = $this->listing(2);

        $g = collect($this->getJson('/api/marketplace/listing-costs?by=name')->assertOk()->json('groups'))->keyBy('key');
        $this->assertSame([['SAKLAR-1'], 0], [$g['Produk 1']['skus'], $g['Produk 1']['no_sku']]);
        $this->assertSame([[], 1], [$g['Produk 2']['skus'], $g['Produk 2']['no_sku']]);

        $r = $this->postJson('/api/marketplace/listing-costs', ['by' => 'name', 'items' => [['key' => 'Produk 2', 'sku' => 'kbl-20']]])->assertOk()->json();
        $this->assertSame([0, 1, []], [$r['updated'], $r['skus'], $r['failed']]);
        $this->assertSame(['KBL-20', $master->id], [$l->fresh()->sku, $l->fresh()->stock_master_id]);
    }

    public function test_cannot_touch_another_sellers_listing(): void
    {
        $other = User::factory()->create();
        $shop = MarketplaceShop::create(['user_id' => $other->id, 'platform' => 'shopee', 'shop_id' => 2, 'shop_name' => 'B', 'status' => 'active',
            'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour()]);
        $l = MarketplaceListing::create(['user_id' => $other->id, 'marketplace_shop_id' => $shop->id, 'item_id' => 5, 'model_id' => 0, 'name' => 'X', 'price' => 1]);

        $this->postJson('/api/marketplace/listings/missing-cost', ['items' => [['type' => 'listing', 'id' => $l->id, 'cost_price' => 5, 'sku' => 'HACK']]])
            ->assertOk()->assertJson(['saved' => 0, 'skus' => 0]);
        $this->assertNull($l->fresh()->cost_price);
        $this->assertNull($l->fresh()->sku);
    }
}

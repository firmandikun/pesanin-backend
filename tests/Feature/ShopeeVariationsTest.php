<?php

namespace Tests\Feature;

use App\Models\MarketplaceListing;
use App\Models\MarketplaceShop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Variasi produk, hapus produk/variasi dan promo per produk lewat v2.product. */
class ShopeeVariationsTest extends TestCase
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
        Sanctum::actingAs($this->user);
    }

    /** Kaos: Warna (Hitam, Putih) × Ukuran (M, L). */
    private function models(): array
    {
        return ['response' => [
            'tier_variation' => [
                ['name' => 'Warna', 'option_list' => [['option' => 'Hitam', 'image' => ['image_id' => 'img-h', 'image_url' => 'u']], ['option' => 'Putih']]],
                ['name' => 'Ukuran', 'option_list' => [['option' => 'M'], ['option' => 'L']]],
            ],
            'model' => [
                ['model_id' => 11, 'tier_index' => [0, 0], 'model_sku' => 'K-H-M', 'price_info' => [['original_price' => 50000]], 'stock_info_v2' => ['summary_info' => ['total_available_stock' => 5]]],
                ['model_id' => 12, 'tier_index' => [0, 1], 'price_info' => [['original_price' => 50000]], 'stock_info_v2' => ['summary_info' => ['total_available_stock' => 0]], 'has_promotion' => true],
                ['model_id' => 13, 'tier_index' => [1, 0], 'price_info' => [['original_price' => 52000]]],
                ['model_id' => 14, 'tier_index' => [1, 1], 'price_info' => [['original_price' => 52000]]],
            ],
        ]];
    }

    public function test_variations_are_read_with_names_price_and_stock(): void
    {
        Http::fake(['*/api/v2/product/get_model_list*' => Http::response($this->models())]);

        $r = $this->getJson("/api/marketplace/listings/variations/{$this->shop->id}/900")->assertOk();
        $r->assertJsonPath('tiers.0.name', 'Warna')->assertJsonPath('tiers.0.options.0.image_id', 'img-h')->assertJsonPath('tiers.1.options.1.name', 'L');
        $r->assertJsonPath('models.1', ['model_id' => 12, 'tier_index' => [0, 1], 'name' => 'Hitam, L', 'sku' => null, 'price' => 50000, 'stock' => 0, 'has_promotion' => true]);
    }

    public function test_adding_a_colour_keeps_existing_models_and_creates_one_per_size(): void
    {
        Http::fake([
            '*/api/v2/product/get_model_list*' => Http::response($this->models()),
            '*/api/v2/product/update_tier_variation*' => Http::response(['response' => []]),
            '*/api/v2/product/add_model*' => Http::response(['response' => ['model' => [['model_id' => 15], ['model_id' => 16]]]]),
            '*' => Http::response(['response' => ['item_list' => []]]),
        ]);

        $this->postJson("/api/marketplace/listings/variations/{$this->shop->id}/900/option", ['tier' => 0, 'name' => 'Navy', 'price' => 55000, 'stock' => 10, 'sku_prefix' => 'K'])
            ->assertOk()->assertJsonPath('created', 2);

        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'update_tier_variation') && $r['item_id'] === 900
            && array_column($r['standardise_tier_variation'][0]['variation_option_list'], 'variation_option_name') === ['Hitam', 'Putih', 'Navy']
            && $r['standardise_tier_variation'][0]['variation_option_list'][0] === ['variation_option_id' => 0, 'variation_option_name' => 'Hitam', 'image_id' => 'img-h']
            && $r['standardise_tier_variation'][1]['variation_name'] === 'Ukuran'
            && $r['model_list'] === [['model_id' => 11, 'tier_index' => [0, 0]], ['model_id' => 12, 'tier_index' => [0, 1]], ['model_id' => 13, 'tier_index' => [1, 0]], ['model_id' => 14, 'tier_index' => [1, 1]]]);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'add_model')
            && array_column($r['model_list'], 'tier_index') === [[2, 0], [2, 1]]
            && $r['model_list'][0]['original_price'] == 55000 && $r['model_list'][0]['seller_stock'] === [['stock' => 10]]
            && $r['model_list'][1]['model_sku'] === 'K-Navy-L');

        $this->postJson("/api/marketplace/listings/variations/{$this->shop->id}/900/option", ['tier' => 0, 'name' => 'hitam', 'price' => 55000, 'stock' => 1])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Shopee menolak: pilihan "hitam" sudah ada']);
    }

    public function test_delete_variant_and_product_remove_their_listings(): void
    {
        foreach ([[900, 11], [900, 12], [901, 0]] as [$item, $model]) {
            MarketplaceListing::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'item_id' => $item, 'model_id' => $model, 'name' => 'Kaos']);
        }
        Http::fake(['*' => Http::response(['response' => []])]);

        $this->deleteJson("/api/marketplace/listings/variations/{$this->shop->id}/900/models/12")->assertOk();
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'delete_model') && $r['item_id'] === 900 && $r['model_id'] === 12);
        $this->assertSame([11], MarketplaceListing::where('item_id', 900)->pluck('model_id')->all());

        $this->deleteJson("/api/marketplace/listings/items/{$this->shop->id}/901")->assertOk();
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'delete_item') && $r['item_id'] === 901);
        $this->assertSame(0, MarketplaceListing::where('item_id', 901)->count());

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response(['error' => 'product.error_delete', 'message' => 'item has ongoing orders'])]);
        $this->deleteJson("/api/marketplace/listings/items/{$this->shop->id}/900")->assertStatus(422);
        $this->assertSame(1, MarketplaceListing::where('item_id', 900)->count());
    }

    public function test_item_promotions(): void
    {
        Http::fake(['*/api/v2/product/get_item_promotion*' => Http::response(['response' => ['success_list' => [
            ['item_id' => 900, 'promotion' => [['promotion_type' => 'Campaign', 'promotion_id' => 5, 'model_id' => 11, 'start_time' => 100, 'end_time' => 200, 'promotion_price_info' => [['promotion_price' => 45000.4]], 'promotion_staging' => 'ongoing']]],
        ]]])]);

        $this->getJson("/api/marketplace/listings/item-promotions/{$this->shop->id}?item_ids=900,901")->assertOk()
            ->assertJsonPath('items.900.0', ['type' => 'Campaign', 'price' => 45000, 'stage' => 'ongoing', 'starts_at' => 100, 'ends_at' => 200, 'model_id' => 11]);
        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'GET' && str_contains(urldecode($r->url()), 'item_id_list=900,901'));
    }
}

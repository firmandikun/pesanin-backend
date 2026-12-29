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

/** "Ubah produk": the publish form saves onto the existing Shopee item (update_item + variations), never add_item. */
class ShopeeEditProductTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MarketplaceShop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $this->shop = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => 9, 'shop_name' => 'Toko A', 'status' => 'active', 'region' => 'ID', 'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(30)]);
        $this->shop->user_id = $this->user->id;
        $this->shop->save();
    }

    private function fake(array $modelList = []): void
    {
        Http::fake([
            '*get_channel_list*' => Http::response(['response' => ['logistics_channel_list' => [['logistics_channel_id' => 81017, 'logistics_channel_name' => 'J&T', 'enabled' => true]]]]),
            '*get_model_list*' => Http::response(['response' => $modelList]),
            '*update_item*' => Http::response(['response' => ['item_id' => 555]]),
            '*update_price*' => Http::response(['response' => ['failure_list' => []]]),
            '*update_stock*' => Http::response(['response' => ['failure_list' => []]]),
            '*update_tier_variation*' => Http::response(['response' => []]),
            '*delete_model*' => Http::response(['response' => []]),
            '*add_model*' => Http::response(['response' => ['model' => [['model_id' => 93, 'tier_index' => [2]]]]]),
            '*update_model*' => Http::response(['response' => ['failure_list' => []]]),
            '*unlist_item*' => Http::response(['response' => ['failure_list' => []]]),
            '*get_item_base_info*' => Http::response(['response' => ['item_list' => [['item_id' => 555, 'item_status' => 'NORMAL']]]]),
            '*add_item*' => Http::response(['response' => ['item_id' => 999]]),
        ]);
    }

    private function body(array $extra = []): array
    {
        return $extra + ['name' => 'Kaos Polos Cotton Combed 30s', 'description' => 'Kaos adem', 'category_id' => 2, 'brand_id' => 0, 'price' => 59000, 'stock' => 12,
            'weight' => 200, 'image_ids' => ['imgA', 'imgB'], 'sku' => 'KAOS-1', 'status' => 'NORMAL'];
    }

    public function test_item_without_variations_is_updated_in_place(): void
    {
        $this->fake();
        $this->putJson("/api/marketplace/publish/{$this->shop->id}/items/555", $this->body())
            ->assertOk()->assertJson(['item_id' => 555, 'listings' => 1, 'status' => 'NORMAL']);

        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'add_item'));
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'update_item') && $r['item_id'] === 555 && $r['item_name'] === 'Kaos Polos Cotton Combed 30s'
            && $r['image']['image_id_list'] === ['imgA', 'imgB'] && $r['item_sku'] === 'KAOS-1' && ! isset($r['original_price']) && ! isset($r['seller_stock']));
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'update_price') && $r['price_list'] == [['original_price' => 59000]]);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'update_stock') && $r['stock_list'][0]['seller_stock'][0]['stock'] === 12);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'unlist_item') && $r['item_list'] === [['item_id' => 555, 'unlist' => false]]);
        $l = MarketplaceListing::sole();
        $this->assertSame([555, 0, 59000, 12, 'KAOS-1'], [(int) $l->item_id, (int) $l->model_id, (int) $l->price, (int) $l->stock, $l->sku]);
    }

    public function test_variations_are_reconciled_by_option_name(): void
    {
        // Shopee now: Warna = Hitam (71), Putih (72), Merah (73).
        $this->fake(['tier_variation' => [['name' => 'Warna', 'option_list' => [['option' => 'Hitam'], ['option' => 'Putih'], ['option' => 'Merah']]]],
            'model' => [['model_id' => 71, 'tier_index' => [0], 'model_sku' => 'K-HTM'], ['model_id' => 72, 'tier_index' => [1], 'model_sku' => 'K-PTH'], ['model_id' => 73, 'tier_index' => [2], 'model_sku' => 'K-MRH']]]);
        MarketplaceListing::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'item_id' => 555, 'model_id' => 73, 'name' => 'x', 'price' => 1, 'stock' => 1]);

        // Form: Putih first, Hitam renamed? no — Hitam kept, Merah removed, Navy added; Putih's SKU changed.
        $this->putJson("/api/marketplace/publish/{$this->shop->id}/items/555", $this->body([
            'tiers' => [['name' => 'Warna', 'options' => ['Putih', 'Hitam', 'Navy'], 'option_images' => ['optP', null, null]]],
            'models' => [
                ['index' => [0], 'price' => 60000, 'stock' => 5, 'sku' => 'K-PTH-2', 'model_id' => 72],
                ['index' => [1], 'price' => 61000, 'stock' => 6, 'sku' => 'K-HTM', 'model_id' => 71],
                ['index' => [2], 'price' => 62000, 'stock' => 7, 'sku' => 'K-NVY'],
            ],
        ]))->assertOk()->assertJson(['listings' => 3]);

        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'delete_model') && $r['model_id'] === 73);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'update_tier_variation')
            && $r['tier_variation'] === [['name' => 'Warna', 'option_list' => [['option' => 'Putih', 'image' => ['image_id' => 'optP']], ['option' => 'Hitam'], ['option' => 'Navy']]]]
            && collect($r['model_list'])->sortBy('model_id')->values()->all() === [['tier_index' => [1], 'model_id' => 71], ['tier_index' => [0], 'model_id' => 72]]);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'add_model') && $r['model_list'][0]['tier_index'] === [2] && $r['model_list'][0]['original_price'] === 62000);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'update_price')
            && collect($r['price_list'])->sortBy('model_id')->values()->all() == [['model_id' => 71, 'original_price' => 61000], ['model_id' => 72, 'original_price' => 60000]]);
        // Only Putih's SKU changed.
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'update_model') && $r['model'] === [['model_id' => 72, 'model_sku' => 'K-PTH-2']]);
        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'add_item'));

        $rows = MarketplaceListing::orderBy('model_id')->get();
        $this->assertSame([71, 72, 93], $rows->pluck('model_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['Hitam', 'Putih', 'Navy'], $rows->pluck('model_name')->all());
        $this->assertSame(62000, (int) $rows->last()->price);
    }

    public function test_renamed_option_at_the_same_position_keeps_its_model(): void
    {
        $this->fake(['tier_variation' => [['name' => 'Ukuran', 'option_list' => [['option' => 'S'], ['option' => 'M']]]],
            'model' => [['model_id' => 81, 'tier_index' => [0]], ['model_id' => 82, 'tier_index' => [1]]]]);
        $this->putJson("/api/marketplace/publish/{$this->shop->id}/items/555", $this->body([
            'tiers' => [['name' => 'Ukuran', 'options' => ['Small', 'Medium']]],
            'models' => [['index' => [0], 'price' => 50000, 'stock' => 1, 'model_id' => 81], ['index' => [1], 'price' => 52000, 'stock' => 2, 'model_id' => 82]],
        ]))->assertOk();
        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'delete_model') || str_contains($r->url(), 'add_model'));
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'update_tier_variation') && count($r['model_list']) === 2);
    }

    public function test_without_model_ids_only_identical_names_are_kept(): void
    {
        // Same Merah→Navy swap as above but no model_id sent: Merah must be deleted, not silently become Navy.
        $this->fake(['tier_variation' => [['name' => 'Warna', 'option_list' => [['option' => 'Hitam'], ['option' => 'Putih'], ['option' => 'Merah']]]],
            'model' => [['model_id' => 71, 'tier_index' => [0]], ['model_id' => 72, 'tier_index' => [1]], ['model_id' => 73, 'tier_index' => [2]]]]);
        $this->putJson("/api/marketplace/publish/{$this->shop->id}/items/555", $this->body([
            'tiers' => [['name' => 'Warna', 'options' => ['Putih', 'Hitam', 'Navy']]],
            'models' => [['index' => [0], 'price' => 60000, 'stock' => 5], ['index' => [1], 'price' => 61000, 'stock' => 6], ['index' => [2], 'price' => 62000, 'stock' => 7]],
        ]))->assertOk();
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'delete_model') && $r['model_id'] === 73);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'add_model'));
    }

    public function test_structure_changes_that_shopee_cannot_do_in_place_are_explained(): void
    {
        $this->fake();
        $this->putJson("/api/marketplace/publish/{$this->shop->id}/items/555", $this->body([
            'tiers' => [['name' => 'Warna', 'options' => ['Hitam']]], 'models' => [['index' => [0], 'price' => 50000, 'stock' => 1]],
        ]))->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'belum punya variasi'));
        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'update_item'));
    }

    public function test_archive_and_other_sellers_shop(): void
    {
        $this->fake();
        $this->putJson("/api/marketplace/publish/{$this->shop->id}/items/555", $this->body(['status' => 'UNLIST']))->assertOk()->assertJson(['status' => 'UNLIST']);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'unlist_item') && $r['item_list'] === [['item_id' => 555, 'unlist' => true]]);

        Sanctum::actingAs(User::factory()->create());
        $this->putJson("/api/marketplace/publish/{$this->shop->id}/items/555", $this->body())->assertNotFound();
    }

    public function test_existing_video_is_loaded_kept_and_can_be_removed(): void
    {
        Http::fake([
            '*get_item_base_info*' => Http::response(['response' => ['item_list' => [['item_id' => 555, 'item_name' => 'Helm', 'category_id' => 2, 'item_status' => 'NORMAL',
                'image' => ['image_url_list' => ['https://cf.shopee.co.id/file/abc'], 'image_id_list' => ['abc']],
                'video_info' => [['video_url' => 'https://cvf.shopee.co.id/file/vid.mp4', 'thumbnail_url' => 'https://cf.shopee.co.id/file/th', 'duration' => 12]]]]]]),
            '*get_category*' => Http::response(['response' => ['category_list' => []]]),
            '*get_channel_list*' => Http::response(['response' => ['logistics_channel_list' => [['logistics_channel_id' => 81017, 'logistics_channel_name' => 'J&T', 'enabled' => true]]]]),
            '*get_model_list*' => Http::response(['response' => []]),
            '*update_item*' => Http::response(['response' => []]),
            '*update_price*' => Http::response(['response' => []]),
            '*update_stock*' => Http::response(['response' => []]),
            '*unlist_item*' => Http::response(['response' => []]),
        ]);
        $this->getJson("/api/marketplace/publish/{$this->shop->id}/items/555/source")->assertOk()
            ->assertJsonPath('video.url', 'https://cvf.shopee.co.id/file/vid.mp4')->assertJsonPath('video.duration', 12);

        // saved without touching the video: update_item carries no video_upload_id → Shopee keeps it
        $this->putJson("/api/marketplace/publish/{$this->shop->id}/items/555", $this->body())->assertOk();
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'update_item') && ! array_key_exists('video_upload_id', $r->data()));

        // removed in the form: an empty list clears it
        $this->putJson("/api/marketplace/publish/{$this->shop->id}/items/555", $this->body(['remove_video' => true]))->assertOk();
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'update_item') && ($r->data()['video_upload_id'] ?? null) === []);
    }

    public function test_source_brings_back_the_hpp_saved_in_pesanin(): void
    {
        Http::fake([
            '*get_item_base_info*' => Http::response(['response' => ['item_list' => [['item_id' => 555, 'item_name' => 'Helm', 'category_id' => 2, 'has_model' => true,
                'image' => ['image_url_list' => [], 'image_id_list' => []]]]]]),
            '*get_model_list*' => Http::response(['response' => ['tier_variation' => [['name' => 'Warna', 'option_list' => [['option' => 'Hitam'], ['option' => 'Putih']]]],
                'model' => [['model_id' => 71, 'tier_index' => [0]], ['model_id' => 72, 'tier_index' => [1]]]]]),
            '*get_category*' => Http::response(['response' => ['category_list' => []]]),
        ]);
        foreach ([71 => 90000, 72 => null] as $mid => $hpp) {
            MarketplaceListing::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'item_id' => 555, 'model_id' => $mid, 'name' => 'Helm', 'price' => 165000, 'stock' => 1, 'cost_price' => $hpp]);
        }
        $models = collect($this->getJson("/api/marketplace/publish/{$this->shop->id}/items/555/source")->assertOk()->json('models'))->keyBy('model_id');
        $this->assertSame(90000, $models[71]['cost_price']);
        $this->assertNull($models[72]['cost_price']);
    }
}

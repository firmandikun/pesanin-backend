<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Kombo Hemat (Shopee Add-on Deal): no-limit sub items must not send sub_item_limit 0; a failed attach removes the empty deal. */
class ShopeeAddOnDealTest extends TestCase
{
    use RefreshDatabase;

    private MarketplaceShop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);
        $user = User::factory()->create();
        $this->shop = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'T', 'status' => 'active', 'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(30)]);
        $this->shop->user_id = $user->id;
        $this->shop->save();
        Sanctum::actingAs($user);
    }

    private function body(array $limits): array
    {
        return ['shop_id' => $this->shop->id, 'name' => 'Kombo Hemat', 'start_time' => now()->addHour()->timestamp, 'end_time' => now()->addDays(30)->timestamp,
            'main_items' => [['item_id' => 100]], 'purchase_limit' => 1,
            'items' => [
                ['item_id' => 200, 'purchase_limit' => $limits[0], 'models' => [['model_id' => 0, 'price' => 3325]]],
                ['item_id' => 300, 'purchase_limit' => $limits[1], 'models' => [['model_id' => 31, 'price' => 9000], ['model_id' => 32, 'price' => 9500]]],
            ]];
    }

    public function test_no_limit_leaves_sub_item_limit_out(): void
    {
        Http::fake([
            '*/add_on_deal/add_add_on_deal?*' => Http::response(['response' => ['add_on_deal_id' => 77]]),
            '*/add_on_deal/add_add_on_deal_main_item*' => Http::response(['response' => []]),
            '*/add_on_deal/add_add_on_deal_sub_item*' => Http::response(['response' => []]),
        ]);

        $this->postJson('/api/marketplace/promotions/addon', $this->body([0, 2]))->assertOk()->assertJsonPath('id', '77');

        Http::assertSent(function (ClientRequest $r) {
            if (! str_contains($r->url(), 'add_add_on_deal_sub_item')) {
                return false;
            }
            $l = $r['sub_item_list'];

            return ! array_key_exists('sub_item_limit', $l[0]) && $l[0]['model_id'] === 0 && $l[0]['sub_item_input_price'] == 3325
                && $l[1]['sub_item_limit'] === 2 && $l[2]['sub_item_limit'] === 2;
        });
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'add_add_on_deal?') && $r['promotion_purchase_limit'] === 1 && $r['promotion_type'] === 0);
    }

    public function test_failed_attach_deletes_the_empty_deal_and_reports_the_error(): void
    {
        Http::fake([
            '*/add_on_deal/add_add_on_deal?*' => Http::response(['response' => ['add_on_deal_id' => 78]]),
            '*/add_on_deal/add_add_on_deal_main_item*' => Http::response(['response' => []]),
            '*/add_on_deal/add_add_on_deal_sub_item*' => Http::response(['error' => 'error_param', 'message' => 'Wrong parameters, detail fe param error.']),
            '*/add_on_deal/delete_add_on_deal*' => Http::response(['response' => []]),
        ]);

        $this->postJson('/api/marketplace/promotions/addon', $this->body([0, 0]))->assertStatus(422)
            ->assertJsonFragment(['message' => 'Shopee menolak: Wrong parameters, detail fe param error.']);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'delete_add_on_deal') && $r['add_on_deal_id'] === 78);
    }
}

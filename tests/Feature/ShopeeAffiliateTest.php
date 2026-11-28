<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Shopee Affiliate (AMS): last-30-day totals aligned to the AmsMarker date, and affiliate orders with commission. */
class ShopeeAffiliateTest extends TestCase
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

    public function test_affiliate_performance_and_orders(): void
    {
        Http::fake([
            '*/api/v2/ams/get_performance_data_update_time*' => Http::response(['response' => ['last_report_date' => '2026-11-26']]),
            '*/api/v2/ams/get_shop_performance*' => Http::response(['response' => ['sales' => '1500000.00', 'orders' => 12, 'gross_item_sold' => 15, 'clicks' => 340, 'est_commission' => '150000', 'roi' => '10', 'total_buyers' => 11, 'new_buyers' => 7]]),
            '*/api/v2/ams/get_conversion_report*' => Http::response(['response' => ['list' => [['order_sn' => 'SN9', 'order_status' => 'Completed', 'affiliate_name' => 'Kreator A', 'channel' => 'ShopeeVideo', 'order_brand_commission' => '12500.5']]]]),
        ]);

        $this->getJson("/api/marketplace/shops/{$this->shop->id}/affiliate")->assertOk()
            ->assertJsonPath('performance.sales', 1500000)->assertJsonPath('performance.commission', 150000)->assertJsonPath('performance.new_buyers', 7)
            ->assertJsonPath('orders.0', ['order_sn' => 'SN9', 'status' => 'Completed', 'placed_at' => null, 'affiliate' => 'Kreator A', 'channel' => 'ShopeeVideo', 'commission' => 12501])
            ->assertJsonPath('error', null);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'get_shop_performance') && $r->method() === 'GET'
            && str_contains($r->url(), 'period_type=Last30d') && str_contains($r->url(), 'start_date=20261028') && str_contains($r->url(), 'end_date=20261126'));
    }

    public function test_missing_permission_is_explained_not_a_500(): void
    {
        Http::fake(['*' => Http::response(['error' => 'error_permission', 'message' => 'no permission to access'])]);

        $this->getJson("/api/marketplace/shops/{$this->shop->id}/affiliate")->assertOk()
            ->assertJsonPath('performance', null)->assertJson(fn ($j) => $j->where('error', fn ($e) => str_contains($e, 'Affiliate Marketing Solution'))->etc());
    }
}

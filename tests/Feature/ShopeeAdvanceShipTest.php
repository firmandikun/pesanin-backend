<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\Order;
use App\Models\User;
use App\Support\OrderAutomation;
use App\Support\Shopee\ShopeeSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Orders Shopee matches with a booking (Advance Fulfilment) must never reach v2.logistics.ship_order: Shopee answers
 * logistics.error_booking_order and the failed call counts against the app's required success rate.
 */
class ShopeeAdvanceShipTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MarketplaceShop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);
        $this->user = User::factory()->create(['settings' => ['automation' => ['auto_ship_shopee' => true, 'auto_ship_shopee_method' => 'auto']]]);
        $this->shop = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'T', 'status' => 'active', 'is_demo' => false, 'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(30)]);
        $this->shop->user_id = $this->user->id;
        $this->shop->save();
    }

    private function detail(string $sn, array $extra = []): array
    {
        return $extra + ['order_sn' => $sn, 'order_status' => 'READY_TO_SHIP', 'pay_time' => time(), 'item_list' => [], 'create_time' => time()];
    }

    private function order(string $sn): Order
    {
        Http::fake(['*' => Http::response(['response' => []])]);

        return (new ShopeeSync)->upsertOrder($this->shop, $this->detail($sn));
    }

    /** @param list<array> $details what get_order_detail answers from now on */
    private function shopee(array $details, array $more = []): void
    {
        Http::swap(new Factory);
        Http::fake($more + [
            '*get_order_detail*' => Http::response(['response' => ['order_list' => $details]]),
            '*get_shipping_parameter*' => Http::response(['response' => ['info_needed' => ['dropoff' => []], 'dropoff' => []]]),
            '*/logistics/ship_order*' => Http::response(['response' => []]),
            '*' => Http::response(['response' => []]),
        ]);
    }

    private function shipOrderCalls(): int
    {
        return collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), '/logistics/ship_order'))->count();
    }

    public static function advance(): array
    {
        return ['already matched' => [['booking_sn' => 'BK1']], 'will be matched' => [['advance_package' => true]]];
    }

    #[DataProvider('advance')]
    public function test_auto_arrange_skips_booking_orders_without_calling_ship_order(array $extra): void
    {
        $o = $this->order('AF');
        $this->shopee([$this->detail('AF', $extra)]);

        $this->assertSame(0, OrderAutomation::shopeeAutoShip());

        $this->assertSame(0, $this->shipOrderCalls());
        $this->assertTrue($o->fresh()->shopee_auto_ship);
        $this->assertSame(0, (int) $o->fresh()->auto_ship_tries);
    }

    #[DataProvider('advance')]
    public function test_manual_arrange_refuses_booking_orders(array $extra): void
    {
        $o = $this->order('AF');
        $this->shopee([$this->detail('AF', $extra)]);
        Sanctum::actingAs($this->user);

        $r = $this->postJson('/api/labels/shopee/ship', ['items' => [['order_id' => $o->id, 'method' => 'dropoff']]])->assertOk();

        $this->assertStringContainsString('Advance Fulfilment', $r->json('failed.0.error'));
        $this->assertSame(0, $this->shipOrderCalls());
    }

    public function test_normal_order_is_still_shipped(): void
    {
        $o = $this->order('OK');
        $this->shopee([$this->detail('OK', ['booking_sn' => '', 'advance_package' => false])]);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/labels/shopee/ship', ['items' => [['order_id' => $o->id, 'method' => 'dropoff']]])
            ->assertOk()->assertJsonCount(1, 'shipped');
        $this->assertSame(1, $this->shipOrderCalls());
    }

}

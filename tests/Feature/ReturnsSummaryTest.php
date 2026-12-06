<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\Order;
use App\Models\ShopeeReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Pengembalian tab summary: units returned, refunds and what the returns cost the shop, per period. */
class ReturnsSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_counts_units_refunds_and_cost_in_the_period(): void
    {
        $seller = User::factory()->create(['plan' => 'bisnis', 'plan_billing' => 'monthly', 'plan_expires_at' => now()->addMonth()]);
        Sanctum::actingAs($seller);
        $shop = MarketplaceShop::create(['user_id' => $seller->id, 'platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'A', 'status' => 'active',
            'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour()]);
        $ret = fn (string $sn, string $status, int $refund, array $items, $at) => ShopeeReturn::create(['user_id' => $seller->id, 'marketplace_shop_id' => $shop->id,
            'return_sn' => "R{$sn}", 'order_sn' => $sn, 'status' => $status, 'refund_amount' => $refund, 'items' => $items, 'requested_at' => $at]);
        $ret('SN1', 'ACCEPTED', 50000, [['name' => 'Saklar', 'variant' => null, 'qty' => 2], ['name' => 'Kabel', 'variant' => '20m', 'qty' => 1]], now());
        $ret('SN2', 'PROCESSING', 30000, [['name' => 'Saklar', 'variant' => null, 'qty' => 1]], now());
        $ret('SN3', 'CANCELLED', 99000, [['name' => 'Helm', 'variant' => null, 'qty' => 1]], now());
        $ret('SN4', 'ACCEPTED', 70000, [['name' => 'Helm', 'variant' => null, 'qty' => 1]], now()->subMonths(2));
        $o = new Order(['channel' => 'shopee', 'source' => 'marketplace', 'marketplace_shop_id' => $shop->id, 'external_order_sn' => 'SN1', 'customer_name' => 'B',
            'quantity' => 3, 'unit_price' => 1, 'subtotal' => 1, 'total' => 1, 'payment_method' => 'marketplace', 'payment_status' => 'paid', 'status' => 'refunded',
            'escrow_amount' => -12500, 'escrow_final' => true]);
        $o->user_id = $seller->id;
        $o->save();

        $s = $this->getJson('/api/marketplace/returns/summary')->assertOk()->json();
        $this->assertSame([2, 1, 4, 80000, 12500], [$s['requests'], $s['cancelled'], $s['units'], $s['refund_total'], $s['return_cost']]);
        $this->assertSame(['Saklar', 3], [$s['top'][0]['name'], $s['top'][0]['qty']]);

        $old = now()->subMonths(2)->setTimezone('Asia/Jakarta')->toDateString();
        $this->assertSame(1, $this->getJson("/api/marketplace/returns/summary?from={$old}&to={$old}")->json('units'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\MarketplaceShop;
use App\Models\Order;
use App\Models\User;
use App\Support\SalesTargets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Target bulan ini: month-to-date vs target, what's needed per day, 7-day pace, projection, daily nudge. */
class SalesTargetTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(User $user, MarketplaceShop $shop, string $sn, int $total, string $wib): void
    {
        $o = new Order(['channel' => 'shopee', 'source' => 'marketplace', 'marketplace_shop_id' => $shop->id, 'external_order_sn' => $sn,
            'external_status' => 'COMPLETED', 'customer_name' => 'B', 'quantity' => 1, 'unit_price' => $total, 'subtotal' => $total, 'total' => $total,
            'payment_method' => 'marketplace', 'payment_status' => 'paid', 'status' => 'completed', 'shipping_status' => 'delivered']);
        $o->user_id = $user->id;
        $o->created_at = Carbon::parse($wib, 'Asia/Jakarta')->utc();
        $o->save();
    }

    private function seller(): User
    {
        // 10:00 WIB on 10 Nov (30-day month): 21 days left, today included.
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:00', 'Asia/Jakarta'));
        $user = User::factory()->create();
        $shop = MarketplaceShop::create(['user_id' => $user->id, 'platform' => 'shopee', 'shop_id' => 5, 'shop_name' => 'Toko A', 'status' => 'active']);
        $this->order($user, $shop, 'A', 100000, '2026-11-02 12:00'); // before the 7-day window
        $this->order($user, $shop, 'B', 100000, '2026-11-05 12:00');
        $this->order($user, $shop, 'C', 100000, '2026-11-09 23:30'); // yesterday, late evening WIB
        $this->order($user, $shop, 'D', 50000, '2026-11-10 08:00');  // today
        $this->order($user, $shop, 'E', 777000, '2026-10-31 20:00'); // last month: not counted

        return $user;
    }

    public function test_pacing_against_the_monthly_target(): void
    {
        $user = $this->seller();
        Sanctum::actingAs($user);

        $this->getJson('/api/sales-target')->assertOk()->assertJsonPath('month', '2026-11')->assertJsonPath('revenue_target', null);
        $p = $this->putJson('/api/sales-target', ['revenue_target' => 1000000])->assertOk()->json();

        $this->assertSame([10, 30, 21], [$p['day'], $p['days_in_month'], $p['days_left']]);
        $r = $p['revenue'];
        $this->assertSame(350000, $r['actual']);
        $this->assertSame(50000, $r['today']);
        $this->assertSame(35.0, (float) $r['progress']);
        $this->assertSame(30953, $r['needed_per_day']);        // ceil(650.000 / 21)
        $this->assertSame(28571, $r['avg_7d']);                // (100.000 + 100.000) / 7, 3–9 Nov
        $this->assertSame(300000 + 28571 * 21, $r['projection']);
        $this->assertSame('behind', $r['status']);              // 899.991 < 90% of 1.000.000
        $this->assertNull($p['profit']['target']);

        // Last month's target is offered next month.
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00', 'Asia/Jakarta'));
        $this->assertSame(1000000, SalesTargets::current($user)['suggest']['revenue_target']);
    }

    public function test_daily_nudge_once_when_behind_and_switchable_off(): void
    {
        $user = $this->seller();
        SalesTargets::save($user, 1000000, null);

        $this->assertTrue(SalesTargets::alert($user));
        $this->assertFalse(SalesTargets::alert($user), 'once a day');
        // Only the target nudge: today's order also triggered a "Pesanan Shopee baru" notification.
        $this->assertSame(1, AppNotification::where('user_id', $user->id)->where('type', 'sales_target')->count());

        $user->forceFill(['settings' => ['notify' => ['sales_target' => false]]])->save();
        Carbon::setTestNow(Carbon::parse('2026-11-11 10:00', 'Asia/Jakarta'));
        $this->assertFalse(SalesTargets::alert($user->fresh()));

        // On track: no nudge.
        $other = $this->seller();
        SalesTargets::save($other, 300000, null);
        $this->assertFalse(SalesTargets::alert($other));
    }
}

<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\MarketplaceEvent;
use App\Models\User;
use App\Support\Shopee\PushQueueHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** shopee:queue-check: admins hear about a stalled Shopee update queue once (plus reminders), and when it recovers. */
class ShopeeQueueHealthTest extends TestCase
{
    use RefreshDatabase;

    private function event(int $minutesAgo): MarketplaceEvent
    {
        $e = MarketplaceEvent::create(['platform' => 'shopee', 'shop_id' => 1, 'code' => 3, 'payload' => ['shop_id' => 1, 'code' => 3, 'data' => ['ordersn' => 'SN'.$minutesAgo]]]);
        $e->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

        return $e;
    }

    public function test_moving_queue_is_not_an_alert(): void
    {
        User::factory()->create(['is_admin' => true]);
        $this->event(1);
        $this->event(2);

        $this->assertSame('ok', PushQueueHealth::check());
        $this->assertSame(0, AppNotification::count());
        $this->assertFalse(PushQueueHealth::read()['stalled']);
    }

    public function test_stalled_queue_alerts_admins_once_then_recovers(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $seller = User::factory()->create(['is_admin' => false]);
        $old = $this->event(12);
        $this->event(1);

        $this->artisan('shopee:queue-check')->assertSuccessful();
        $this->assertSame(1, AppNotification::where('user_id', $admin->id)->count());
        $this->assertSame(0, AppNotification::where('user_id', $seller->id)->count());
        $this->assertTrue(PushQueueHealth::read()['stalled']);

        // Still stalled 5 minutes later: no second alert within 30 minutes.
        $this->assertSame('reminded-later', PushQueueHealth::check());
        $this->assertSame(1, AppNotification::where('user_id', $admin->id)->count());

        // Applied: one "jalan lagi" notification, then quiet.
        MarketplaceEvent::query()->update(['processed_at' => now()]);
        $this->assertSame('recovered', PushQueueHealth::check());
        $this->assertSame(2, AppNotification::where('user_id', $admin->id)->count());
        $this->assertSame('ok', PushQueueHealth::check());
        $this->assertNotNull(PushQueueHealth::read()['last_processed_at']);
    }
}

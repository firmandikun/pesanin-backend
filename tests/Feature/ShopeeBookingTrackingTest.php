<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\ShopeeBooking;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pengiriman Kilat AWB numbers must be fetched while the reservation is PROCESSED (printable), not only once Shopee
 * has marked it SHIPPED: by the scheduled filler and right before a print job starts.
 */
class ShopeeBookingTrackingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MarketplaceShop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);
        $this->user = User::factory()->create();
        $this->shop = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'T', 'status' => 'active', 'is_demo' => false, 'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(30)]);
        $this->shop->user_id = $this->user->id;
        $this->shop->save();
    }

    private function booking(string $sn, string $status = 'PROCESSED', ?string $tn = null): ShopeeBooking
    {
        $b = new ShopeeBooking(['marketplace_shop_id' => $this->shop->id, 'booking_sn' => $sn, 'booking_status' => $status, 'tracking_number' => $tn, 'shipping_carrier' => 'SPX Hemat', 'items' => []]);
        $b->user_id = $this->user->id;
        $b->save();

        return $b;
    }

    private function fakeShopee(): void
    {
        Http::fake(function (ClientRequest $r) {
            if (str_contains($r->url(), 'get_booking_tracking_number')) {
                parse_str(parse_url($r->url(), PHP_URL_QUERY), $q);

                return $q['booking_sn'] === 'BK_LATE'
                    ? Http::response(['error' => '', 'response' => ['tracking_number' => '']])
                    : Http::response(['error' => '', 'response' => ['tracking_number' => 'SPXID-'.$q['booking_sn']]]);
            }

            return Http::response(['response' => []]);
        });
    }

    public function test_scheduled_filler_fetches_kilat_awb_for_processed_reservations_only(): void
    {
        $a = $this->booking('BK1');
        $b = $this->booking('BK2');
        $late = $this->booking('BK_LATE');
        $ready = $this->booking('BK3', 'READY_TO_SHIP');
        $shipped = $this->booking('BK4', 'SHIPPED');
        $has = $this->booking('BK5', 'PROCESSED', 'SPXOLD');
        $this->fakeShopee();

        $this->artisan('shopee:fill-tracking')->assertSuccessful();

        $this->assertSame('SPXID-BK1', $a->fresh()->tracking_number);
        $this->assertSame('SPXID-BK2', $b->fresh()->tracking_number);
        $this->assertNull($late->fresh()->tracking_number);
        $this->assertNull($ready->fresh()->tracking_number);
        $this->assertNull($shipped->fresh()->tracking_number);
        $this->assertSame('SPXOLD', $has->fresh()->tracking_number);
        Http::assertSentCount(3);
        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'booking_sn=BK3') || str_contains($r->url(), 'booking_sn=BK5'));
    }

    public function test_print_job_fetches_missing_kilat_awb_first_so_the_reservations_print(): void
    {
        $a = $this->booking('BK1');
        $b = $this->booking('BK2');
        $this->fakeShopee();
        config(['services.shopee.awb_print_worker' => 'go']); // queued for the Go worker, nothing runs in-process

        Sanctum::actingAs($this->user);
        $this->postJson('/api/labels/shopee/print-jobs', ['scope' => 'selected', 'booking_ids' => [$a->id, $b->id]])->assertCreated();

        $this->assertSame('SPXID-BK1', $a->fresh()->tracking_number);
        $this->assertSame('SPXID-BK2', $b->fresh()->tracking_number);
        // and the worker's own selection (PROCESSED + resi) now finds both
        [, $bookings] = \App\Support\AwbBatch::collect($this->user, 'selected', [], [$a->id, $b->id]);
        $this->assertCount(2, $bookings);
    }

    public function test_print_job_only_touches_the_sellers_own_reservations(): void
    {
        $mine = $this->booking('BK1');
        $other = User::factory()->create();
        $foreign = $this->booking('BK2');
        $foreign->user_id = $other->id;
        $foreign->save();
        $this->fakeShopee();
        config(['services.shopee.awb_print_worker' => 'go']);

        Sanctum::actingAs($this->user);
        $this->postJson('/api/labels/shopee/print-jobs', ['scope' => 'selected', 'booking_ids' => [$mine->id, $foreign->id]])->assertCreated();

        $this->assertSame('SPXID-BK1', $mine->fresh()->tracking_number);
        $this->assertNull($foreign->fresh()->tracking_number);
    }
}

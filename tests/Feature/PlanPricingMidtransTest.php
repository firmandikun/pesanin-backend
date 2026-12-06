<?php

namespace Tests\Feature;

use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Support\Plans;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Pricing table and billing page read the same plan data from the database; subscriptions are paid with Midtrans Snap. */
class PlanPricingMidtransTest extends TestCase
{
    use RefreshDatabase;

    public function test_pricing_copy_comes_from_the_database_and_follows_the_quotas(): void
    {
        $site = $this->getJson('/api/public/site')->assertOk()->json('pricing.catalog.marketplace');
        $pro = collect($site)->firstWhere('id', 'pro');
        $this->assertSame(439000, $pro['monthly']);
        $this->assertContains('10 Toko Shopee', $pro['features']);
        $this->assertContains('Maks. 30.000 order/bln', $pro['features']);
        $this->assertTrue(collect($site)->firstWhere('id', 'bisnis')['highlight']);

        // Console edit: copy and quota change together, the {shops} line follows the quota.
        \App\Models\PlatformSetting::write('plans_v2', ['marketplace' => ['pro' => ['limits' => ['shops' => 12], 'desc' => 'Untuk toko besar.', 'features' => ['{shops} Toko Shopee', 'Support 24 jam']]]]);
        $billingUser = User::factory()->create();
        Sanctum::actingAs($billingUser);
        $card = collect($this->getJson('/api/billing')->assertOk()->json('catalog.marketplace'))->firstWhere('id', 'pro');
        $this->assertSame('Untuk toko besar.', $card['desc']);
        $this->assertSame(['12 Toko Shopee', 'Support 24 jam'], $card['features']);
        $this->assertSame(12, Plans::all('marketplace')['pro']['limits']['shops']);
    }

    public function test_checkout_opens_snap_and_the_notification_activates_the_plan_with_its_track(): void
    {
        config(['services.midtrans.server_key' => 'SB-Mid-server-x', 'services.midtrans.client_key' => 'SB-Mid-client-x', 'services.midtrans.signature_key' => null]);
        Http::fake(['*/snap/v1/transactions' => Http::response(['token' => 'tok-123', 'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/tok-123'])]);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/billing')->assertOk()->assertJsonPath('midtrans.client_key', 'SB-Mid-client-x');
        // Sosial Media & Web is "Segera hadir": not for sale (nor as add-on) to a store on the Shopee track.
        $this->postJson('/api/billing/checkout', ['plan' => 'starter', 'track' => 'social', 'billing' => 'monthly'])->assertStatus(422);
        $this->postJson('/api/billing/checkout', ['plan' => 'starter', 'billing' => 'monthly', 'addon' => true])->assertStatus(422);
        $user->forceFill(['plan_track' => 'social'])->save(); // a store already on that track can still pay for it
        $inv = $this->postJson('/api/billing/checkout', ['plan' => 'starter', 'track' => 'social', 'billing' => 'monthly'])
            ->assertCreated()->assertJsonPath('snap_token', 'tok-123')->assertJsonPath('method', 'midtrans')->json();
        $this->assertSame(Plans::price('starter', 'monthly', 'social') + (int) round(Plans::price('starter', 'monthly', 'social') * Plans::TAX_PERCENT / 100), $inv['total']);
        // "Bayar" again reuses the token instead of creating a second Snap transaction.
        $this->postJson("/api/billing/invoices/{$inv['id']}/pay")->assertOk()->assertJsonPath('snap_token', 'tok-123');
        Http::assertSentCount(1);

        $orderId = str_replace('/', '-', $inv['number']);
        $n = ['order_id' => $orderId, 'status_code' => '200', 'gross_amount' => $inv['total'].'.00', 'transaction_status' => 'settlement', 'fraud_status' => 'accept'];
        $sig = hash('sha512', $orderId.'200'.$inv['total'].'.00'.'SB-Mid-server-x');
        $this->postJson('/api/midtrans/notify', $n + ['signature_key' => $sig])->assertOk();
        $this->postJson('/api/midtrans/notify', $n + ['signature_key' => $sig])->assertOk(); // retried: applied once

        $user->refresh();
        $this->assertSame(['starter', 'social'], [$user->plan, $user->plan_track]);
        $this->assertSame('paid', SubscriptionInvoice::find($inv['id'])->status);
        $this->assertSame(1, \App\Models\ActivityLog::where('user_id', $user->id)->where('action', 'billing.paid')->count());
    }
}

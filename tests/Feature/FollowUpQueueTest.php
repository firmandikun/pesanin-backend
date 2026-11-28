<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\UserIntegration;
use App\Models\WaMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Antrean follow up: manual wa.me by default, free API reply only inside the buyer's 24-hour window. */
class FollowUpQueueTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['store_name' => 'Toko Rina']);
        foreach (['welcome' => 'Hai {{name}}, total {{total_price}}', 'followup_1' => 'Hai {{name}}, ada kendala?', 'processing' => 'Diproses {{order_id}}'] as $e => $m) {
            $this->user->followupTemplates()->create(['event' => $e, 'name' => ucfirst($e), 'message' => $m, 'is_active' => true]);
        }
        $p = new Product(['name' => 'Serum', 'slug' => 'serum', 'type' => 'digital', 'price' => 50000, 'status' => 'active', 'payment_methods' => ['bank_transfer']]);
        $p->user_id = $this->user->id;
        $p->save();
    }

    private function buy(string $name, string $phone): Order
    {
        $this->postJson('/api/public/products/serum/checkout', ['customer_name' => $name, 'phone' => $phone, 'email' => Str::random(5).'@mail.com', 'quantity' => 1, 'payment_method' => 'bank_transfer'])->assertCreated();

        return Order::latest('id')->first();
    }

    private function cloud(): void
    {
        UserIntegration::create(['user_id' => $this->user->id, 'provider' => 'whatsapp_cloud', 'webhook_token' => Str::random(40), 'status' => 'active',
            'credentials' => ['access_token' => 'EAAtoken'], 'settings' => ['phone_number_id' => '111222333']]);
    }

    public function test_queue_lists_orders_needing_a_message_with_text_ready(): void
    {
        $ani = $this->buy('Ani', '081234567890');
        $budi = $this->buy('Budi', '081234567891');
        $budi->forceFill(['cs_contacted_at' => now(), 'payment_status' => 'paid', 'status' => 'processing'])->save(); // done: contacted & paid
        Sanctum::actingAs($this->user);

        $q = $this->getJson('/api/orders/followup-queue')->assertOk()->json('orders');
        $this->assertSame([$ani->id], array_column($q, 'id'));
        $this->assertSame('welcome', $q[0]['event']);
        $this->assertStringStartsWith('Hai Ani, total Rp', $q[0]['message']);
        $this->assertFalse($q[0]['free_api']);
    }

    public function test_followup_is_a_free_manual_link_without_an_open_window(): void
    {
        $this->cloud();
        $o = $this->buy('Ani', '081234567890');
        Http::fake();
        Sanctum::actingAs($this->user);

        $r = $this->postJson("/api/orders/{$o->id}/followup", ['event' => 'welcome', 'message' => 'Halo Ani, versi edit'])->assertOk();
        $r->assertJsonPath('via', 'manual');
        $this->assertSame('https://api.whatsapp.com/send?phone=6281234567890&text='.rawurlencode('Halo Ani, versi edit'), $r->json('url'));
        Http::assertNothingSent();
        $this->assertSame(1, $o->fresh()->followup_count);
        $this->assertNotNull($o->fresh()->cs_contacted_at);
    }

    public function test_followup_goes_through_the_api_free_inside_the_24_hour_window(): void
    {
        $this->cloud();
        $o = $this->buy('Ani', '081234567890');
        WaMessage::create(['user_id' => $this->user->id, 'phone_number_id' => '111222333', 'wa_id' => '6281234567890', 'direction' => 'in', 'text' => 'Kak, sudah transfer', 'sent_at' => now()->subHours(3)]);
        Http::fake(['*/111222333/messages' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        Sanctum::actingAs($this->user);

        $this->assertTrue($this->getJson('/api/orders/followup-queue')->json('orders.0.free_api'));
        $this->postJson("/api/orders/{$o->id}/followup", ['event' => 'welcome'])->assertOk()->assertJsonPath('via', 'api')->assertJsonPath('url', null);
        Http::assertSent(fn ($r) => $r['to'] === '6281234567890' && $r['type'] === 'text' && str_starts_with($r['text']['body'], 'Hai Ani'));
        $this->assertSame(1, WaMessage::where('direction', 'out')->where('message_id', 'wamid.1')->count());

        // The CS can still choose their own WhatsApp.
        $this->postJson("/api/orders/{$o->id}/followup", ['event' => 'welcome', 'manual' => true])->assertJsonPath('via', 'manual');
    }

    public function test_window_older_than_24_hours_or_api_failure_falls_back_to_manual(): void
    {
        $this->cloud();
        $o = $this->buy('Ani', '081234567890');
        WaMessage::create(['user_id' => $this->user->id, 'phone_number_id' => '111222333', 'wa_id' => '6281234567890', 'direction' => 'in', 'text' => 'halo', 'sent_at' => now()->subHours(25)]);
        Sanctum::actingAs($this->user);
        $this->postJson("/api/orders/{$o->id}/followup", ['event' => 'welcome'])->assertJsonPath('via', 'manual');

        WaMessage::create(['user_id' => $this->user->id, 'phone_number_id' => '111222333', 'wa_id' => '6281234567890', 'direction' => 'in', 'text' => 'halo lagi', 'sent_at' => now()]);
        Http::fake(['*' => Http::response(['error' => ['message' => 'Re-engagement message', 'code' => 131047]], 400)]);
        $this->postJson("/api/orders/{$o->id}/followup", ['event' => 'welcome'])->assertOk()->assertJsonPath('via', 'manual');
    }

    public function test_link_keeps_emoji_intact(): void
    {
        $url = \App\Support\WhatsApp::link('0812', 'Hai 👋 📦');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame(['62812', 'Hai 👋 📦'], [$q['phone'], $q['text']]);
    }
}

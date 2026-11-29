<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Region;
use App\Models\Store;
use App\Models\StoreMessage;
use App\Models\User;
use App\Support\StoreTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Toko Online buyer accounts: sign up / in, order history, and chat that lands in the seller's inbox. */
class StoreAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private Store $store;

    private Region $dest;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.kiriminaja.key' => 'v4.local.platform-key', 'services.kiriminaja.sandbox' => true]);
        Http::fake([
            'tdev.kiriminaja.com/api/mitra/v6.1/addresses*' => Http::response(['status' => true, 'data' => [['district_id' => 777, 'district_name' => 'CIRACAS', 'city_name' => 'JAKARTA TIMUR']]]),
            'tdev.kiriminaja.com/api/mitra/v6.1/shipping_price' => Http::response(['status' => true, 'results' => [['courier' => 'jne', 'courier_name' => 'JNE', 'service_type' => 'REG', 'cost' => 12000, 'etd' => '2-3']]]),
        ]);
        $this->seller = User::factory()->create(['store_name' => 'Toko Ani']);
        $origin = Region::create(['province' => 'DKI JAKARTA', 'city' => 'JAKARTA BARAT', 'district' => 'KEBON JERUK', 'island' => 'Jawa']);
        $this->dest = Region::create(['province' => 'DKI JAKARTA', 'city' => 'JAKARTA TIMUR', 'district' => 'CIRACAS', 'island' => 'Jawa']);
        $a = new Address(['label' => 'G', 'name' => 'G', 'phone' => '0812', 'address' => 'Jl. A', 'region_id' => $origin->id, 'is_default' => true]);
        $a->user_id = $this->seller->id;
        $a->save();
        $p = new Product(['name' => 'Kaos', 'slug' => 'kaos', 'type' => 'physical', 'price' => 50000, 'weight' => 300, 'status' => 'active']);
        $p->user_id = $this->seller->id;
        $p->save();
        $this->store = StoreTemplates::make($this->seller, 'umum');
        $this->store->forceFill(['is_published' => true])->save();
    }

    private function buy(array $extra = [], array $headers = [])
    {
        return $this->withHeaders($headers)->postJson('/api/public/stores/toko-ani/checkout', $extra + [
            'items' => [['product_id' => Product::sole()->id, 'qty' => 1]], 'region_id' => $this->dest->id, 'payment_method' => 'cod',
            'customer_name' => 'Budi', 'phone' => '081234567890', 'address' => 'Jl. Melati 1',
        ]);
    }

    public function test_register_login_history_and_privacy(): void
    {
        // An order before having an account stays out of the history (phone numbers aren't verified).
        $this->buy()->assertCreated();

        $reg = $this->postJson('/api/public/stores/toko-ani/account/register', ['name' => 'Budi', 'phone' => '0812-3456-7890', 'password' => 'rahasia1'])->assertCreated();
        $token = $reg->json('token');
        $h = ['X-Buyer-Token' => $token];
        $this->assertSame('6281234567890', $reg->json('buyer.phone'));
        $this->assertTrue(Customer::where('user_id', $this->seller->id)->where('phone', '6281234567890')->exists(), 'added to the seller CRM');
        $this->postJson('/api/public/stores/toko-ani/account/register', ['name' => 'X', 'phone' => '081234567890', 'password' => 'lainnya1'])->assertStatus(422);

        $this->withHeaders($h)->getJson('/api/public/stores/toko-ani/account/orders')->assertOk()->assertJsonCount(0, 'orders');
        $code = $this->buy([], $h)->assertCreated()->json('order.code');
        $this->withHeaders($h)->getJson('/api/public/stores/toko-ani/account/orders')->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.code', $code)
            ->assertJsonPath('orders.0.items.0.name', 'Kaos');

        // Wrong password, logout, and a token never opens the seller API.
        $this->postJson('/api/public/stores/toko-ani/account/login', ['phone' => '081234567890', 'password' => 'salah123'])->assertStatus(422);
        $this->postJson('/api/public/stores/toko-ani/account/login', ['phone' => '081234567890', 'password' => 'rahasia1'])->assertOk();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])->getJson('/api/orders')->assertUnauthorized();
        $this->withHeaders($h)->postJson('/api/public/stores/toko-ani/account/logout')->assertNoContent();
        $this->withHeaders($h)->getJson('/api/public/stores/toko-ani/account')->assertUnauthorized();

        // Another buyer sees nothing of Budi's.
        $other = $this->postJson('/api/public/stores/toko-ani/account/register', ['name' => 'Cici', 'phone' => '081299998888', 'password' => 'rahasia2'])->json('token');
        $this->withHeaders(['X-Buyer-Token' => $other])->getJson('/api/public/stores/toko-ani/account/orders')->assertJsonCount(0, 'orders');
    }

    public function test_account_made_at_checkout(): void
    {
        $res = $this->buy(['create_account' => true, 'password' => 'rahasia1'])->assertCreated();
        $this->assertNotEmpty($res->json('buyer_token'));
        $this->withHeaders(['X-Buyer-Token' => $res->json('buyer_token')])->getJson('/api/public/stores/toko-ani/account/orders')->assertJsonCount(1, 'orders');
        // Same phone again without signing in: told to sign in, nothing placed.
        $this->flushHeaders();
        $this->buy(['create_account' => true, 'password' => 'rahasia1'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->assertSame(1, Order::count());
    }

    public function test_chat_reaches_the_seller_inbox_and_back(): void
    {
        $token = $this->postJson('/api/public/stores/toko-ani/account/register', ['name' => 'Budi', 'phone' => '081234567890', 'password' => 'rahasia1'])->json('token');
        $h = ['X-Buyer-Token' => $token];
        $this->postJson('/api/public/stores/toko-ani/account/messages', ['text' => 'Kak, ready ukuran L?'])->assertUnauthorized();
        $this->withHeaders($h)->postJson('/api/public/stores/toko-ani/account/messages', ['text' => 'Kak, ready ukuran L?'])->assertCreated();
        $this->assertSame(1, \App\Models\AppNotification::where('user_id', $this->seller->id)->where('type', 'chat')->count());

        Sanctum::actingAs($this->seller);
        $conv = collect($this->getJson('/api/chat?channel=store')->assertOk()->json('conversations'))->firstWhere('channel', 'store');
        $this->assertSame(['Budi', 1, 'Kak, ready ukuran L?'], [$conv['name'], $conv['unread'], $conv['last_text']]);
        $this->getJson("/api/chat/store/{$conv['source_id']}/{$conv['id']}")->assertOk()->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.from_me', false);
        $this->postJson("/api/chat/store/{$conv['source_id']}", ['to_id' => $conv['id'], 'text' => 'Ready kak!'])->assertOk();
        $this->assertSame(0, StoreMessage::where('direction', 'in')->where('read', false)->count(), 'opening the chat reads it');

        $this->app['auth']->forgetGuards();
        $msgs = $this->withHeaders($h)->getJson('/api/public/stores/toko-ani/account/messages')->assertOk()->json('messages');
        $this->assertSame([['Kak, ready ukuran L?', true], ['Ready kak!', false]], array_map(fn ($m) => [$m['text'], $m['from_me']], $msgs));

        // Asked from a product page: the message carries that product, shown to the seller as a card.
        $kaos = Product::sole();
        $kaos->forceFill(['variants' => [['name' => 'L', 'price' => 55000]]])->save();
        $this->withHeaders($h)->postJson('/api/public/stores/toko-ani/account/messages', ['text' => 'Ukuran L masih ada?', 'product' => 'kaos', 'variant' => 'L'])
            ->assertCreated()->assertJsonPath('message.product.name', 'Kaos')->assertJsonPath('message.product.variant', 'L')->assertJsonPath('message.product.price', 55000);
        $this->withHeaders($h)->postJson('/api/public/stores/toko-ani/account/messages', ['text' => 'x', 'product' => 'punya-toko-lain'])->assertCreated()->assertJsonPath('message.product', null);
        Sanctum::actingAs($this->seller);
        $last = collect($this->getJson("/api/chat/store/{$conv['source_id']}/{$conv['id']}")->json('messages'))->firstWhere('text', 'Ukuran L masih ada?');
        $this->assertStringEndsWith('/toko/toko-ani/p/kaos', $last['product']['url']);

        // Another seller can't read this store's chats.
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/chat/store/{$conv['source_id']}/{$conv['id']}")->assertNotFound();
    }

    public function test_forgot_password_by_email(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $old = $this->postJson('/api/public/stores/toko-ani/account/register', ['name' => 'Budi', 'phone' => '081234567890', 'email' => 'budi@contoh.id', 'password' => 'rahasia1'])->json('token');
        $this->postJson('/api/public/stores/toko-ani/account/forgot/options', ['phone' => '081234567890'])->assertJsonPath('email', 'b•••@contoh.id')->assertJsonPath('whatsapp', false);

        // The code is only in the email: capture it from the raw message.
        $code = null;
        \Illuminate\Support\Facades\Mail::shouldReceive('raw')->once()->andReturnUsing(function ($text) use (&$code) { preg_match('/\b(\d{6})\b/', $text, $m); $code = $m[1]; });
        $secret = $this->postJson('/api/public/stores/toko-ani/account/forgot', ['phone' => '081234567890', 'channel' => 'email'])->assertOk()->json('secret');
        $this->assertNotNull($code);

        $this->postJson('/api/public/stores/toko-ani/account/forgot/reset', ['secret' => $secret, 'password' => 'baru1234'])->assertStatus(422);
        $this->postJson('/api/public/stores/toko-ani/account/forgot/verify', ['secret' => $secret, 'code' => '000000'])->assertStatus(422);
        $this->postJson('/api/public/stores/toko-ani/account/forgot/verify', ['secret' => $secret, 'code' => $code])->assertOk();
        $this->postJson('/api/public/stores/toko-ani/account/forgot/reset', ['secret' => $secret, 'password' => 'baru1234'])->assertOk()->assertJsonStructure(['token']);

        $this->postJson('/api/public/stores/toko-ani/account/login', ['phone' => '081234567890', 'password' => 'baru1234'])->assertOk();
        $this->withHeaders(['X-Buyer-Token' => $old])->getJson('/api/public/stores/toko-ani/account')->assertUnauthorized();
        $this->flushHeaders();
        $this->postJson('/api/public/stores/toko-ani/account/forgot/reset', ['secret' => $secret, 'password' => 'lagi12345'])->assertStatus(422);
    }

    public function test_forgot_password_by_whatsapp_proves_the_number(): void
    {
        \App\Models\UserIntegration::create(['user_id' => $this->seller->id, 'provider' => 'whatsapp_cloud', 'webhook_token' => 'tok', 'status' => 'active',
            'credentials' => ['access_token' => 'EAAT'], 'settings' => ['phone_number_id' => '555', 'display_phone' => '+62 811-0000-555']]);
        $this->postJson('/api/public/stores/toko-ani/account/register', ['name' => 'Budi', 'phone' => '081234567890', 'password' => 'rahasia1']);
        $start = $this->postJson('/api/public/stores/toko-ani/account/forgot', ['phone' => '081234567890', 'channel' => 'whatsapp'])->assertOk();
        $this->assertStringContainsString('phone=628110000555', $start->json('wa_url'));
        [$secret, $code] = [$start->json('secret'), $start->json('code')];
        $inbound = fn ($from, $text) => $this->postJson('/api/whatsapp/webhook/tok', ['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => '555'],
            'messages' => [['from' => $from, 'id' => 'wamid.'.uniqid(), 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $text]]]]]]]]])->assertOk();

        $inbound('6289999999999', "Kode atur ulang kata sandi Toko Ani: {$code}");
        $this->postJson('/api/public/stores/toko-ani/account/forgot/status', ['secret' => $secret])->assertJsonPath('verified', false);
        $inbound('6281234567890', "Kode atur ulang kata sandi Toko Ani: {$code}");
        $this->postJson('/api/public/stores/toko-ani/account/forgot/status', ['secret' => $secret])->assertJsonPath('verified', true);
        $this->postJson('/api/public/stores/toko-ani/account/forgot/reset', ['secret' => $secret, 'password' => 'baru1234'])->assertOk();

        // An unknown number gets the same kind of answer, and it never verifies.
        $ghost = $this->postJson('/api/public/stores/toko-ani/account/forgot', ['phone' => '081277776666', 'channel' => 'whatsapp'])->assertOk();
        $inbound('6281277776666', "Kode: {$ghost->json('code')}");
        $this->postJson('/api/public/stores/toko-ani/account/forgot/status', ['secret' => $ghost->json('secret')])->assertJsonPath('verified', false);
    }

    public function test_images_in_store_chat(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $token = $this->postJson('/api/public/stores/toko-ani/account/register', ['name' => 'Budi', 'phone' => '081234567890', 'password' => 'rahasia1'])->json('token');
        $file = \Illuminate\Http\UploadedFile::fake()->image('paket.jpg', 400, 300);
        $this->withHeaders(['X-Buyer-Token' => $token])->post('/api/public/stores/toko-ani/account/messages/image', ['image' => $file], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('message.type', 'image');
        $this->withHeaders(['X-Buyer-Token' => $token])->post('/api/public/stores/toko-ani/account/messages/image', ['image' => \Illuminate\Http\UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->flushHeaders();

        Sanctum::actingAs($this->seller);
        $conv = collect($this->getJson('/api/chat?channel=store')->json('conversations'))->firstWhere('channel', 'store');
        $this->assertSame('[Gambar]', $conv['last_text']);
        $this->post("/api/chat/store/{$conv['source_id']}/image", ['to_id' => $conv['id'], 'file' => \Illuminate\Http\UploadedFile::fake()->image('balas.png')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('message.type', 'image');
        $this->assertCount(2, \Illuminate\Support\Facades\Storage::disk('public')->allFiles('store-chat'));
    }
}

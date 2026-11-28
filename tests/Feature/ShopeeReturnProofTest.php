<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\ShopeeReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Bukti sengketa retur Shopee: convert_image + upload_proof, query_proof, cancel_dispute, seller-arranged shipping proof. */
class ShopeeReturnProofTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private ShopeeReturn $ret;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);
        $this->user = User::factory()->create();
        $shop = new MarketplaceShop(['platform' => 'shopee', 'shop_id' => 1, 'shop_name' => 'T', 'status' => 'active', 'access_token' => 'a', 'refresh_token' => 'r', 'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(30)]);
        $shop->user_id = $this->user->id;
        $shop->save();
        $this->ret = ShopeeReturn::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $shop->id, 'return_sn' => 'R1', 'order_sn' => 'SN1', 'status' => 'JUDGING']);
        Sanctum::actingAs($this->user);
    }

    public function test_photos_are_converted_then_sent_as_dispute_proof(): void
    {
        Http::fake([
            '*/api/v2/returns/convert_image*' => Http::sequence()
                ->push(['response' => ['url' => 'https://cf.shopee/1.jpg', 'thumbnail' => 'https://cf.shopee/1_tn.jpg']])
                ->push(['response' => ['url' => 'https://cf.shopee/2.jpg', 'thumbnail' => 'https://cf.shopee/2_tn.jpg']]),
            '*/api/v2/returns/upload_proof*' => Http::response(['response' => null]),
        ]);

        $this->post("/api/marketplace/returns/{$this->ret->id}/proof", [
            'photos' => [UploadedFile::fake()->image('packing1.jpg'), UploadedFile::fake()->image('packing2.png')],
            'description' => 'Video packing menunjukkan 2 pcs masuk paket.',
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('message', '2 foto bukti terkirim ke Shopee.');

        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'convert_image') && $r->isMultipart()
            && collect($r->data())->contains(fn ($p) => ($p['name'] ?? null) === 'upload_image')
            && collect($r->data())->contains(fn ($p) => ($p['name'] ?? null) === 'return_sn' && $p['contents'] === 'R1'));
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'upload_proof') && $r['return_sn'] === 'R1'
            && $r['photo'] === [['url' => 'https://cf.shopee/1.jpg', 'thumbnail' => 'https://cf.shopee/1_tn.jpg'], ['url' => 'https://cf.shopee/2.jpg', 'thumbnail' => 'https://cf.shopee/2_tn.jpg']]
            && $r['description'] === 'Video packing menunjukkan 2 pcs masuk paket.');
    }

    public function test_query_proof_and_shipping_carrier(): void
    {
        Http::fake([
            '*/api/v2/returns/query_proof*' => Http::response(['response' => ['image' => [['url' => 'u1', 'thumbnail' => 't1']], 'video' => [['url' => 'v1', 'thumbnail' => 'vt']], 'description' => 'ok']]),
            '*/api/v2/returns/get_shipping_carrier*' => Http::response(['response' => [
                'is_shipping_proof_mandatory' => true, 'has_uploaded_seller_arrange_proof' => false,
                'shipping_proof_template' => [['is_tracking_number_required' => true, 'is_shipping_image_file_mandatory' => false]],
                'reverse_logistics_carrier_list' => [['reverse_logistics_carrier_id' => 7, 'reverse_logistics_carrier_name' => 'JNE']],
            ]]),
        ]);

        $this->getJson("/api/marketplace/returns/{$this->ret->id}/proof")->assertOk()
            ->assertJsonPath('images.0.url', 'u1')->assertJsonPath('videos.0.url', 'v1')->assertJsonPath('description', 'ok')
            ->assertJsonPath('shipping.mandatory', true)->assertJsonPath('shipping.tracking_required', true)
            ->assertJsonPath('shipping.carriers.0', ['id' => 7, 'name' => 'JNE']);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'query_proof') && $r->method() === 'GET' && str_contains($r->url(), 'return_sn=R1'));
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'get_shipping_carrier') && $r->method() === 'GET');
    }

    public function test_shipping_proof_and_cancel_dispute(): void
    {
        Http::fake([
            '*/api/v2/media_space/upload_image*' => Http::response(['response' => ['image_info' => ['image_id' => 'IMG1']]]),
            '*/api/v2/returns/upload_shipping_proof*' => Http::response(['response' => null]),
            '*/api/v2/returns/cancel_dispute*' => Http::response(['response' => ['return_sn' => 'R1', 'message' => 'success']]),
            '*/api/v2/returns/get_return_detail*' => Http::response(['response' => []]),
        ]);

        $this->post("/api/marketplace/returns/{$this->ret->id}/shipping-proof", [
            'carrier_id' => 7, 'carrier_name' => 'JNE', 'tracking_number' => 'JNE123', 'photos' => [UploadedFile::fake()->image('resi.jpg')],
        ], ['Accept' => 'application/json'])->assertOk();
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'upload_shipping_proof') && $r['reverse_logistics_carrier_id'] === 7
            && $r['tracking_number'] === 'JNE123' && $r['image_id_list'] === [['image_id' => 'IMG1']]);

        $this->postJson("/api/marketplace/returns/{$this->ret->id}/act", ['action' => 'cancel_dispute'])->assertStatus(422); // email required
        $this->postJson("/api/marketplace/returns/{$this->ret->id}/act", ['action' => 'cancel_dispute', 'email' => 'cs@toko.id'])
            ->assertOk()->assertJsonPath('message', 'Sengketa dibatalkan.');
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'cancel_dispute') && $r['email'] === 'cs@toko.id');
    }
}

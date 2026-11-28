<?php

namespace Tests\Feature;

use App\Models\MarketplaceShop;
use App\Models\User;
use App\Support\TikTok\TikTokShopClient;
use App\Support\TikTok\TikTokShopException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** TikTok Shop foundation: request signing, OAuth connect and the "belum dikonfigurasi" state. All HTTP is faked. */
class TikTokShopConnectTest extends TestCase
{
    use RefreshDatabase;

    private function configure(): void
    {
        config(['services.tiktok' => [
            'enabled' => true, 'app_key' => 'appkey123', 'app_secret' => 'secret456', 'service_id' => 'svc789',
            'api_host' => 'https://open-api.tiktokglobalshop.com', 'auth_host' => 'https://auth.tiktok-shops.com',
            'authorize_url' => 'https://services.tiktokshop.com/open/authorize', 'redirect' => 'https://app.test/api/tiktok/callback',
        ], 'services.frontend_url' => 'https://app.test']);
    }

    private function state(User $user, int $exp = 900): string
    {
        return urlencode(Crypt::encryptString(json_encode(['uid' => $user->id, 'exp' => time() + $exp, 'p' => 'tiktok'])));
    }

    public function test_signature_follows_the_documented_algorithm(): void
    {
        $this->configure();
        $path = '/order/202309/orders/search';
        $query = ['timestamp' => 1700000000, 'app_key' => 'appkey123', 'shop_cipher' => 'CIPH', 'page_size' => 50, 'sign' => 'x', 'access_token' => 'y'];
        $body = '{"order_status":"AWAITING_SHIPMENT"}';

        // sorted keys, sign & access_token left out, path first, body last, wrapped with the secret
        $expected = hash_hmac('sha256', 'secret456'.$path.'app_keyappkey123page_size50shop_cipherCIPHtimestamp1700000000'.$body.'secret456', 'secret456');
        $this->assertSame($expected, (new TikTokShopClient)->sign($path, $query, $body));
        $this->assertNotSame($expected, (new TikTokShopClient)->sign($path, $query, ''));
    }

    public function test_signed_shop_call_sends_cipher_token_header_and_valid_sign(): void
    {
        $this->configure();
        $user = User::factory()->create();
        $shop = MarketplaceShop::create([
            'user_id' => $user->id, 'platform' => 'tiktok', 'shop_id' => '7494049642642770725', 'shop_name' => 'T',
            'shop_cipher' => 'ROW_abc', 'access_token' => 'AT', 'refresh_token' => 'RT', 'access_expires_at' => now()->addDays(3),
        ]);
        Http::fake(['open-api.tiktokglobalshop.com/*' => Http::response(['code' => 0, 'message' => 'Success', 'data' => ['orders' => [], 'total_count' => 0]])]);

        (new TikTokShopClient)->searchOrders($shop, ['order_status' => 'AWAITING_SHIPMENT']);

        Http::assertSent(function (ClientRequest $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $path = parse_url($r->url(), PHP_URL_PATH);
            $sign = $q['sign'];

            return $path === '/order/202309/orders/search' && $q['shop_cipher'] === 'ROW_abc' && $q['app_key'] === 'appkey123'
                && $r->header('x-tts-access-token')[0] === 'AT' && ! isset($q['access_token'])
                && hash_equals((new TikTokShopClient)->sign($path, $q, $r->body()), $sign);
        });
    }

    public function test_error_code_throws_and_expired_token_is_refreshed(): void
    {
        $this->configure();
        $user = User::factory()->create();
        $shop = MarketplaceShop::create([
            'user_id' => $user->id, 'platform' => 'tiktok', 'shop_id' => '111', 'shop_name' => 'T', 'shop_cipher' => 'C',
            'access_token' => 'OLD', 'refresh_token' => 'RT', 'access_expires_at' => now()->subMinute(),
        ]);
        $newExp = now()->addDays(7)->timestamp;
        Http::fake([
            'auth.tiktok-shops.com/api/v2/token/refresh*' => Http::response(['code' => 0, 'data' => ['access_token' => 'NEW', 'refresh_token' => 'RT2', 'access_token_expire_in' => $newExp, 'refresh_token_expire_in' => now()->addDays(60)->timestamp]]),
            'open-api.tiktokglobalshop.com/*' => Http::response(['code' => 105001, 'message' => 'Invalid parameter', 'data' => null]),
        ]);

        try {
            (new TikTokShopClient)->orderDetail($shop, ['576']);
            $this->fail('expected exception');
        } catch (TikTokShopException $e) {
            $this->assertSame('105001', $e->errorCode);
        }
        $shop->refresh();
        $this->assertSame(['NEW', 'RT2', $newExp], [$shop->access_token, $shop->refresh_token, $shop->access_expires_at->timestamp]);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'open-api') && $r->header('x-tts-access-token')[0] === 'NEW');
    }

    public function test_webhook_signature(): void
    {
        $this->configure();
        $body = '{"type":1,"shop_id":"111","data":{"order_id":"576"}}';
        $c = new TikTokShopClient;
        $this->assertTrue($c->verifyWebhook($body, hash_hmac('sha256', 'appkey123'.$body, 'secret456')));
        $this->assertFalse($c->verifyWebhook($body, 'bad'));
        $this->assertFalse($c->verifyWebhook($body, null));
    }

    public function test_not_configured_shows_on_shop_list_and_blocks_connect(): void
    {
        config(['services.tiktok.enabled' => true, 'services.tiktok.app_key' => null, 'services.tiktok.app_secret' => null, 'services.tiktok.service_id' => null]);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/marketplace/shops')->assertOk()->assertJsonPath('tiktok.configured', false);
        $this->postJson('/api/marketplace/tiktok/connect')->assertStatus(422)->assertJsonFragment(['message' => \App\Http\Controllers\Api\TikTokShopController::NOT_CONFIGURED]);
    }

    public function test_connect_returns_official_authorize_url(): void
    {
        $this->configure();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/marketplace/shops')->assertJsonPath('tiktok.configured', true)->assertJsonPath('tiktok.redirect_url', 'https://app.test/api/tiktok/callback');
        $url = $this->postJson('/api/marketplace/tiktok/connect')->assertOk()->json('url');
        $this->assertStringStartsWith('https://services.tiktokshop.com/open/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('svc789', $q['service_id']);
        $this->assertSame('tiktok', json_decode(Crypt::decryptString($q['state']), true)['p']);
    }

    public function test_callback_saves_every_granted_shop_and_lands_on_public_page(): void
    {
        $this->configure();
        $user = User::factory()->create(['store_name' => 'Rina Beauty']);
        $user->forceFill(['plan' => 'bisnis', 'plan_billing' => 'monthly', 'plan_expires_at' => now()->addDays(20)])->save();
        Http::fake([
            'auth.tiktok-shops.com/api/v2/token/get*' => Http::response(['code' => 0, 'message' => 'success', 'data' => [
                'access_token' => 'AT', 'refresh_token' => 'RT', 'open_id' => 'OPEN1',
                'access_token_expire_in' => now()->addDays(7)->timestamp, 'refresh_token_expire_in' => now()->addDays(60)->timestamp,
            ]]),
            'open-api.tiktokglobalshop.com/authorization/202309/shops*' => Http::response(['code' => 0, 'data' => ['shops' => [
                ['id' => '7494049642642770725', 'name' => 'Rina TikTok', 'region' => 'ID', 'seller_type' => 'LOCAL', 'cipher' => 'ROW_1', 'code' => 'IDLC1'],
                ['id' => '7494049642642770726', 'name' => 'Rina Tokopedia', 'region' => 'ID', 'seller_type' => 'LOCAL', 'cipher' => 'ROW_2', 'code' => 'IDLC2'],
            ]]]),
        ]);

        $loc = $this->get('/api/tiktok/callback?code=AUTH&state='.$this->state($user))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://app.test/tiktok-terhubung?', $loc);
        parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
        $this->assertSame(['Rina TikTok, Rina Tokopedia', '2', 'Rina Beauty'], [$q['shop'], $q['count'], $q['store']]);

        $shops = MarketplaceShop::where('user_id', $user->id)->where('platform', 'tiktok')->orderBy('shop_cipher')->get();
        $this->assertCount(2, $shops);
        $this->assertSame(['ROW_1', 'IDLC1', 'OPEN1', 'AT', 'active'], [$shops[0]->shop_cipher, $shops[0]->shop_code, $shops[0]->open_id, $shops[0]->access_token, $shops[0]->status]);
        $this->assertSame('7494049642642770725', (string) $shops[0]->shop_id);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'token/get') && $r['auth_code'] === 'AUTH' && $r['grant_type'] === 'authorized_code');

        // Reconnecting updates the same rows instead of adding new ones.
        $this->get('/api/tiktok/callback?code=AUTH2&state='.$this->state($user))->assertRedirect();
        $this->assertSame(2, MarketplaceShop::where('platform', 'tiktok')->count());
    }

    public function test_callback_respects_the_plan_shop_quota(): void
    {
        $this->configure();
        $user = User::factory()->create(); // free plan: 1 shop
        Http::fake([
            'auth.tiktok-shops.com/*' => Http::response(['code' => 0, 'data' => ['access_token' => 'AT', 'refresh_token' => 'RT']]),
            'open-api.tiktokglobalshop.com/*' => Http::response(['code' => 0, 'data' => ['shops' => [
                ['id' => '1', 'name' => 'A', 'cipher' => 'C1'], ['id' => '2', 'name' => 'B', 'cipher' => 'C2'],
            ]]]),
        ]);

        $this->get('/api/tiktok/callback?code=X&state='.$this->state($user))->assertRedirect();
        $this->assertSame(['A'], MarketplaceShop::pluck('shop_name')->all());
    }

    public function test_callback_rejects_bad_state_and_token_errors(): void
    {
        $this->configure();
        $user = User::factory()->create();

        $this->assertStringContainsString('tidak%20valid', str_replace('+', '%20', $this->get('/api/tiktok/callback?code=A&state=garbage')->headers->get('Location')));
        $this->assertStringContainsString('error=', $this->get('/api/tiktok/callback?code=A&state='.$this->state($user, -10))->headers->get('Location'));
        $this->assertStringContainsString('dibatalkan', urldecode($this->get('/api/tiktok/callback?state='.$this->state($user))->headers->get('Location')));

        Http::fake(['auth.tiktok-shops.com/*' => Http::response(['code' => 36004004, 'message' => 'auth code expired'])]);
        $loc = urldecode($this->get('/api/tiktok/callback?code=OLD&state='.$this->state($user))->headers->get('Location'));
        $this->assertStringContainsString('auth code expired', $loc);
        $this->assertSame(0, MarketplaceShop::count());
    }

    public function test_tiktok_shops_stay_out_of_shopee_sync(): void
    {
        $this->configure();
        $user = User::factory()->create();
        $shop = MarketplaceShop::create(['user_id' => $user->id, 'platform' => 'tiktok', 'shop_id' => '1', 'shop_name' => 'T', 'shop_cipher' => 'C', 'access_token' => 'AT']);
        Http::fake();
        Sanctum::actingAs($user);

        $this->postJson("/api/marketplace/shops/{$shop->id}/sync")->assertOk()->assertJsonPath('result', []);
        $this->artisan('marketplace:sync')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_paste_url_fallback_connects_for_the_signed_in_user_only(): void
    {
        $this->configure();
        $user = User::factory()->create();
        Http::fake([
            'auth.tiktok-shops.com/*' => Http::response(['code' => 0, 'data' => ['access_token' => 'AT', 'refresh_token' => 'RT']]),
            'open-api.tiktokglobalshop.com/*' => Http::response(['code' => 0, 'data' => ['shops' => [['id' => '5', 'name' => 'Lokal', 'cipher' => 'C5']]]]),
        ]);
        $url = 'https://pesaninn.my.id/api/tiktok/callback?code=AUTH&state='.$this->state($user);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/marketplace/tiktok/complete', ['url' => $url])->assertStatus(422);

        Sanctum::actingAs($user);
        $this->postJson('/api/marketplace/tiktok/complete', ['url' => 'https://x.test/?foo=1'])->assertStatus(422);
        $this->postJson('/api/marketplace/tiktok/complete', ['url' => $url])->assertOk()->assertJsonPath('shops.0.shop_name', 'Lokal');
        $this->assertSame('C5', MarketplaceShop::where('user_id', $user->id)->value('shop_cipher'));
    }

    public function test_hidden_and_blocked_while_feature_flag_is_off(): void
    {
        $this->configure();
        config(['services.tiktok.enabled' => false]);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/marketplace/shops')->assertOk()->assertJsonPath('tiktok.enabled', false);
        $this->postJson('/api/marketplace/tiktok/connect')->assertNotFound();
        $this->postJson('/api/marketplace/tiktok/complete', ['url' => 'https://x.test/?code=a&state=b'])->assertNotFound();
    }
}

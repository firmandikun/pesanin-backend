<?php

namespace Tests\Feature;

use App\Jobs\PublishShopeeVideo;
use App\Jobs\RenderShopeeVideo;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceShop;
use App\Models\ShopeeVideo;
use App\Models\ShopeeVideoAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

/** Video Shopee: authorisation (auth_type=seller → user_id per shop), video from product photos, upload + post. */
class ShopeeVideoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MarketplaceShop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopee_video.partner_id' => 1254077, 'services.shopee_video.partner_key' => 'testkey', 'services.shopee_video.host' => 'https://sv.test']);
        $this->user = User::factory()->create();
        $this->shop = MarketplaceShop::create(['user_id' => $this->user->id, 'platform' => 'shopee', 'shop_id' => 555, 'shop_name' => 'Gembok Jogja', 'status' => 'active', 'is_demo' => true]);
    }

    private function listing(): MarketplaceListing
    {
        return MarketplaceListing::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'item_id' => 9001, 'model_id' => 0,
            'name' => 'Kaos Oversize Cotton Combed', 'price' => 99000, 'stock' => 5, 'image' => 'https://cf.shopee.co.id/file/abc']);
    }

    public function test_authorization_stores_one_account_per_shopee_user(): void
    {
        Http::fake(['sv.test/api/v2/auth/token/get*' => Http::response(['error' => '', 'shop_id_list' => [555], 'user_id_list' => [777], 'access_token' => 'AT', 'refresh_token' => 'RT', 'expire_in' => 14400])]);
        $state = Crypt::encryptString(json_encode(['uid' => $this->user->id, 'exp' => now()->addMinutes(5)->timestamp]));

        $this->get('/api/shopee-video/callback?code=C1&state='.urlencode($state))->assertRedirectContains('/marketplace/video?connected=1');

        $acc = ShopeeVideoAccount::sole();
        $this->assertSame([777, 555, $this->shop->id, 'AT'], [(int) $acc->shopee_user_id, (int) $acc->shop_id, $acc->marketplace_shop_id, $acc->access_token]);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'partner_id=1254077') && $r['code'] === 'C1');

        Sanctum::actingAs($this->user);
        $this->getJson('/api/shopee-video/status')->assertOk()->assertJsonPath('configured', true)->assertJsonPath('accounts.0.shop_name', 'Gembok Jogja');
        $url = $this->postJson('/api/shopee-video/authorize')->assertOk()->json('url');
        $this->assertStringContainsString('auth_type=seller', $url);
        $this->assertStringContainsString('response_type=code', $url);
    }

    public function test_store_queues_one_render_per_product(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->user);
        $l = $this->listing();
        $variant = MarketplaceListing::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'item_id' => 9001, 'model_id' => 2, 'name' => 'Kaos Oversize Cotton Combed', 'price' => 99000, 'stock' => 1]);

        $res = $this->postJson('/api/shopee-video/videos', ['listing_ids' => [$l->id, $variant->id], 'template' => 'promo', 'texts' => [$l->id => ['original_price' => 150000, 'bullets' => ['Adem']]]])
            ->assertCreated()->json('videos');

        $this->assertCount(1, $res);
        $v = ShopeeVideo::sole();
        $this->assertSame(['queued', 'promo', 150000, [9001]], [$v->status, $v->template, $v->spec['original_price'], $v->linked_item_ids]);
        Queue::assertPushed(RenderShopeeVideo::class, fn ($j) => $j->videoId === $v->id && $j->connection === 'database');

        $this->postJson('/api/shopee-video/videos', ['listing_ids' => [$l->id], 'template' => 'nope'])->assertUnprocessable();
    }

    public function test_render_job_makes_a_vertical_mp4(): void
    {
        if (! (new ExecutableFinder)->find('ffmpeg')) {
            $this->markTestSkipped('ffmpeg tidak terpasang');
        }
        $img = tempnam(sys_get_temp_dir(), 'img').'.png';
        $gd = imagecreatetruecolor(400, 500);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 240, 200, 180));
        imagepng($gd, $img);
        $v = ShopeeVideo::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'item_id' => 9001, 'title' => 'Kaos', 'template' => 'fitur', 'status' => 'queued',
            'spec' => ['images' => [$img, $img], 'title' => 'Kaos 100% katun', 'price' => 99000, 'bullets' => ['Adem', 'Rapi'], 'shop_name' => 'Gembok Jogja']]);

        (new RenderShopeeVideo($v->id))->handle();

        $v->refresh();
        $this->assertSame('ready', $v->status, (string) $v->error);
        $this->assertTrue(Storage::disk('local')->exists($v->file_path));
        $this->assertGreaterThan(3, $v->duration);
        Storage::disk('local')->delete($v->file_path);
    }

    public function test_publish_uploads_sets_info_and_posts(): void
    {
        Storage::disk('local')->put('shopee-videos/t/1.mp4', str_repeat('x', 2500));
        $acc = ShopeeVideoAccount::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'shopee_user_id' => 777, 'shop_id' => 555,
            'access_token' => 'AT', 'refresh_token' => 'RT', 'access_expires_at' => now()->addHours(3)]);
        $v = ShopeeVideo::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'item_id' => 9001, 'title' => 'Kaos', 'template' => 'showcase',
            'status' => 'ready', 'spec' => [], 'file_path' => 'shopee-videos/t/1.mp4', 'duration' => 11, 'linked_item_ids' => [9001]]);
        Http::fake([
            'sv.test/api/v2/media/init_video_upload*' => Http::response(['error' => '', 'response' => ['video_upload_id' => 'sg-1', 'part_size' => 1000]]),
            'sv.test/api/v2/media/upload_video_part*' => Http::response(['error' => '']),
            'sv.test/api/v2/media/complete_video_upload*' => Http::response(['error' => '']),
            'sv.test/api/v2/media/get_video_upload_result*' => Http::response(['error' => '', 'response' => ['status' => 'SUCCEEDED', 'video_info' => ['duration' => 11]]]),
            'sv.test/api/v2/video/get_cover_list*' => Http::response(['error' => '', 'response' => ['image_url_list' => ['c0', 'c1', 'c2', 'c3']]]),
            'sv.test/api/v2/video/edit_video_info*' => Http::response(['error' => '', 'response' => ['success_list' => ['sg-1'], 'failure_list' => []]]),
            'sv.test/api/v2/video/post_video*' => Http::response(['error' => '', 'response' => ['success_list' => ['sg-1']]]),
        ]);
        Queue::fake();
        Sanctum::actingAs($this->user);

        $this->postJson("/api/shopee-video/videos/{$v->id}/publish", ['account_id' => $acc->id, 'caption' => 'Kaos adem', 'scheduled_at' => now()->addMinutes(5)->toIso8601String()])
            ->assertUnprocessable(); // Shopee: at least 15 minutes ahead
        $this->postJson("/api/shopee-video/videos/{$v->id}/publish", ['account_id' => $acc->id, 'caption' => 'Kaos adem'])->assertOk()->assertJsonPath('status', 'uploading');
        Queue::assertPushed(PublishShopeeVideo::class, fn ($j) => $j->connection === 'database');

        (new PublishShopeeVideo($v->id))->handle();

        $v->refresh();
        $this->assertSame(['posted', 'sg-1', 'c2'], [$v->status, $v->video_upload_id, $v->cover_url], (string) $v->error);
        Http::assertSentCount(9); // init, 3 parts, complete, result, covers, edit, post
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'edit_video_info') && str_contains($r->url(), 'user_id=777')
            && $r['video_upload_list'][0]['item_info'] === [['item_id' => 9001]] && $r['video_upload_list'][0]['aigc_label'] === false
            && $r['video_upload_list'][0]['scheduled_info'] === ['scheduled_post' => false]);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'init_video_upload') && $r['business'] === 3 && $r['scene'] === 1 && ! str_contains($r->url(), 'user_id'));
        Storage::disk('local')->delete('shopee-videos/t/1.mp4');
    }

    public function test_publish_requeues_itself_while_shopee_is_transcoding(): void
    {
        $acc = ShopeeVideoAccount::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'shopee_user_id' => 777, 'shop_id' => 555,
            'access_token' => 'AT', 'refresh_token' => 'RT', 'access_expires_at' => now()->addHours(3)]);
        $v = ShopeeVideo::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'item_id' => 9001, 'title' => 'Kaos', 'template' => 'showcase',
            'status' => 'uploading', 'spec' => [], 'duration' => 11, 'video_upload_id' => 'sg-1', 'shopee_video_account_id' => $acc->id]);
        Http::fake(['sv.test/api/v2/media/get_video_upload_result*' => Http::sequence()
            ->push(['error' => '', 'response' => ['status' => 'TRANSCODING']])
            ->push(['error' => '', 'response' => ['status' => 'TRANSCODING']])
            ->push(['error' => '', 'response' => ['status' => 'FAILED', 'reason' => 'rusak']])]);
        Queue::fake();

        (new PublishShopeeVideo($v->id, false, true))->handle();
        $this->assertSame(['uploading', 'sg-1'], [$v->fresh()->status, $v->fresh()->video_upload_id]);
        Queue::assertPushed(PublishShopeeVideo::class, fn ($j) => $j->checks === 1 && ! $j->allowDuet && $j->delay === PublishShopeeVideo::CHECK_SECONDS);

        (new PublishShopeeVideo($v->id, checks: PublishShopeeVideo::MAX_CHECKS))->handle();
        $this->assertSame(['failed', 'sg-1'], [$v->fresh()->status, $v->fresh()->video_upload_id]); // retry resumes this upload
        Queue::assertPushed(PublishShopeeVideo::class, 1);

        $v->fresh()->update(['status' => 'uploading']);
        (new PublishShopeeVideo($v->id))->handle();
        $this->assertSame(['failed', null], [$v->fresh()->status, $v->fresh()->video_upload_id]); // Shopee gave up: upload again
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'post_video'));
    }

    public function test_killed_publish_does_not_stay_uploading(): void
    {
        $v = ShopeeVideo::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'item_id' => 9001, 'title' => 'Kaos', 'template' => 'showcase', 'status' => 'uploading', 'spec' => []]);
        (new PublishShopeeVideo($v->id))->failed(null);
        $this->assertSame('failed', $v->fresh()->status);
    }

    public function test_feed_image_is_rendered_from_the_product_photo(): void
    {
        if (! (new ExecutableFinder)->find('ffmpeg')) {
            $this->markTestSkipped('ffmpeg tidak terpasang');
        }
        $img = sys_get_temp_dir().'/feed_src_'.uniqid().'.jpg';
        $gd = imagecreatetruecolor(600, 800);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 220, 80, 100));
        imagejpeg($gd, $img);
        $l = $this->listing();
        $l->update(['image' => $img]);
        Sanctum::actingAs($this->user);

        foreach (['promo', 'clean', 'bold', 'split'] as $tpl) {
            $res = $this->postJson('/api/shopee-video/feed', ['listing_id' => $l->id, 'template' => $tpl, 'size' => '3:4', 'original_price' => 149000,
                'badge' => 'Gratis Ongkir', 'bullets' => ['Adem', "Isi 'dua' : 100%"]]);
            $res->assertOk()->assertJsonPath('filename', "feed-9001-{$tpl}-3x4.jpg");
            $jpg = base64_decode(substr($res->json('image'), strlen('data:image/jpeg;base64,')));
            [$w, $h] = getimagesizefromstring($jpg);
            $this->assertSame([1080, 1440], [$w, $h], $tpl);
        }
        // Someone else's product is not reachable.
        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->postJson('/api/shopee-video/feed', ['listing_id' => $l->id, 'template' => 'promo', 'size' => '1:1'])->assertNotFound();
        @unlink($img);
    }

    public function test_ai_copy_uses_claude_and_respects_the_daily_quota(): void
    {
        config(['services.anthropic.key' => 'sk-test', 'services.anthropic.base_url' => 'https://ai.test', 'services.anthropic.daily_limit' => 2]);
        Http::fake(['ai.test/v1/messages' => Http::response(['content' => [['type' => 'text', 'text' => 'Berikut: {"title":"Kaos Oversize","hook":"Gerah pakai kaos tebal?","bullets":["Katun combed adem","Jahitan rapi","Ukuran M-XXL"],"cta":"Klik keranjang kuning!","caption":"Kaos adem buat harian #kaos #ootd","badge":"promo"}']]])]);
        $l = $this->listing();
        Sanctum::actingAs($this->user);

        $this->getJson('/api/shopee-video/status')->assertJsonPath('ai', true);
        $this->postJson('/api/shopee-video/ai-copy', ['listing_id' => $l->id])->assertOk()
            ->assertJsonPath('hook', 'Gerah pakai kaos tebal?')->assertJsonPath('bullets.2', 'Ukuran M-XXL')
            ->assertJsonPath('badge', 'PROMO')->assertJsonPath('remaining', 1);
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('x-api-key', 'sk-test') && str_contains($r['messages'][0]['content'], 'Kaos Oversize Cotton Combed'));

        $v = ShopeeVideo::create(['user_id' => $this->user->id, 'marketplace_shop_id' => $this->shop->id, 'item_id' => 9001, 'title' => 'x', 'template' => 'showcase', 'status' => 'ready', 'spec' => []]);
        $this->postJson('/api/shopee-video/ai-copy', ['video_id' => $v->id])->assertOk()->assertJsonPath('remaining', 0);
        $this->postJson('/api/shopee-video/ai-copy', ['listing_id' => $l->id])->assertStatus(429);
    }

    public function test_ai_copy_is_off_without_a_key(): void
    {
        config(['services.anthropic.key' => '']);
        Sanctum::actingAs($this->user);
        $this->getJson('/api/shopee-video/status')->assertJsonPath('ai', false);
        $this->postJson('/api/shopee-video/ai-copy', ['listing_id' => $this->listing()->id])->assertStatus(422);
    }
}

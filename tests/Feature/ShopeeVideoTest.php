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
        Http::fake(['sv.test/api/v2/public/get_access_token*' => Http::response(['error' => '', 'shop_id_list' => [555], 'user_id_list' => [777], 'access_token' => 'AT', 'refresh_token' => 'RT', 'expire_in' => 14400])]);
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
        Queue::assertPushed(RenderShopeeVideo::class, fn ($j) => $j->videoId === $v->id);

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
        Queue::assertPushed(PublishShopeeVideo::class);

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
}

<?php

namespace App\Jobs;

use App\Models\ShopeeVideo;
use App\Support\Shopee\ShopeeClient;
use App\Support\Video\VideoRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Render one product video with ffmpeg, off the web request (php-fpm must never wait on this). */
class RenderShopeeVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $videoId)
    {
        $this->onConnection(config('services.shopee_video.queue', 'database'));
    }

    public function handle(): void
    {
        $v = ShopeeVideo::with('shop')->find($this->videoId);
        if (! $v || ! in_array($v->status, ['queued', 'failed'], true)) {
            return;
        }
        $v->update(['status' => 'rendering', 'error' => null]);
        try {
            $spec = $v->spec;
            // All of the product's photos (the listing row keeps only the first one).
            if ($v->item_id && $v->shop && ! $v->shop->is_demo && count($spec['images'] ?? []) < 2) {
                try {
                    $info = (new ShopeeClient)->itemBaseInfo($v->shop, [(int) $v->item_id]);
                    $urls = $info['item_list'][0]['image']['image_url_list'] ?? [];
                    if ($urls) {
                        $spec['images'] = array_slice($urls, 0, 5);
                    }
                } catch (Throwable) {
                    // keep the listing photo
                }
            }
            $rel = 'shopee-videos/'.$v->user_id.'/'.$v->id.'.mp4';
            Storage::disk('local')->makeDirectory(dirname($rel));
            $res = (new VideoRenderer)->render($v->template, $spec, Storage::disk('local')->path($rel));
            $v->update(['status' => 'ready', 'spec' => $spec, 'file_path' => $rel, 'duration' => $res['duration'], 'file_size' => $res['size']]);
        } catch (Throwable $e) {
            $v->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 480)]);
        }
    }
}

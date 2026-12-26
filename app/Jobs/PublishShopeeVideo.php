<?php

namespace App\Jobs;

use App\Models\ShopeeVideo;
use App\Support\Shopee\ShopeeException;
use App\Support\Shopee\ShopeeVideoClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Upload a rendered video to Shopee, set its post info, then post it now or leave it scheduled. Shopee transcodes the
 * upload for minutes: instead of waiting, the job queues itself again, so it never holds up the queue worker (which
 * also runs the order sync). Always on the database queue, never inside the web request.
 */
class PublishShopeeVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const CHECK_SECONDS = 10;

    /** About 30 minutes of transcoding. */
    public const MAX_CHECKS = 180;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $videoId, public bool $allowDuet = true, public bool $allowStitch = true, public int $checks = 0)
    {
        $this->onConnection(config('services.shopee_video.queue', 'database'));
    }

    public function handle(): void
    {
        $v = ShopeeVideo::with('account')->find($this->videoId);
        if (! $v || $v->status !== 'uploading' || ! $v->account) {
            return;
        }
        $api = new ShopeeVideoClient;
        try {
            if (! $v->video_upload_id) {
                $v->update(['video_upload_id' => $api->uploadVideo(Storage::disk('local')->path($v->file_path), (int) $v->duration)]);
            }
            $up = $api->uploadResult($v->video_upload_id);
            if ($up === null) {
                if ($this->checks >= self::MAX_CHECKS) {
                    throw new ShopeeException('Shopee masih memproses video. Coba posting lagi beberapa menit lagi.', 'video_processing');
                }
                self::dispatch($v->id, $this->allowDuet, $this->allowStitch, $this->checks + 1)->delay(self::CHECK_SECONDS);

                return;
            }
            $covers = $api->coverList($v->account, $v->video_upload_id);
            $cover = $covers[min(2, max(0, count($covers) - 1))] ?? ($up['video_info']['video_thumbnail_url'] ?? null);
            if (! $cover) {
                throw new \RuntimeException('Shopee belum memberi gambar sampul untuk video ini.');
            }
            $at = $v->scheduled_at?->getTimestampMs();
            $api->editVideoInfo($v->account, $v->video_upload_id, $cover, (string) $v->caption, $v->linked_item_ids ?? [], $at, $this->allowDuet, $this->allowStitch, false);
            if ($at) {
                $v->update(['status' => 'scheduled', 'cover_url' => $cover, 'error' => null]);

                return;
            }
            $api->postVideo($v->account, $v->video_upload_id);
            $v->update(['status' => 'posted', 'cover_url' => $cover, 'posted_at' => now(), 'error' => null]);
        } catch (Throwable $e) {
            // Shopee gave up on this upload: the next try has to upload the file again.
            $gone = $e instanceof ShopeeException && in_array($e->errorCode, ['video_failed', 'video_cancelled'], true);
            $v->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 480)] + ($gone ? ['video_upload_id' => null] : []));
        }
    }

    /** Killed by the worker (timeout): don't leave the video stuck on "Dikirim ke Shopee". */
    public function failed(?Throwable $e): void
    {
        ShopeeVideo::where('id', $this->videoId)->where('status', 'uploading')
            ->update(['status' => 'failed', 'error' => 'Pengiriman ke Shopee terputus. Cek Shopee Video dulu, lalu coba posting lagi.']);
    }
}

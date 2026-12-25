<?php

namespace App\Jobs;

use App\Models\ShopeeVideo;
use App\Support\Shopee\ShopeeVideoClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Upload a rendered video to Shopee, set its post info, then post it now or leave it scheduled. */
class PublishShopeeVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $videoId, public bool $allowDuet = true, public bool $allowStitch = true) {}

    public function handle(): void
    {
        $v = ShopeeVideo::with('account')->find($this->videoId);
        if (! $v || $v->status !== 'uploading' || ! $v->account) {
            return;
        }
        $api = new ShopeeVideoClient;
        $up = [];
        try {
            if (! $v->video_upload_id) {
                $up = $api->uploadVideo(Storage::disk('local')->path($v->file_path), (int) $v->duration);
                $v->update(['video_upload_id' => $up['video_upload_id']]);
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
            $v->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 480)]);
        }
    }
}

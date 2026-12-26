<?php

namespace App\Support\Shopee;

use App\Models\ShopeeVideoAccount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Shopee Video ("pesanin video" app, type Shopee Video Management). Developer Guide 706 + 669 §3:
 * - authorise at {auth_host}/auth?auth_type=seller; the code gives shop_id_list + user_id_list (same order);
 * - v2.media.* (upload) is signed partner_id + path + timestamp;
 * - v2.video.* is signed partner_id + path + timestamp + access_token + user_id, with user_id in the query.
 */
class ShopeeVideoClient
{
    private int $partnerId;

    private string $partnerKey;

    private string $host;

    public function __construct()
    {
        $this->partnerId = (int) config('services.shopee_video.partner_id');
        $this->partnerKey = (string) config('services.shopee_video.partner_key');
        $this->host = (string) config('services.shopee_video.host');
    }

    public static function configured(): bool
    {
        return config('services.shopee_video.partner_id') && config('services.shopee_video.partner_key');
    }

    public function sign(string $path, int $ts, ?string $accessToken = null, ?int $userId = null): string
    {
        return hash_hmac('sha256', $this->partnerId.$path.$ts.($accessToken ?? '').($userId ?? ''), $this->partnerKey);
    }

    // ── Authorisation ──────────────────────────────────────────────

    public function authUrl(string $state): string
    {
        return rtrim((string) config('services.shopee_video.auth_host'), '/').'/auth?'.http_build_query([
            'partner_id' => $this->partnerId, 'auth_type' => 'seller', 'redirect_uri' => config('services.shopee_video.redirect'),
            'response_type' => 'code', 'state' => $state,
        ]);
    }

    /** @return array{shop_id_list?: int[], user_id_list?: int[], access_token: string, refresh_token: string, expire_in: int} */
    public function getToken(string $code, ?int $shopId = null): array
    {
        // Verified on sandbox: /public/get_access_token returns error_not_found; auth/token/get works.
        return $this->partnerPost('/api/v2/auth/token/get', array_filter(['code' => $code, 'partner_id' => $this->partnerId, 'shop_id' => $shopId]));
    }

    public function refreshToken(string $refreshToken, int $userId): array
    {
        return $this->partnerPost('/api/v2/auth/access_token/get', ['refresh_token' => $refreshToken, 'user_id' => $userId, 'partner_id' => $this->partnerId]);
    }

    /** Refresh shortly before the 4-hour access token runs out (one refresh at a time per account). */
    public function ensureFresh(ShopeeVideoAccount $acc): void
    {
        if ($acc->access_expires_at && $acc->access_expires_at->gt(now()->addMinutes(10))) {
            return;
        }
        Cache::lock("shopee_video:refresh:{$acc->id}", 30)->block(20, function () use ($acc) {
            $acc->refresh();
            if ($acc->access_expires_at && $acc->access_expires_at->gt(now()->addMinutes(10))) {
                return;
            }
            try {
                $t = $this->refreshToken($acc->refresh_token, (int) $acc->shopee_user_id);
            } catch (ShopeeException $e) {
                $acc->update(['status' => 'expired', 'last_error' => mb_substr($e->getMessage(), 0, 250)]);
                throw $e;
            }
            $acc->update([
                'access_token' => $t['access_token'], 'refresh_token' => $t['refresh_token'] ?? $acc->refresh_token,
                'access_expires_at' => now()->addSeconds((int) ($t['expire_in'] ?? 14400)), 'refresh_expires_at' => now()->addDays(30),
                'status' => 'active', 'last_error' => null,
            ]);
        });
    }

    // ── Upload (v2.media.*, business 3 = video, scene 1 = Shopee Video) ──

    /** Upload a local MP4 and return its video_upload_id; Shopee then transcodes it (see uploadResult()). */
    public function uploadVideo(string $file, int $duration): string
    {
        $size = filesize($file);
        $init = $this->partnerPost('/api/v2/media/init_video_upload', [
            'business' => 3, 'scene' => 1, 'file_name' => basename($file), 'file_size' => $size, 'duration' => $duration,
        ]);
        $id = (string) $init['video_upload_id'];
        $partSize = max(1, (int) ($init['part_size'] ?? 10 * 1024 * 1024));

        $fh = fopen($file, 'rb');
        try {
            for ($seq = 0; ! feof($fh); $seq++) {
                $chunk = fread($fh, $partSize);
                if ($chunk === '' || $chunk === false) {
                    break;
                }
                $this->uploadPart($id, $seq, $chunk);
            }
        } finally {
            fclose($fh);
        }
        $this->partnerPost('/api/v2/media/complete_video_upload', ['video_upload_id' => $id], 120);

        return $id;
    }

    /**
     * Transcoding result of an uploaded video: null while Shopee is still working on it (can take minutes).
     *
     * @throws ShopeeException video_failed / video_cancelled when Shopee gave up on this upload
     */
    public function uploadResult(string $uploadId): ?array
    {
        $r = $this->partnerGet('/api/v2/media/get_video_upload_result', ['video_upload_id' => $uploadId]);
        $status = (string) ($r['status'] ?? '');
        if (in_array($status, ['FAILED', 'CANCELLED'], true)) {
            throw new ShopeeException('Shopee gagal memproses video: '.((string) ($r['reason'] ?? '') ?: $status), 'video_'.strtolower($status));
        }

        // v2.media answers SUCCEED (seen live), v2.media_space SUCCEEDED: accept both.
        return in_array($status, ['SUCCEED', 'SUCCEEDED'], true) ? $r : null;
    }

    private function uploadPart(string $id, int $seq, string $chunk): void
    {
        $path = '/api/v2/media/upload_video_part';
        $ts = time();
        $url = $this->host.$path.'?'.http_build_query(['partner_id' => $this->partnerId, 'timestamp' => $ts, 'sign' => $this->sign($path, $ts)]);
        $res = Http::timeout(120)->acceptJson()
            ->attach('part_content', $chunk, 'part'.$seq.'.mp4')
            ->post($url, ['video_upload_id' => $id, 'part_seq' => $seq, 'part_md5' => md5($chunk)]);
        $this->unwrap($res->json() ?? [], $res->status());
    }

    // ── Shopee Video (v2.video.*, user-signed) ─────────────────────

    /** @return string[] frame urls to choose the cover from */
    public function coverList(ShopeeVideoAccount $acc, string $uploadId): array
    {
        return $this->userRequest($acc, 'GET', '/api/v2/video/get_cover_list', ['video_upload_id' => $uploadId])['image_url_list'] ?? [];
    }

    /**
     * Set caption, cover, linked products (≤6) and schedule of a draft. $scheduledAt null = post now via postVideo().
     *
     * @param  int[]  $itemIds
     */
    public function editVideoInfo(ShopeeVideoAccount $acc, string $uploadId, string $cover, string $caption, array $itemIds, ?int $scheduledAtMs, bool $allowDuet = true, bool $allowStitch = true, bool $aigc = false): array
    {
        $res = $this->userRequest($acc, 'POST', '/api/v2/video/edit_video_info', ['video_upload_list' => [array_filter([
            'video_upload_id' => $uploadId,
            'caption' => mb_substr($caption, 0, 150),
            'cover_image_url' => $cover,
            'item_info' => array_map(fn ($id) => ['item_id' => (int) $id], array_slice(array_values($itemIds), 0, 6)) ?: null,
            'allow_info' => ['allow_duet' => $allowDuet, 'allow_stitch' => $allowStitch],
            'scheduled_info' => $scheduledAtMs ? ['scheduled_post' => true, 'scheduled_post_time' => $scheduledAtMs] : ['scheduled_post' => false],
            'aigc_label' => $aigc,
        ], fn ($v) => $v !== null)]]);
        if (! empty($res['failure_list'])) {
            throw new ShopeeException((string) ($res['failure_list'][0]['failed_reason'] ?? 'Gagal menyimpan info video'), 'video_edit_failed');
        }

        return $res;
    }

    public function postVideo(ShopeeVideoAccount $acc, string $uploadId): array
    {
        $res = $this->userRequest($acc, 'POST', '/api/v2/video/post_video', ['video_upload_id_list' => [$uploadId]]);
        if (! empty($res['failure_list'])) {
            $f = $res['failure_list'][0];
            throw new ShopeeException((string) ($f['failed_reason'] ?? $f['fail_reason'] ?? 'Gagal memposting video'), 'video_post_failed');
        }

        return $res;
    }

    // ── Transport ──────────────────────────────────────────────────

    private function userRequest(ShopeeVideoAccount $acc, string $method, string $path, array $data): array
    {
        $this->ensureFresh($acc);
        $ts = time();
        $url = $this->host.$path.'?'.http_build_query([
            'partner_id' => $this->partnerId, 'timestamp' => $ts, 'access_token' => $acc->access_token,
            'user_id' => (int) $acc->shopee_user_id, 'sign' => $this->sign($path, $ts, $acc->access_token, (int) $acc->shopee_user_id),
        ]);
        $http = Http::timeout(30)->acceptJson();
        $res = $method === 'GET'
            ? $http->get($url.'&'.http_build_query($data))
            : $http->withBody(json_encode($data, JSON_UNESCAPED_SLASHES), 'application/json')->post($url);

        return $this->unwrap($res->json() ?? [], $res->status());
    }

    private function partnerPost(string $path, array $body, int $timeout = 30): array
    {
        $ts = time();
        $url = $this->host.$path.'?'.http_build_query(['partner_id' => $this->partnerId, 'timestamp' => $ts, 'sign' => $this->sign($path, $ts)]);
        $res = Http::timeout($timeout)->acceptJson()->withBody(json_encode($body, JSON_UNESCAPED_SLASHES), 'application/json')->post($url);

        return $this->unwrap($res->json() ?? [], $res->status());
    }

    private function partnerGet(string $path, array $params): array
    {
        $ts = time();
        $url = $this->host.$path.'?'.http_build_query(['partner_id' => $this->partnerId, 'timestamp' => $ts, 'sign' => $this->sign($path, $ts)] + $params);
        $res = Http::timeout(30)->acceptJson()->get($url);

        return $this->unwrap($res->json() ?? [], $res->status());
    }

    private function unwrap(array $json, int $status): array
    {
        if (! empty($json['error']) && $json['error'] !== '-') {
            throw new ShopeeException(($json['message'] ?? '') ?: $json['error'], (string) $json['error']);
        }
        if ($status >= 400) {
            throw new ShopeeException("Shopee menjawab HTTP {$status}", 'http_'.$status);
        }

        return $json['response'] ?? $json;
    }
}

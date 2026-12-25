<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\PublishShopeeVideo;
use App\Jobs\RenderShopeeVideo;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceShop;
use App\Models\ShopeeVideo;
use App\Models\ShopeeVideoAccount;
use App\Support\Ai\ClaudeCopywriter;
use App\Support\Shopee\ShopeeException;
use App\Support\Shopee\ShopeeVideoClient;
use App\Support\Video\FeedRenderer;
use App\Support\Video\VideoRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Video Shopee: make short vertical videos from a product's own photos (template + ffmpeg, rendered on the queue),
 * then upload and post them to Shopee Video through the separate "pesanin video" app (user-type authorisation).
 */
class ShopeeVideoController extends Controller
{
    public function status(Request $request)
    {
        $accounts = ShopeeVideoAccount::where('user_id', $request->user()->id)->with('shop:id,shop_name')->orderBy('id')->get()
            ->map(fn (ShopeeVideoAccount $a) => [
                'id' => $a->id, 'shop_id' => $a->marketplace_shop_id, 'shop_name' => $a->shop?->shop_name ?? ('Akun Shopee '.$a->shopee_user_id),
                'status' => $a->status, 'error' => $a->last_error,
            ]);

        return [
            'configured' => ShopeeVideoClient::configured(),
            'ai' => ClaudeCopywriter::configured(),
            'environment' => config('services.shopee_video.live') ? 'live' : 'sandbox',
            'accounts' => $accounts,
            'templates' => [
                ['id' => 'showcase', 'name' => 'Showcase', 'desc' => 'Foto bergantian dengan zoom halus, nama dan harga produk.'],
                ['id' => 'promo', 'name' => 'Promo', 'desc' => 'Harga coret dan badge hemat sekian persen.'],
                ['id' => 'fitur', 'name' => 'Fitur', 'desc' => 'Satu poin keunggulan muncul di setiap foto.'],
            ],
        ];
    }

    public function authorizeUrl(Request $request)
    {
        abort_unless(ShopeeVideoClient::configured(), 422, 'Isi SHOPEE_VIDEO_PARTNER_ID dan SHOPEE_VIDEO_PARTNER_KEY di backend/.env terlebih dahulu.');
        $state = Crypt::encryptString(json_encode(['uid' => $request->user()->id, 'exp' => now()->addMinutes(15)->timestamp]));

        return ['url' => (new ShopeeVideoClient)->authUrl($state)];
    }

    /** Shopee redirects here after the seller authorised (public route). */
    public function callback(Request $request)
    {
        $done = rtrim((string) config('services.frontend_url'), '/').'/marketplace/video';
        try {
            $state = json_decode(Crypt::decryptString((string) $request->query('state')), true);
            abort_if(! is_array($state) || ($state['exp'] ?? 0) < time(), 400);
            $code = (string) $request->query('code');
            abort_if($code === '', 400);
            $t = (new ShopeeVideoClient)->getToken($code, $request->integer('shop_id') ?: null);
            $users = array_values($t['user_id_list'] ?? []);
            $shops = array_values($t['shop_id_list'] ?? []);
            abort_if(! $users, 422, 'Shopee tidak mengirim user_id.');
            foreach ($users as $i => $userId) {
                $shopId = isset($shops[$i]) ? (int) $shops[$i] : null;
                $local = $shopId ? MarketplaceShop::where('user_id', $state['uid'])->where('shop_id', $shopId)->value('id') : null;
                ShopeeVideoAccount::updateOrCreate(['user_id' => $state['uid'], 'shopee_user_id' => (int) $userId], [
                    'shop_id' => $shopId, 'marketplace_shop_id' => $local,
                    'access_token' => $t['access_token'], 'refresh_token' => $t['refresh_token'],
                    'access_expires_at' => now()->addSeconds((int) ($t['expire_in'] ?? 14400)), 'refresh_expires_at' => now()->addDays(30),
                    'status' => 'active', 'last_error' => null,
                ]);
            }

            return redirect($done.'?connected='.count($users));
        } catch (Throwable $e) {
            report($e);

            return redirect($done.'?error='.urlencode($e instanceof ShopeeException ? $e->getMessage() : 'Gagal menghubungkan Shopee Video. Ulangi dari Pesanin.'));
        }
    }

    /** Foto Feed: one JPEG sales image from a product photo (ffmpeg, about a second, so it runs in the request). */
    public function feed(Request $request)
    {
        $data = $request->validate([
            'listing_id' => 'required|integer',
            'template' => ['required', Rule::in(FeedRenderer::TEMPLATES)],
            'size' => ['required', Rule::in(array_keys(FeedRenderer::SIZES))],
            'image' => 'nullable|url|max:500',
            'title' => 'nullable|string|max:80',
            'headline' => 'nullable|string|max:60',
            'price' => 'nullable|integer|min:0',
            'original_price' => 'nullable|integer|min:0',
            'badge' => 'nullable|string|max:20',
            'bullets' => 'nullable|array|max:4',
            'bullets.*' => 'nullable|string|max:40',
            'color' => ['nullable', 'regex:/^#?[0-9a-fA-F]{6}$/'],
        ]);
        $l = MarketplaceListing::where('user_id', $request->user()->id)->with('shop:id,shop_name')->findOrFail($data['listing_id']);
        // Only the product's own photo (or another photo of the same product URL from Shopee's CDN).
        $image = $l->image;
        if (! empty($data['image']) && preg_match('#^https://[a-z0-9.-]*(susercontent\.com|shopee\.[a-z.]+|shopeemobile\.com)/#i', $data['image'])) {
            $image = $data['image'];
        }
        try {
            $jpg = (new FeedRenderer)->render($data['template'], $data['size'], [
                'image' => $image,
                'title' => ($data['title'] ?? '') ?: $l->name,
                'headline' => $data['headline'] ?? null,
                'price' => $data['price'] ?? $l->price,
                'original_price' => $data['original_price'] ?? null,
                'badge' => $data['badge'] ?? null,
                'bullets' => $data['bullets'] ?? [],
                'shop_name' => $l->shop?->shop_name,
                'color' => $data['color'] ?? null,
            ]);
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        // JSON with a data URL: the app authenticates with a bearer token, so <img>/<a download> can't fetch a binary route.
        return [
            'image' => 'data:image/jpeg;base64,'.base64_encode($jpg),
            'filename' => 'feed-'.$l->item_id.'-'.$data['template'].'-'.str_replace(':', 'x', $data['size']).'.jpg',
        ];
    }

    /** Teks AI: Claude writes title, hook, bullets, CTA and caption from the product data. Daily quota per user. */
    public function aiCopy(Request $request)
    {
        abort_unless(ClaudeCopywriter::configured(), 422, 'Fitur teks AI belum diaktifkan di server.');
        $data = $request->validate([
            'listing_id' => 'required_without:video_id|integer',
            'video_id' => 'required_without:listing_id|integer',
            'tone' => ['nullable', Rule::in(['santai', 'formal', 'heboh'])],
            'original_price' => 'nullable|integer|min:0',
        ]);
        $uid = $request->user()->id;
        $q = MarketplaceListing::where('user_id', $uid)->with('shop:id,shop_name');
        if (isset($data['listing_id'])) {
            $l = $q->findOrFail($data['listing_id']);
        } else {
            $v = ShopeeVideo::where('user_id', $uid)->findOrFail($data['video_id']);
            $l = $q->where('marketplace_shop_id', $v->marketplace_shop_id)->where('item_id', $v->item_id)->first();
            abort_unless($l, 404, 'Produk untuk video ini tidak ditemukan.');
        }

        $limit = (int) config('services.anthropic.daily_limit', 50);
        $key = 'ai-copy:'.$uid.':'.now()->toDateString();
        Cache::add($key, 0, now()->endOfDay());
        $used = (int) Cache::increment($key);
        if ($used > $limit) {
            Cache::decrement($key);
            abort(429, "Kuota teks AI hari ini sudah habis ({$limit}x). Coba lagi besok.");
        }

        try {
            $copy = (new ClaudeCopywriter)->forProduct([
                'name' => $l->name,
                'price' => $l->price,
                'original_price' => $data['original_price'] ?? null,
                'description' => $l->description ?? null,
                'shop_name' => $l->shop?->shop_name,
            ], $data['tone'] ?? 'santai');
        } catch (\RuntimeException $e) {
            Cache::decrement($key); // failed calls don't count
            abort(422, $e->getMessage());
        }

        return $copy + ['remaining' => max(0, $limit - $used)];
    }

    public function disconnect(Request $request, ShopeeVideoAccount $account)
    {
        abort_unless($account->user_id === $request->user()->id, 404);
        $account->delete();

        return response()->noContent();
    }

    public function index(Request $request)
    {
        $videos = ShopeeVideo::where('user_id', $request->user()->id)->with('shop:id,shop_name')
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->latest('id')->paginate(min(50, max(1, $request->integer('per_page', 20))));
        $videos->getCollection()->transform(fn (ShopeeVideo $v) => $this->present($v));

        return $videos;
    }

    /** Make one video per selected product (rendered on the queue). */
    public function store(Request $request)
    {
        $data = $request->validate([
            'listing_ids' => 'required|array|min:1|max:20',
            'listing_ids.*' => 'integer',
            'template' => ['required', Rule::in(ShopeeVideo::TEMPLATES)],
            'texts' => 'nullable|array',            // per listing id: title, price, original_price, bullets[], cta
            'texts.*.title' => 'nullable|string|max:120',
            'texts.*.price' => 'nullable|integer|min:0',
            'texts.*.original_price' => 'nullable|integer|min:0',
            'texts.*.bullets' => 'nullable|array|max:5',
            'texts.*.bullets.*' => 'nullable|string|max:60',
            'texts.*.cta' => 'nullable|string|max:80',
        ]);
        $uid = $request->user()->id;
        $listings = MarketplaceListing::where('user_id', $uid)->whereIn('id', $data['listing_ids'])->with('shop:id,shop_name')->get()
            ->unique(fn ($l) => $l->marketplace_shop_id.':'.$l->item_id); // one video per product, not per variant
        abort_if($listings->isEmpty(), 422, 'Pilih produk yang akan dibuatkan video.');

        $made = [];
        foreach ($listings as $l) {
            $t = $data['texts'][$l->id] ?? [];
            $v = ShopeeVideo::create([
                'user_id' => $uid, 'marketplace_shop_id' => $l->marketplace_shop_id, 'item_id' => $l->item_id,
                'title' => mb_substr(($t['title'] ?? '') ?: $l->name, 0, 255), 'template' => $data['template'], 'status' => 'queued',
                'linked_item_ids' => [(int) $l->item_id],
                'spec' => [
                    'images' => array_values(array_filter([$l->image])),
                    'title' => ($t['title'] ?? '') ?: $l->name,
                    'price' => (int) (($t['price'] ?? null) ?? $l->price),
                    'original_price' => isset($t['original_price']) ? (int) $t['original_price'] : null,
                    'bullets' => array_values(array_filter($t['bullets'] ?? [])),
                    'cta' => $t['cta'] ?? null,
                    'shop_name' => $l->shop?->shop_name,
                ],
            ]);
            RenderShopeeVideo::dispatch($v->id);
            $made[] = $this->present($v);
        }

        return response()->json(['videos' => $made, 'duration' => VideoRenderer::duration(5)], 201);
    }

    /** Render again (after a failed render or edited texts). */
    public function rerender(Request $request, ShopeeVideo $video)
    {
        $this->own($request, $video);
        abort_if(in_array($video->status, ['uploading', 'scheduled', 'posted'], true), 422, 'Video ini sudah dikirim ke Shopee.');
        $video->update(['status' => 'queued', 'error' => null, 'video_upload_id' => null]);
        RenderShopeeVideo::dispatch($video->id);

        return $this->present($video->fresh());
    }

    public function publish(Request $request, ShopeeVideo $video)
    {
        $this->own($request, $video);
        $data = $request->validate([
            'account_id' => 'required|integer',
            'caption' => 'nullable|string|max:150',
            'item_ids' => 'nullable|array|max:6',
            'item_ids.*' => 'integer',
            'scheduled_at' => 'nullable|date',
            'allow_duet' => 'boolean',
            'allow_stitch' => 'boolean',
        ]);
        abort_unless(in_array($video->status, ['ready', 'failed'], true) && $video->file_path && Storage::disk('local')->exists($video->file_path), 422, 'Video belum siap diposting.');
        $account = ShopeeVideoAccount::where('user_id', $request->user()->id)->findOrFail($data['account_id']);
        $at = isset($data['scheduled_at']) ? Carbon::parse($data['scheduled_at']) : null;
        // Shopee: scheduled time must be 15 minutes to 30 days ahead.
        abort_if($at && ($at->lt(now()->addMinutes(15)) || $at->gt(now()->addDays(30))), 422, 'Jadwal harus minimal 15 menit dan maksimal 30 hari dari sekarang.');
        $items = array_values(array_unique(array_map('intval', $data['item_ids'] ?? $video->linked_item_ids ?? [])));

        $video->update([
            'status' => 'uploading', 'error' => null, 'shopee_video_account_id' => $account->id,
            'caption' => mb_substr((string) ($data['caption'] ?? ''), 0, 150), 'linked_item_ids' => array_slice($items, 0, 6), 'scheduled_at' => $at,
        ]);
        PublishShopeeVideo::dispatch($video->id, $data['allow_duet'] ?? true, $data['allow_stitch'] ?? true);

        return $this->present($video->fresh());
    }

    public function destroy(Request $request, ShopeeVideo $video)
    {
        $this->own($request, $video);
        abort_if($video->status === 'uploading', 422, 'Video sedang dikirim ke Shopee.');
        if ($video->file_path) {
            Storage::disk('local')->delete($video->file_path);
        }
        $video->delete();

        return response()->noContent();
    }

    /** MP4 for the <video> player and download (signed link: the player can't send the auth header). */
    public function file(Request $request, ShopeeVideo $video)
    {
        abort_unless($request->hasValidSignature() && $video->file_path && Storage::disk('local')->exists($video->file_path), 404);

        return response()->file(Storage::disk('local')->path($video->file_path), [
            'Content-Type' => 'video/mp4',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="video-'.$video->id.'.mp4"',
        ]);
    }

    private function own(Request $request, ShopeeVideo $video): void
    {
        abort_unless($video->user_id === $request->user()->id, 404);
    }

    private function present(ShopeeVideo $v): array
    {
        $sign = fn (array $extra = []) => URL::temporarySignedRoute('shopee-video.file', now()->addHours(6), ['video' => $v->id] + $extra);
        $file = $v->file_path ? $sign() : null;

        return [
            'id' => $v->id, 'title' => $v->title, 'template' => $v->template, 'status' => $v->status, 'error' => $v->error,
            'shop' => $v->shop ? ['id' => $v->shop->id, 'shop_name' => $v->shop->shop_name] : null,
            'item_id' => $v->item_id, 'linked_item_ids' => $v->linked_item_ids ?? [], 'duration' => $v->duration, 'file_size' => $v->file_size,
            'file_url' => $file, 'download_url' => $file ? $sign(['download' => 1]) : null, 'thumbnail' => $v->spec['images'][0] ?? null,
            'caption' => $v->caption, 'cover_url' => $v->cover_url, 'scheduled_at' => $v->scheduled_at?->toIso8601String(),
            'posted_at' => $v->posted_at?->toIso8601String(), 'account_id' => $v->shopee_video_account_id, 'created_at' => $v->created_at?->toIso8601String(),
        ];
    }
}

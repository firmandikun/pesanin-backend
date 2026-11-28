<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\MarketplaceShop;
use App\Models\User;
use App\Support\Plans;
use App\Support\TikTok\TikTokShopClient;
use App\Support\TikTok\TikTokShopException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/** Connecting TikTok Shop (and Tokopedia) shops through the official Partner Center OAuth. Sync comes in a later phase. */
class TikTokShopController extends Controller
{
    public const NOT_CONFIGURED = 'TikTok Shop belum dikonfigurasi. Isi TIKTOK_APP_KEY, TIKTOK_APP_SECRET dan TIKTOK_SERVICE_ID di backend/.env.';

    /** Settings shown on Daftar Toko (no secrets). */
    public static function settings(): array
    {
        return [
            'enabled' => (bool) config('services.tiktok.enabled'),
            'configured' => TikTokShopClient::configured(),
            'redirect_url' => config('services.tiktok.redirect'),
        ];
    }

    public function connect(Request $request)
    {
        abort_unless(config('services.tiktok.enabled'), 404);
        abort_unless(TikTokShopClient::configured(), 422, self::NOT_CONFIGURED);
        Plans::ensureQuota($request->user(), 'shops');
        $state = Crypt::encryptString(json_encode(['uid' => $request->user()->id, 'exp' => now()->addMinutes(15)->timestamp, 'p' => 'tiktok']));

        return ['url' => (new TikTokShopClient)->authUrl($state)];
    }

    /** TikTok redirects here after the seller approves. Public, like the Shopee callback: whoever logged in needs no Pesanin session. */
    public function callback(Request $request)
    {
        $done = rtrim(config('services.frontend_url'), '/').'/tiktok-terhubung';
        if ($request->query('error') || ! $request->query('code')) {
            return redirect($done.'?error='.urlencode('Otorisasi TikTok Shop dibatalkan atau tidak berisi kode. Ulangi dari Pesanin.'));
        }
        try {
            $state = json_decode(Crypt::decryptString((string) $request->query('state')), true);
        } catch (\Throwable) {
            $state = null;
        }
        if (! $state || ($state['p'] ?? null) !== 'tiktok' || $state['exp'] < time() || ! ($user = User::find($state['uid']))) {
            return redirect($done.'?error='.urlencode('Link otorisasi tidak valid atau kedaluwarsa. Ulangi Hubungkan TikTok Shop dari Pesanin.'));
        }
        if (! TikTokShopClient::configured()) {
            return redirect($done.'?error='.urlencode(self::NOT_CONFIGURED));
        }

        try {
            $shops = $this->completeAuth($user, (string) $request->query('code'));
        } catch (\Throwable $e) {
            report($e);

            return redirect($done.'?error='.urlencode($e instanceof TikTokShopException ? $e->getMessage() : 'Gagal menghubungkan TikTok Shop. Ulangi dari Pesanin.'));
        }
        $names = $shops->pluck('shop_name')->implode(', ');
        ActivityLog::record($user, 'marketplace.connect', "Menghubungkan toko TikTok Shop {$names}");

        return redirect($done.'?'.http_build_query(['id' => $shops->first()->id, 'shop' => $names, 'count' => $shops->count(), 'store' => $user->store_name]));
    }

    /**
     * Local/dev fallback when the registered Redirect URL can't finish the flow (e.g. it points at a server without
     * this code): the seller pastes the address TikTok sent them to; it carries the code and our signed state.
     */
    public function completeFromUrl(Request $request)
    {
        abort_unless(config('services.tiktok.enabled'), 404);
        abort_unless(TikTokShopClient::configured(), 422, self::NOT_CONFIGURED);
        $url = (string) $request->validate(['url' => 'required|string|max:2000'])['url'];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        abort_unless(! empty($q['code']) && ! empty($q['state']), 422, 'URL tidak berisi code dan state dari TikTok. Salin alamat lengkap dari address bar setelah menyetujui akses.');
        try {
            $state = json_decode(Crypt::decryptString((string) $q['state']), true);
        } catch (\Throwable) {
            $state = null;
        }
        abort_if(! $state || ($state['p'] ?? null) !== 'tiktok' || $state['exp'] < time() || $state['uid'] !== $request->user()->id, 422,
            'Link otorisasi tidak valid atau kedaluwarsa. Ulangi Hubungkan TikTok Shop.');
        try {
            $shops = $this->completeAuth($request->user(), (string) $q['code']);
        } catch (TikTokShopException $e) {
            abort(422, $e->getMessage());
        }
        ActivityLog::record($request->user(), 'marketplace.connect', 'Menghubungkan toko TikTok Shop '.$shops->pluck('shop_name')->implode(', '));

        return ['shops' => $shops->map->only(['id', 'shop_id', 'shop_name', 'status'])->values()];
    }

    /**
     * Exchange the code, then save every shop the seller granted (one authorisation may cover a TikTok Shop and a
     * Tokopedia shop). New shops count towards the plan's shop quota; reconnecting an existing one always works.
     *
     * @return \Illuminate\Support\Collection<int, MarketplaceShop>
     */
    private function completeAuth(User $user, string $code)
    {
        $api = new TikTokShopClient;
        $t = $api->getToken($code);
        $granted = $api->authorizedShops($t['access_token']);
        if (! $granted) {
            throw new TikTokShopException('Akun TikTok ini belum punya toko yang bisa dihubungkan.', 'no_shop');
        }

        $limit = Plans::forUser($user)['limits']['shops'];
        $used = Plans::usage($user)['shops'];
        $saved = collect();
        foreach ($granted as $g) {
            $shop = MarketplaceShop::firstOrNew(['user_id' => $user->id, 'platform' => 'tiktok', 'shop_id' => (string) $g['id']]);
            $isNew = ! $shop->exists || $shop->status === 'disconnected';
            if ($isNew && $limit !== null && $used >= $limit) {
                continue;
            }
            $shop->fill(TikTokShopClient::tokenColumns($t) + [
                'shop_name' => $g['name'] ?? "Toko TikTok {$g['id']}",
                'region' => mb_substr((string) ($g['region'] ?? 'ID'), 0, 5),
                'shop_cipher' => $g['cipher'] ?? null,
                'shop_code' => $g['code'] ?? null,
                'seller_type' => $g['seller_type'] ?? null,
                'open_id' => $t['open_id'] ?? null,
                'status' => 'active', 'last_error' => null,
            ])->save();
            $used += $isNew ? 1 : 0;
            $saved->push($shop);
        }
        if ($saved->isEmpty()) {
            throw new TikTokShopException('Batas toko di paket akun Pesanin ini sudah tercapai.', 'quota');
        }

        return $saved;
    }
}

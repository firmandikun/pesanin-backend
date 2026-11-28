<?php

namespace App\Support\TikTok;

use App\Models\MarketplaceShop;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * TikTok Shop Open API client (versioned API, 202309+). Also serves Tokopedia shops, which live in TikTok Shop now.
 *
 * Request signing (Partner Center → "Sign your API request"):
 *   query params except sign/access_token, sorted by key, concatenated as {key}{value};
 *   prefixed with the path; the raw body appended unless multipart; wrapped as secret+…+secret;
 *   hex HMAC-SHA256 keyed with app_secret.
 * Shop-level calls also need the shop's `shop_cipher` and the `x-tts-access-token` header.
 */
class TikTokShopClient
{
    private string $appKey;

    private string $appSecret;

    public function __construct()
    {
        $this->appKey = (string) config('services.tiktok.app_key');
        $this->appSecret = (string) config('services.tiktok.app_secret');
    }

    public static function configured(): bool
    {
        return (bool) (config('services.tiktok.app_key') && config('services.tiktok.app_secret') && config('services.tiktok.service_id'));
    }

    /** @param array<string, scalar|null> $query */
    public function sign(string $path, array $query, string $body = ''): string
    {
        unset($query['sign'], $query['access_token']);
        ksort($query, SORT_STRING);
        $base = $path;
        foreach ($query as $k => $v) {
            $base .= $k.$v;
        }
        $base = $this->appSecret.$base.$body.$this->appSecret;

        return hash_hmac('sha256', $base, $this->appSecret);
    }

    /** Webhook: Authorization = hex HMAC-SHA256(app_key . raw body, app_secret). Not the request-signing scheme. */
    public function verifyWebhook(string $body, ?string $authorization): bool
    {
        return $authorization !== null && $this->appSecret !== ''
            && hash_equals(hash_hmac('sha256', $this->appKey.$body, $this->appSecret), $authorization);
    }

    /** URL the seller opens to authorise their shop(s) for this app. */
    public function authUrl(string $state): string
    {
        return config('services.tiktok.authorize_url').'?'.http_build_query([
            'service_id' => config('services.tiktok.service_id'), 'state' => $state,
        ]);
    }

    // ── Tokens (auth host, app_secret in the query, no signature) ─────────

    public function getToken(string $authCode): array
    {
        return $this->token('/api/v2/token/get', ['auth_code' => $authCode, 'grant_type' => 'authorized_code']);
    }

    public function refreshToken(string $refreshToken): array
    {
        return $this->token('/api/v2/token/refresh', ['refresh_token' => $refreshToken, 'grant_type' => 'refresh_token']);
    }

    /** Token fields mapped to marketplace_shops columns. TikTok sends expiry as unix timestamps, not durations. */
    public static function tokenColumns(array $t): array
    {
        $at = fn ($v, $fallback) => is_numeric($v) && $v > 1e9 ? Carbon::createFromTimestamp((int) $v) : $fallback;

        return [
            'access_token' => $t['access_token'], 'refresh_token' => $t['refresh_token'] ?? null,
            'access_expires_at' => $at($t['access_token_expire_in'] ?? null, now()->addDays(7)),
            'refresh_expires_at' => $at($t['refresh_token_expire_in'] ?? null, now()->addDays(30)),
        ];
    }

    /** Refresh the shop's access token when less than an hour is left; a failed refresh marks the shop expired. */
    public function freshToken(MarketplaceShop $shop): string
    {
        if ($shop->access_token && $shop->access_expires_at && $shop->access_expires_at->gt(now()->addHour())) {
            return $shop->access_token;
        }
        if (! $shop->refresh_token) {
            $shop->update(['status' => 'expired']);
            throw new TikTokShopException('Otorisasi TikTok Shop kedaluwarsa. Hubungkan ulang toko.', 'token_expired');
        }
        try {
            $t = $this->refreshToken($shop->refresh_token);
        } catch (TikTokShopException $e) {
            $shop->update(['status' => 'expired', 'last_error' => mb_substr($e->getMessage(), 0, 250)]);
            throw $e;
        }
        // Every shop of one seller shares the same token: update them together.
        MarketplaceShop::where('user_id', $shop->user_id)->where('platform', 'tiktok')
            ->when($shop->open_id, fn ($q, $o) => $q->where('open_id', $o), fn ($q) => $q->whereKey($shop->id))
            ->get()->each(fn (MarketplaceShop $s) => $s->update(self::tokenColumns($t) + ['status' => 'active']));
        $shop->refresh();

        return $shop->access_token;
    }

    // ── Open API ────────────────────────────────────────────────────

    /** Shops the seller granted in this authorisation (TikTok Shop and/or Tokopedia). */
    public function authorizedShops(string $accessToken): array
    {
        return $this->call('GET', '/authorization/202309/shops', $accessToken)['shops'] ?? [];
    }

    public function searchOrders(MarketplaceShop $shop, array $filter, string $pageToken = '', int $pageSize = 50): array
    {
        return $this->shopCall($shop, 'POST', '/order/202309/orders/search', array_filter(['page_size' => $pageSize, 'page_token' => $pageToken], fn ($v) => $v !== ''), $filter);
    }

    /** @param string[] $orderIds up to 50 */
    public function orderDetail(MarketplaceShop $shop, array $orderIds): array
    {
        return $this->shopCall($shop, 'GET', '/order/202309/orders', ['ids' => implode(',', $orderIds)])['orders'] ?? [];
    }

    public function searchProducts(MarketplaceShop $shop, array $filter = [], string $pageToken = '', int $pageSize = 50): array
    {
        return $this->shopCall($shop, 'POST', '/product/202309/products/search', array_filter(['page_size' => $pageSize, 'page_token' => $pageToken], fn ($v) => $v !== ''), $filter ?: (object) []);
    }

    /** @param array<int, array{id: string, inventory: array<int, array{warehouse_id: string, quantity: int}>}> $skus */
    public function updateInventory(MarketplaceShop $shop, string $productId, array $skus): array
    {
        return $this->shopCall($shop, 'POST', "/product/202309/products/{$productId}/inventory/update", [], ['skus' => $skus]);
    }

    public function shippingDocument(MarketplaceShop $shop, string $packageId, string $type = 'SHIPPING_LABEL'): array
    {
        return $this->shopCall($shop, 'GET', "/fulfillment/202309/packages/{$packageId}/shipping_documents", ['document_type' => $type]);
    }

    public function shopCall(MarketplaceShop $shop, string $method, string $path, array $query = [], array|object|null $body = null): array
    {
        if (! $shop->shop_cipher) {
            throw new TikTokShopException('Toko TikTok belum punya shop_cipher. Hubungkan ulang toko.', 'no_cipher');
        }

        return $this->call($method, $path, $this->freshToken($shop), ['shop_cipher' => $shop->shop_cipher] + $query, $body);
    }

    /** Signed call to the Open API host. Returns `data` or throws on a non-zero code. */
    public function call(string $method, string $path, string $accessToken, array $query = [], array|object|null $body = null): array
    {
        $query = ['app_key' => $this->appKey, 'timestamp' => time()] + $query;
        $raw = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $query['sign'] = $this->sign($path, $query, $raw);
        $url = rtrim((string) config('services.tiktok.api_host'), '/').$path.'?'.http_build_query($query);

        $req = Http::timeout(30)->acceptJson()->withHeaders(['x-tts-access-token' => $accessToken]);
        $res = $body === null ? $req->send($method, $url) : $req->withBody($raw, 'application/json')->send($method, $url);

        return $this->unwrap($res);
    }

    private function token(string $path, array $params): array
    {
        $res = Http::timeout(20)->acceptJson()->get(rtrim((string) config('services.tiktok.auth_host'), '/').$path,
            ['app_key' => $this->appKey, 'app_secret' => $this->appSecret] + $params);

        return $this->unwrap($res);
    }

    private function unwrap(Response $res): array
    {
        $j = $res->json();
        if (! is_array($j) || ! array_key_exists('code', $j)) {
            throw new TikTokShopException("TikTok Shop tidak merespons dengan benar (HTTP {$res->status()}).", (string) $res->status());
        }
        if ((int) $j['code'] !== 0) {
            throw new TikTokShopException('TikTok Shop: '.($j['message'] ?? 'permintaan ditolak')." ({$j['code']})", (string) $j['code']);
        }

        return is_array($j['data'] ?? null) ? $j['data'] : [];
    }
}

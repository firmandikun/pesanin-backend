<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceShop;
use App\Support\Shopee\ShopeeClient;
use App\Support\Shopee\ShopeeException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Marketplace → Produk Potensial: Shopee's Standardized Shop Product (SSP) program over the official API.
 * Linking a listing to an SSP is what Seller Centre's "Produk Potensial" asks for (more exposure in search).
 */
class ShopeeSspController extends Controller
{
    public function __construct(private ShopeeClient $api = new ShopeeClient) {}

    private function shop(Request $request, int $id): MarketplaceShop
    {
        $shop = MarketplaceShop::where('user_id', $request->user()->id)->findOrFail($id);
        abort_if($shop->is_demo, 422, 'Toko contoh tidak terhubung ke Shopee.');
        abort_if(($shop->platform ?? 'shopee') !== 'shopee', 422, 'Hanya untuk toko Shopee.');

        return $shop;
    }

    private function shopee(callable $fn)
    {
        try {
            return $fn();
        } catch (ShopeeException $e) {
            abort(422, 'Shopee menolak: '.$e->getMessage());
        }
    }

    /** Shopee may send model_cssp as one object or a list; always return a list of pairs. */
    private static function pairs(array $row): array
    {
        $m = $row['model_cssp'] ?? [];
        $list = isset($m['cssp_id']) ? [$m] : array_values($m);

        return array_values(array_filter(array_map(fn ($p) => [
            'model_id' => (int) ($p['model_id'] ?? 0),
            'cssp_id' => (int) ($p['cssp_id'] ?? 0),
            'ssp_id' => (int) ($p['ssp_id'] ?? $row['ssp_id'] ?? 0),
        ], $list), fn ($p) => $p['cssp_id'] > 0));
    }

    /** Recommendations for one shop, joined with Pesanin's own listing names/photos. */
    public function recommendation(Request $request)
    {
        $shop = $this->shop($request, (int) $request->validate(['shop_id' => 'required|integer'])['shop_id']);
        $r = $this->shopee(fn () => Cache::remember("ssp:rec:{$shop->id}", now()->addMinutes(30), fn () => $this->api->sspRecommendation($shop)));

        $rows = [
            ...array_map(fn ($x) => $x + ['kind' => 'auto'], $r['auto_enroll_items'] ?? []),
            ...array_map(fn ($x) => $x + ['kind' => 'possible'], $r['possible_to_be_enroll_items'] ?? []),
        ];
        $ids = array_values(array_unique(array_map(fn ($x) => (int) ($x['item_id'] ?? 0), $rows)));
        $listings = MarketplaceListing::where('marketplace_shop_id', $shop->id)->whereIn('item_id', $ids ?: [0])
            ->get(['item_id', 'name', 'image', 'status'])->unique('item_id')->keyBy('item_id');

        return [
            'auto_enroll_time' => ! empty($r['auto_enroll_time']) ? date(DATE_ATOM, (int) $r['auto_enroll_time']) : null,
            'items' => array_map(fn ($x) => [
                'item_id' => (int) $x['item_id'],
                'ssp_id' => (int) ($x['ssp_id'] ?? 0),
                'kind' => $x['kind'],
                'pairs' => self::pairs($x),
                'name' => $listings[$x['item_id']]->name ?? "Produk {$x['item_id']}",
                'image' => $listings[$x['item_id']]->image ?? null,
                'status' => $listings[$x['item_id']]->status ?? null,
            ], $rows),
        ];
    }

    /** Search the SSP catalogue by title (≥ 3 characters). */
    public function search(Request $request)
    {
        $d = $request->validate(['shop_id' => 'required|integer', 'title' => 'required|string|min:3|max:200']);
        $shop = $this->shop($request, (int) $d['shop_id']);
        $list = $this->shopee(fn () => Cache::remember('ssp:search:'.md5(mb_strtolower($d['title'])), now()->addHours(6), fn () => $this->api->searchSsp($shop, $d['title'])));

        return ['items' => array_map(fn ($s) => [
            'ssp_id' => (int) ($s['ssp_id'] ?? 0),
            'title' => $s['title'] ?? '',
            'images' => $s['images'] ?? [],
            'category' => collect($s['category_path'] ?? [])->map(fn ($c) => $c['display_name'] ?? $c['category_name'] ?? '')->filter()->implode(' › '),
        ], $list)];
    }

    public function detail(Request $request)
    {
        $d = $request->validate(['shop_id' => 'required|integer', 'ssp_id' => 'nullable|integer', 'cssp_id' => 'nullable|integer']);
        abort_unless(! empty($d['ssp_id']) || ! empty($d['cssp_id']), 422, 'ssp_id atau cssp_id wajib diisi.');
        $shop = $this->shop($request, (int) $d['shop_id']);

        return $this->shopee(fn () => $this->api->sspDetail($shop, $d['ssp_id'] ?? null, $d['cssp_id'] ?? null));
    }

    private function pairsInput(Request $request): array
    {
        return $request->validate([
            'shop_id' => 'required|integer', 'item_id' => 'required|integer',
            'pairs' => 'required|array|min:1|max:50', 'pairs.*.model_id' => 'required|integer', 'pairs.*.cssp_id' => 'required|integer|min:1', 'pairs.*.ssp_id' => 'nullable|integer',
        ]);
    }

    public function link(Request $request)
    {
        $d = $this->pairsInput($request);
        $shop = $this->shop($request, (int) $d['shop_id']);
        $res = $this->shopee(fn () => $this->api->linkItemToSsp($shop, (int) $d['item_id'], array_map(fn ($p) => array_filter($p, fn ($v) => $v !== null), $d['pairs'])));
        Cache::forget("ssp:rec:{$shop->id}");

        return ['ok' => true, 'response' => $res['response'] ?? null];
    }

    public function unlink(Request $request)
    {
        $d = $this->pairsInput($request);
        $shop = $this->shop($request, (int) $d['shop_id']);
        $res = $this->shopee(fn () => $this->api->unlinkItemFromSsp($shop, (int) $d['item_id'], array_map(fn ($p) => array_filter($p, fn ($v) => $v !== null), $d['pairs'])));
        Cache::forget("ssp:rec:{$shop->id}");

        return ['ok' => true, 'response' => $res['response'] ?? null];
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MarketplaceShop;
use App\Support\Shopee\ShopeeException;
use App\Support\Shopee\ShopeeProductTools;
use Illuminate\Http\Request;

/** Marketplace → Semua Produk: Naikkan Produk otomatis, statistik produk, ubah harga / judul / arsip massal. */
class ShopeeProductToolsController extends Controller
{
    private function shop(Request $request, int $id): MarketplaceShop
    {
        $shop = MarketplaceShop::where('user_id', $request->user()->id)->findOrFail($id);
        abort_if($shop->is_demo, 422, 'Toko contoh tidak terhubung ke Shopee.');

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

    /**
     * Studio Foto: ambil foto produk milik toko sendiri dari CDN Shopee lewat server,
     * supaya browser bisa mengolahnya di canvas (CDN Shopee tidak mengirim header CORS).
     */
    public function image(Request $request, int $listing)
    {
        $l = \App\Models\MarketplaceListing::where('user_id', $request->user()->id)->findOrFail($listing);
        abort_unless($l->image, 404, 'Produk ini belum punya foto.');
        $host = (string) parse_url($l->image, PHP_URL_HOST);
        abort_unless(preg_match('/(^|\.)(susercontent\.com|shopee\.[a-z.]+|shopeemobile\.com)$/i', $host), 422, 'Sumber foto tidak didukung.');
        $res = \Illuminate\Support\Facades\Http::timeout(15)->get($l->image);
        abort_unless($res->successful(), 502, 'Foto tidak bisa diambil dari Shopee.');
        $type = $res->header('Content-Type') ?: 'image/jpeg';
        abort_unless(str_starts_with($type, 'image/'), 502, 'Respons Shopee bukan gambar.');

        return response($res->body(), 200, ['Content-Type' => $type, 'Cache-Control' => 'private, max-age=86400']);
    }

    /** Boost setup of every shop. */
    public function boostIndex(Request $request)
    {
        return ['slots' => ShopeeProductTools::BOOST_SLOTS, 'shops' => MarketplaceShop::where('user_id', $request->user()->id)->where('is_demo', false)
            ->where('status', '!=', 'disconnected')->get(['id', 'shop_name', 'boost'])
            ->map(function ($s) {
                $cfg = ShopeeProductTools::boostConfig($s);
                $names = \App\Models\MarketplaceListing::where('marketplace_shop_id', $s->id)->whereIn('item_id', $cfg['items'] ?: [0])
                    ->get(['item_id', 'name', 'image', 'status'])->unique('item_id')->keyBy('item_id');

                return ['id' => $s->id, 'shop_name' => $s->shop_name] + $cfg + ['products' => collect($cfg['items'])->map(fn ($i) => [
                    'item_id' => (int) $i, 'name' => $names[$i]->name ?? "Produk {$i}", 'image' => $names[$i]->image ?? null, 'status' => $names[$i]->status ?? null,
                ])->values()];
            })->values()];
    }

    public function boostUpdate(Request $request, int $shop)
    {
        $s = $this->shop($request, $shop);
        $d = $request->validate(['enabled' => 'sometimes|boolean', 'items' => 'sometimes|array|max:500', 'items.*' => 'integer']);
        $cfg = ShopeeProductTools::boostConfig($s);
        if (array_key_exists('items', $d)) {
            $cfg['items'] = array_values(array_unique(array_map('intval', $d['items'])));
            $cfg['cursor'] = 0;
        }
        if (array_key_exists('enabled', $d)) {
            $cfg['enabled'] = $d['enabled'];
        }
        $s->update(['boost' => $cfg]);
        // Turning it on boosts right away instead of waiting for the next run.
        if ($cfg['enabled'] && $cfg['items']) {
            $cfg = (new ShopeeProductTools)->boost($s->fresh());
        }

        return ['id' => $s->id, 'shop_name' => $s->shop_name] + $cfg;
    }

    public function boostRun(Request $request, int $shop)
    {
        $s = $this->shop($request, $shop);

        return ['id' => $s->id, 'shop_name' => $s->shop_name] + (new ShopeeProductTools)->boost($s, true);
    }

    /** Refresh views / likes / sales of every product now (also runs daily). */
    public function statsSync(Request $request)
    {
        $shops = MarketplaceShop::where('user_id', $request->user()->id)->where('is_demo', false)->where('status', 'active')->get();

        return (new ShopeeProductTools)->syncStatsMany($shops);
    }

    public function prices(Request $request)
    {
        $d = $request->validate(['prices' => 'required|array|min:1|max:500', 'prices.*.id' => 'required|integer', 'prices.*.price' => 'required|integer|min:100|max:1000000000']);

        return (new ShopeeProductTools)->updatePrices($request->user()->id, collect($d['prices'])->mapWithKeys(fn ($p) => [(int) $p['id'] => (int) $p['price']])->all());
    }

    public function unlist(Request $request)
    {
        $d = $request->validate(['items' => 'required|array|min:1|max:500', 'items.*.shop_id' => 'required|integer', 'items.*.item_id' => 'required|integer', 'unlist' => 'required|boolean']);

        return (new ShopeeProductTools)->setUnlisted($request->user()->id, collect($d['items'])->map(fn ($i) => [(int) $i['shop_id'], (int) $i['item_id']])->all(), $d['unlist']);
    }

    /** Buat SKU: suggestions for products without SKU (or the selected ones), editable before saving. */
    public function skuPreview(Request $request)
    {
        $d = $request->validate(['mode' => 'required|in:abbr,number', 'prefix' => 'nullable|string|max:12', 'start' => 'nullable|integer|min:1',
            'scope' => 'required|in:empty,selected', 'keys' => 'array|max:500', 'keys.*' => 'string', 'shop_id' => 'nullable|integer']);
        $q = \App\Models\MarketplaceListing::where('user_id', $request->user()->id)->with('shop:id,shop_name,is_demo')
            ->whereHas('shop', fn ($s) => $s->where('is_demo', false)->where('status', '!=', 'disconnected'))
            ->where('status', 'NORMAL')
            ->when($d['shop_id'] ?? null, fn ($w, $id) => $w->where('marketplace_shop_id', $id));
        if ($d['scope'] === 'selected') {
            $keys = collect($d['keys'] ?? [])->map(fn ($k) => array_map('intval', explode(':', $k)));
            abort_if($keys->isEmpty(), 422, 'Pilih produk dulu.');
            $q->where(fn ($w) => $keys->each(fn ($k) => $w->orWhere(fn ($x) => $x->where('marketplace_shop_id', $k[0])->where('item_id', $k[1] ?? 0))));
        } else {
            $q->where(fn ($w) => $w->whereNull('sku')->orWhere('sku', ''));
        }
        $listings = $q->limit(500)->get();

        return ['rows' => \App\Support\Shopee\SkuGenerator::suggest($request->user()->id, $listings, $d['mode'], (string) ($d['prefix'] ?? ''), (int) ($d['start'] ?? 1))];
    }

    public function skuSave(Request $request)
    {
        $d = $request->validate(['rows' => 'required|array|min:1|max:500', 'rows.*.id' => 'required|integer', 'rows.*.sku' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._\/-]+$/']],
            ['rows.*.sku.regex' => 'SKU hanya boleh huruf, angka, titik, garis miring, strip dan garis bawah (tanpa spasi).']);
        $stocks = $request->validate(['stocks' => 'nullable|array|max:500', 'stocks.*' => 'integer|min:0|max:1000000'])['stocks'] ?? [];
        $skus = collect($d['rows'])->mapWithKeys(fn ($r) => [(int) $r['id'] => strtoupper(trim($r['sku']))])->all();
        $res = (new \App\Support\Shopee\SkuGenerator)->save($request->user()->id, $skus);
        // Shared stock for SKUs used by several listings (only those whose SKU was saved).
        $ok = collect($skus)->except(array_keys($res['failed']))->values()->map(fn ($x) => strtoupper($x))->unique()->all();
        $stocks = collect($stocks)->mapWithKeys(fn ($v, $k) => [strtoupper((string) $k) => (int) $v])->only($ok)->all();
        $res['masters'] = 0;
        if ($stocks) {
            if (! \App\Support\Plans::hasFeature($request->user(), 'stock_master')) {
                $res['stock_note'] = 'Stok bersama butuh fitur Stok Master (upgrade paket). SKU tetap tersimpan.';
            } else {
                $res['masters'] = \App\Support\Shopee\SkuGenerator::shareStock($request->user(), $stocks);
            }
        }

        return $res;
    }

    public function itemText(Request $request, int $shop, int $item)
    {
        $s = $this->shop($request, $shop);

        return $this->shopee(fn () => (new ShopeeProductTools)->itemText($s, $item));
    }

    public function updateText(Request $request, int $shop, int $item)
    {
        $s = $this->shop($request, $shop);
        $d = $request->validate(['name' => 'required|string|min:10|max:255', 'description' => 'nullable|string|min:20|max:5000']);
        $this->shopee(fn () => (new ShopeeProductTools)->updateText($s, $item, trim($d['name']), isset($d['description']) ? trim($d['description']) : null));

        return ['ok' => true, 'name' => trim($d['name'])];
    }

    /** Variasi produk: tiers and models straight from Shopee. */
    public function variations(Request $request, int $shop, int $item)
    {
        $s = $this->shop($request, $shop);

        return $this->shopee(fn () => (new \App\Support\Shopee\ShopeeVariations)->get($s, $item));
    }

    /** Add a variation option (e.g. a new colour); its models get the same price and stock. */
    public function addOption(Request $request, int $shop, int $item)
    {
        $s = $this->shop($request, $shop);
        $d = $request->validate(['tier' => 'required|integer|min:0|max:1', 'name' => 'required|string|max:30', 'price' => 'required|integer|min:100|max:1000000000',
            'stock' => 'required|integer|min:0|max:999999', 'sku_prefix' => 'nullable|string|max:40']);
        $n = $this->shopee(fn () => (new \App\Support\Shopee\ShopeeVariations)->addOption($s, $item, (int) $d['tier'], trim($d['name']), (int) $d['price'], (int) $d['stock'], $d['sku_prefix'] ?? null));
        \App\Models\ActivityLog::record($request->user(), 'marketplace.variation', "Menambah variasi \"{$d['name']}\" ({$n} model) produk Shopee {$item}");

        return ['created' => $n, 'variations' => $this->shopee(fn () => (new \App\Support\Shopee\ShopeeVariations)->get($s, $item))];
    }

    public function deleteModel(Request $request, int $shop, int $item, int $model)
    {
        $s = $this->shop($request, $shop);
        $this->shopee(fn () => (new \App\Support\Shopee\ShopeeVariations)->deleteModel($s, $item, $model));
        \App\Models\ActivityLog::record($request->user(), 'marketplace.variation', "Menghapus variasi {$model} produk Shopee {$item}");

        return ['ok' => true];
    }

    /** Delete the product from Shopee for good (archiving = unlist is the reversible option). */
    public function deleteItem(Request $request, int $shop, int $item)
    {
        $s = $this->shop($request, $shop);
        $this->shopee(fn () => (new \App\Support\Shopee\ShopeeVariations)->deleteItem($s, $item));
        \App\Models\ActivityLog::record($request->user(), 'marketplace.product_delete', "Menghapus produk Shopee {$item} dari {$s->shop_name}");

        return ['ok' => true];
    }

    /** Promotions (Shopee campaigns, flash sale, discounts) each item is in now or soon. ?item_ids=1,2 (≤ 200). */
    public function itemPromotions(Request $request, int $shop)
    {
        $s = $this->shop($request, $shop);
        $ids = array_slice(array_filter(array_map('intval', explode(',', (string) $request->query('item_ids')))), 0, 200);
        abort_unless($ids, 422, 'Pilih produk dulu.');

        return ['items' => (object) $this->shopee(fn () => (new \App\Support\Shopee\ShopeeVariations)->promotions($s, $ids))];
    }

    /** Product performance report combining Shopee get_item_extra_info snapshots with period order sales. */
    /** Cek Margin: profit per unit of every variant (price − Shopee fees − HPP − ads), losing / thin ones first. */
    public function margins(Request $request)
    {
        return \App\Support\MarginCheck::compute($request->user(), $request->integer('shop_id') ?: null);
    }

    /** Peta Jam Ramai: orders per day × hour (WIB). */
    public function orderHours(Request $request)
    {
        $d = $request->validate(['days' => 'nullable|integer|in:7,30,60,90', 'channel' => 'nullable|in:shopee,all', 'shop_id' => 'nullable|integer']);

        return \App\Support\OrderHours::compute($request->user(), (int) ($d['days'] ?? 30), $d['channel'] ?? 'shopee', $d['shop_id'] ?? null);
    }

    /** Saran Paket: product pairs often bought in the same order (Paket Diskon candidates). */
    public function bundleSuggestions(Request $request)
    {
        return \App\Support\BundleSuggest::compute($request->user(), $request->integer('shop_id') ?: null);
    }

    /**
     * Cek promo aktif per produk, keyed "marketplace_shop_id:item_id" (the same keys as Cek Margin / Simulasi Promo rows).
     * ?fresh=1 skips the 15-minute cache.
     */
    public function activePromotions(Request $request)
    {
        $shopId = $request->integer('shop_id') ?: null;
        $shops = MarketplaceShop::where('user_id', $request->user()->id)->where('platform', 'shopee')->where('status', 'active')->where('is_demo', false)
            ->when($shopId, fn ($q) => $q->whereKey($shopId))->get();
        $items = [];
        $shopWide = [];
        $errors = [];
        foreach ($shops as $shop) {
            try {
                $r = (new \App\Support\Shopee\ShopeePromotions)->activeItems($shop, $request->boolean('fresh'));
            } catch (\Throwable $e) {
                $errors[] = "{$shop->shop_name}: ".mb_substr($e->getMessage(), 0, 120);

                continue;
            }
            foreach ($r['items'] as $itemId => $promos) {
                $items["{$shop->id}:{$itemId}"] = $promos;
            }
            $shopWide[$shop->id] = $r['shop_wide'];
            foreach ($r['errors'] as $e) {
                $errors[] = "{$shop->shop_name} · {$e}";
            }
        }

        return ['items' => (object) $items, 'shop_wide' => (object) $shopWide, 'errors' => $errors];
    }

    public function performance(Request $request)
    {
        $userId = $request->user()->id;
        $shopId = $request->integer('shop_id') ?: null;
        $from = $request->string('from')->toString() ?: now('Asia/Jakarta')->subDays(29)->toDateString();
        $to = $request->string('to')->toString() ?: now('Asia/Jakarta')->toDateString();
        $search = mb_strtolower(trim($request->string('q')->toString()));
        $sort = $request->string('sort')->toString() ?: 'revenue';
        $adFilter = $request->string('ad_filter')->toString() ?: 'all';

        $shops = MarketplaceShop::where('user_id', $userId)
            ->where('status', '!=', 'disconnected')
            ->get(['id', 'shop_name', 'is_demo', 'status']);

        $listings = \App\Models\MarketplaceListing::where('user_id', $userId)
            ->when($shopId, fn ($q) => $q->where('marketplace_shop_id', $shopId))
            ->whereIn('marketplace_shop_id', $shops->pluck('id'))
            ->where('status', 'NORMAL')
            ->with(['stockMaster:id,stock', 'product:id,cost_price'])
            ->get(['id', 'marketplace_shop_id', 'product_id', 'item_id', 'model_id', 'model_name', 'stock_master_id', 'name', 'sku', 'image', 'price', 'cost_price', 'stock', 'status']);

        $grouped = $listings->groupBy(fn ($l) => "{$l->marketplace_shop_id}:{$l->item_id}");
        $keys = $grouped->map(fn ($g) => [(int) $g->first()->marketplace_shop_id, (int) $g->first()->item_id])->values();
        $stats = ShopeeProductTools::statsFor($keys);

        $adCampaigns = \App\Models\ShopeeAdCampaign::whereIn('marketplace_shop_id', $shops->pluck('id'))
            ->when($shopId, fn ($q) => $q->where('marketplace_shop_id', $shopId))
            ->withSum(['stats as expense' => fn ($q) => $q->whereBetween('date', [$from, $to])], 'expense')
            ->withSum(['stats as gmv' => fn ($q) => $q->whereBetween('date', [$from, $to])], 'gmv')
            ->withSum(['stats as clicks' => fn ($q) => $q->whereBetween('date', [$from, $to])], 'clicks')
            ->withSum(['stats as impressions' => fn ($q) => $q->whereBetween('date', [$from, $to])], 'impressions')
            ->withSum(['stats as orders' => fn ($q) => $q->whereBetween('date', [$from, $to])], 'orders')
            ->get();

        $adByItem = [];
        $shopAutoAds = [];
        foreach ($adCampaigns as $c) {
            $itemIds = array_values(array_filter(array_map('intval', $c->item_ids ?? [])));
            if (! count($itemIds)) {
                if (($c->ad_type === 'auto' || $c->ad_type === 'shop_auto') && ($c->status ?? 'ongoing') === 'ongoing') {
                    $shopAutoAds[$c->marketplace_shop_id] = true;
                }
                continue;
            }
            $share = 1 / count($itemIds);
            foreach ($itemIds as $iid) {
                $k = "{$c->marketplace_shop_id}:{$iid}";
                $adByItem[$k] ??= ['campaigns' => 0, 'active' => false, 'expense' => 0.0, 'gmv' => 0.0, 'clicks' => 0.0, 'impressions' => 0.0, 'orders' => 0.0];
                $adByItem[$k]['campaigns']++;
                if (($c->status ?? 'ongoing') === 'ongoing') {
                    $adByItem[$k]['active'] = true;
                }
                $adByItem[$k]['expense'] += ((float) $c->expense) * $share;
                $adByItem[$k]['gmv'] += ((float) $c->gmv) * $share;
                $adByItem[$k]['clicks'] += ((float) $c->clicks) * $share;
                $adByItem[$k]['impressions'] += ((float) $c->impressions) * $share;
                $adByItem[$k]['orders'] += ((float) $c->orders) * $share;
            }
        }

        $fromUtc = \Carbon\Carbon::parse($from, 'Asia/Jakarta')->startOfDay()->utc();
        $toUtc = \Carbon\Carbon::parse($to, 'Asia/Jakarta')->endOfDay()->utc();
        $orders = \App\Models\Order::where('user_id', $userId)
            ->where('channel', 'shopee')
            ->when($shopId, fn ($q) => $q->where('marketplace_shop_id', $shopId))
            ->whereBetween('created_at', [$fromUtc, $toUtc])
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->where(fn ($w) => $w->whereNull('external_status')->orWhereNotIn('external_status', ['CANCELLED', 'IN_CANCEL']))
            ->get(['id', 'marketplace_shop_id', 'items', 'subtotal', 'marketplace_fee', 'escrow_amount', 'fee_breakdown']);

        // Real Shopee fee rate per shop (fallback to MarginCheck::DEFAULT_FEE_RATE when no settled orders yet).
        $feeRates = \App\Models\Order::where('user_id', $userId)
            ->whereIn('marketplace_shop_id', $shops->pluck('id'))
            ->where('channel', 'shopee')
            ->where('marketplace_fee', '>', 0)->where('subtotal', '>', 0)
            ->where('created_at', '>=', now()->subDays(90))
            ->where(fn ($w) => $w->whereNull('external_status')->orWhereNotIn('external_status', ['CANCELLED', 'IN_CANCEL']))
            ->selectRaw('marketplace_shop_id, SUM(marketplace_fee) as fee, SUM(subtotal) as sub, COUNT(*) as n')
            ->groupBy('marketplace_shop_id')->get()
            ->mapWithKeys(fn ($r) => [$r->marketplace_shop_id => $r->n >= 1 && $r->sub > 0 ? min(0.5, max(0, $r->fee / $r->sub)) : \App\Support\MarginCheck::DEFAULT_FEE_RATE]);

        $periodSales = [];
        $variantSales = [];
        foreach ($orders as $o) {
            $seenInOrder = [];
            $seenVarInOrder = [];
            $orderItems = $o->items ?? [];
            $orderItemRevs = [];
            $orderTotalRev = 0;
            foreach ($orderItems as $idx => $it) {
                $qty = max(1, (int) ($it['qty'] ?? 1));
                $unitPrice = (int) ($it['discounted_price'] ?? $it['price'] ?? 0);
                $rev = (int) ($it['subtotal'] ?? ($unitPrice * $qty));
                $orderItemRevs[$idx] = $rev;
                $orderTotalRev += $rev;
            }
            $orderSub = (int) ($o->subtotal ?: $orderTotalRev);
            $orderFee = (int) ($o->marketplace_fee ?? 0);
            if ($orderFee <= 0 && $o->escrow_amount !== null && $orderSub > (int) $o->escrow_amount) {
                $orderFee = $orderSub - (int) $o->escrow_amount;
            }
            if ($orderFee <= 0) {
                $rate = (float) ($feeRates[$o->marketplace_shop_id] ?? \App\Support\MarginCheck::DEFAULT_FEE_RATE);
                $orderFee = (int) round($orderSub * $rate);
            }
            foreach ($orderItems as $idx => $it) {
                $iid = (int) ($it['item_id'] ?? 0);
                if (! $iid) {
                    continue;
                }
                $key = "{$o->marketplace_shop_id}:{$iid}";
                $qty = max(1, (int) ($it['qty'] ?? 1));
                $rev = $orderItemRevs[$idx];
                $fee = $orderTotalRev > 0 ? (int) round($orderFee * ($rev / $orderTotalRev)) : 0;
                $periodSales[$key] ??= ['units' => 0, 'orders' => 0, 'revenue' => 0, 'fee' => 0];
                $periodSales[$key]['units'] += $qty;
                $periodSales[$key]['revenue'] += $rev;
                $periodSales[$key]['fee'] += $fee;
                if (! isset($seenInOrder[$key])) {
                    $periodSales[$key]['orders']++;
                    $seenInOrder[$key] = true;
                }

                $mid = (int) ($it['model_id'] ?? 0);
                $vName = mb_strtolower(trim((string) ($it['variant'] ?? '')));
                $vKey = $mid > 0 ? "{$key}:m:{$mid}" : ($vName !== '' ? "{$key}:n:{$vName}" : "{$key}:m:0");
                $variantSales[$vKey] ??= ['units' => 0, 'orders' => 0, 'revenue' => 0, 'fee' => 0];
                $variantSales[$vKey]['units'] += $qty;
                $variantSales[$vKey]['revenue'] += $rev;
                $variantSales[$vKey]['fee'] += $fee;
                if (! isset($seenVarInOrder[$vKey])) {
                    $variantSales[$vKey]['orders']++;
                    $seenVarInOrder[$vKey] = true;
                }
            }
        }

        $shopNames = $shops->pluck('shop_name', 'id');
        $rows = [];
        foreach ($grouped as $key => $variants) {
            $first = $variants->first();
            $skus = $variants->pluck('sku')->filter()->unique()->values()->all();
            if ($search !== '' && ! str_contains(mb_strtolower($first->name), $search) && ! str_contains(mb_strtolower(implode(' ', $skus)), $search)) {
                continue;
            }
            $st = $stats[$key] ?? null;
            $ps = $periodSales[$key] ?? ['units' => 0, 'orders' => 0, 'revenue' => 0, 'fee' => 0];
            $ad = $adByItem[$key] ?? null;
            $hasAutoAd = ! empty($shopAutoAds[$first->marketplace_shop_id]);
            $adActive = ($ad && $ad['active']) || $hasAutoAd;
            $isAdvertised = $ad !== null || $hasAutoAd;
            if ($adFilter === 'advertised' && ! $adActive) {
                continue;
            }
            if ($adFilter === 'organic' && $adActive) {
                continue;
            }

            // Use Stok Master when linked (deduplicated per stock_master_id so shared SKU isn't double-counted)
            $seenMasters = [];
            $masterStock = 0;
            $hasMasterStock = false;
            $shopeeStock = (int) $variants->sum('stock');
            foreach ($variants as $v) {
                if ($v->stock_master_id && $v->stockMaster) {
                    $hasMasterStock = true;
                    if (! isset($seenMasters[$v->stock_master_id])) {
                        $seenMasters[$v->stock_master_id] = true;
                        $masterStock += (int) $v->stockMaster->stock;
                    }
                } else {
                    $masterStock += (int) $v->stock;
                }
            }

            $adExpense = $ad ? (int) round($ad['expense']) : 0;
            $adGmv = $ad ? (int) round($ad['gmv']) : 0;
            $adRoas = $adExpense > 0 ? round($adGmv / $adExpense, 2) : 0;

            $variantRows = $variants->map(function ($v) use ($key, $variantSales, $ps, $adExpense) {
                $mid = (int) ($v->model_id ?? 0);
                $vName = mb_strtolower(trim((string) ($v->model_name ?? '')));
                $vs = ($mid > 0 ? ($variantSales["{$key}:m:{$mid}"] ?? null) : null)
                    ?? ($vName !== '' ? ($variantSales["{$key}:n:{$vName}"] ?? null) : null)
                    ?? ($variantSales["{$key}:m:0"] ?? ['units' => 0, 'orders' => 0, 'revenue' => 0, 'fee' => 0]);

                $hpp = (int) ($v->cost_price ?: $v->product?->cost_price ?: 0);
                $varFee = (int) ($vs['fee'] ?? 0);
                $varAd = ($adExpense > 0 && ($ps['revenue'] ?? 0) > 0)
                    ? (int) round($adExpense * ($vs['revenue'] / $ps['revenue']))
                    : 0;

                return [
                    'id' => $v->id,
                    'model_id' => $mid,
                    'name' => $v->model_name ?: ($v->sku ?: 'Standar'),
                    'sku' => $v->sku,
                    'price' => (int) $v->price,
                    'cost_price' => $hpp > 0 ? $hpp : null,
                    'stock' => ($v->stock_master_id && $v->stockMaster) ? (int) $v->stockMaster->stock : (int) $v->stock,
                    'shopee_stock' => (int) $v->stock,
                    'has_master_stock' => (bool) ($v->stock_master_id && $v->stockMaster),
                    'period_units' => $vs['units'],
                    'period_orders' => $vs['orders'],
                    'period_revenue' => $vs['revenue'],
                    'period_fee' => $varFee,
                    'period_ad' => $varAd,
                    'period_net' => $vs['revenue'] - $varFee - $varAd,
                ];
            })->sortByDesc('period_units')->values()->all();

            $views = (int) ($st['views'] ?? 0);
            $sales = (int) ($st['sales'] ?? 0);
            $views7d = $st['views_7d'] ?? null;
            $sales7d = $st['sales_7d'] ?? null;
            $needsAttention = $views >= 100 && $ps['units'] === 0 && ($sales7d === null || $sales7d === 0);

            $rows[] = [
                'key' => $key,
                'shop_id' => (int) $first->marketplace_shop_id,
                'shop_name' => $shopNames[$first->marketplace_shop_id] ?? 'Toko',
                'item_id' => (int) $first->item_id,
                'name' => $first->name,
                'sku' => $skus[0] ?? null,
                'image' => $first->image,
                'price_min' => (int) $variants->min('price'),
                'price_max' => (int) $variants->max('price'),
                'hpp_min' => collect($variantRows)->pluck('cost_price')->filter()->min(),
                'hpp_max' => collect($variantRows)->pluck('cost_price')->filter()->max(),
                'stock' => $hasMasterStock ? $masterStock : $shopeeStock,
                'shopee_stock' => $shopeeStock,
                'has_master_stock' => $hasMasterStock,
                'status' => $first->status,
                'views' => $views,
                'likes' => (int) ($st['likes'] ?? 0),
                'sales' => $sales,
                'rating' => $st['rating'] ?? null,
                'comments' => (int) ($st['comments'] ?? 0),
                'views_7d' => $views7d,
                'sales_7d' => $sales7d,
                'stat_date' => $st['date'] ?? null,
                'period_units' => $ps['units'],
                'period_orders' => $ps['orders'],
                'period_revenue' => $ps['revenue'],
                'period_fee' => $ps['fee'] ?? 0,
                'period_net' => $ps['revenue'] - ($ps['fee'] ?? 0) - $adExpense,
                'conversion_rate' => $views > 0 ? round(($sales / $views) * 100, 2) : 0,
                'needs_attention' => $needsAttention,
                'is_advertised' => $isAdvertised,
                'ad_active' => $adActive,
                'ad_auto' => $ad === null && $hasAutoAd,
                'ad_campaigns' => $ad ? $ad['campaigns'] : ($hasAutoAd ? 1 : 0),
                'ad_expense' => $adExpense,
                'ad_gmv' => $adGmv,
                'ad_clicks' => $ad ? (int) round($ad['clicks']) : 0,
                'ad_impressions' => $ad ? (int) round($ad['impressions']) : 0,
                'ad_orders' => $ad ? (int) round($ad['orders']) : 0,
                'ad_roas' => $adRoas,
                'variants' => $variantRows,
            ];
        }

        usort($rows, function ($a, $b) use ($sort) {
            switch ($sort) {
                case 'units':
                    return ($b['period_units'] <=> $a['period_units']) ?: ($b['period_revenue'] <=> $a['period_revenue']);
                case 'views':
                    return $b['views'] <=> $a['views'];
                case 'likes':
                    return $b['likes'] <=> $a['likes'];
                case 'sales':
                    return $b['sales'] <=> $a['sales'];
                case 'rating':
                    return (($b['rating'] ?? 0) <=> ($a['rating'] ?? 0)) ?: ($b['comments'] <=> $a['comments']);
                case 'attention':
                    return ($b['needs_attention'] <=> $a['needs_attention']) ?: ($b['views'] <=> $a['views']);
                case 'ad_expense':
                    return ($b['ad_expense'] <=> $a['ad_expense']) ?: ($b['ad_gmv'] <=> $a['ad_gmv']);
                case 'ad_roas':
                    return ($b['ad_roas'] <=> $a['ad_roas']) ?: ($b['ad_gmv'] <=> $a['ad_gmv']);
                default:
                    return ($b['period_revenue'] <=> $a['period_revenue']) ?: ($b['ad_expense'] <=> $a['ad_expense']) ?: ($b['views'] <=> $a['views']);
            }
        });

        $rated = array_filter($rows, fn ($r) => $r['rating'] !== null);
        $dates = array_filter(array_column($rows, 'stat_date'));
        $totalAdExpense = array_sum(array_column($rows, 'ad_expense'));
        $totalAdGmv = array_sum(array_column($rows, 'ad_gmv'));

        return [
            'from' => $from,
            'to' => $to,
            'shops' => $shops->values(),
            'summary' => [
                'total_products' => count($rows),
                'total_views' => array_sum(array_column($rows, 'views')),
                'total_likes' => array_sum(array_column($rows, 'likes')),
                'total_sales' => array_sum(array_column($rows, 'sales')),
                'period_units' => array_sum(array_column($rows, 'period_units')),
                'period_revenue' => array_sum(array_column($rows, 'period_revenue')),
                'period_fee' => array_sum(array_column($rows, 'period_fee')),
                'period_net' => array_sum(array_column($rows, 'period_net')),
                'avg_rating' => count($rated) ? round(array_sum(array_column($rated, 'rating')) / count($rated), 2) : null,
                'low_conversion_count' => count(array_filter($rows, fn ($r) => $r['needs_attention'])),
                'advertised_count' => count(array_filter($rows, fn ($r) => $r['ad_active'])),
                'total_ad_expense' => $totalAdExpense,
                'total_ad_gmv' => $totalAdGmv,
                'total_ad_roas' => $totalAdExpense > 0 ? round($totalAdGmv / $totalAdExpense, 2) : 0,
                'last_synced_date' => $dates ? max($dates) : null,
            ],
            'items' => $rows,
        ];
    }
}

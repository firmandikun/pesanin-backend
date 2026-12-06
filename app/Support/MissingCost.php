<?php

namespace App\Support;

use App\Models\MarketplaceListing;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockMaster;
use App\Models\User;
use App\Support\Shopee\SkuGenerator;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * "N pesanan berisi produk tanpa HPP" on the dashboard: which products those orders hold, so the seller fills their
 * HPP right there, and for a Shopee listing without a SKU, gives it one. A SKU that already exists in Stok Master
 * joins that master, so the listing's stock follows the master from then on (and takes its HPP when it has one).
 */
class MissingCost
{
    /** Same orders and the same cost lookup as the dashboard's profit figures (Analytics::breakdown). */
    public static function rows(User $user, Carbon $from, Carbon $to, ?string $channel = null, ?int $shopId = null): array
    {
        $orders = Analytics::salesQuery($user, $from, $to, $channel, $shopId)->get(['id', 'channel', 'status', 'external_status', 'marketplace_shop_id', 'product_id', 'store_id', 'items', 'quantity', 'total']);
        $productCost = Product::withTrashed()->where('user_id', $user->id)->where('cost_price', '>', 0)->pluck('cost_price', 'id')->all();
        $listings = MarketplaceListing::where('user_id', $user->id)->with('shop:id,shop_name')->get()
            ->keyBy(fn ($l) => "{$l->marketplace_shop_id}:{$l->item_id}:".(int) $l->model_id);
        $hasCost = fn (?MarketplaceListing $l) => $l && (int) $l->cost_price > 0;

        $rows = [];
        $add = function (string $key, array $base, int $qty, int $orderId) use (&$rows) {
            $rows[$key] ??= $base + ['qty' => 0, 'orders' => []];
            $rows[$key]['qty'] += $qty;
            $rows[$key]['orders'][$orderId] = true;
        };

        foreach ($orders as $o) {
            if ($o->channel === 'shopee') {
                if ($o->status === 'cancelled' || in_array($o->external_status, ['CANCELLED', 'IN_CANCEL', 'TO_RETURN'], true) || $o->status === 'refunded') {
                    continue;
                }
                foreach ($o->items ?? [] as $i) {
                    $exact = $listings["{$o->marketplace_shop_id}:".($i['item_id'] ?? 0).':'.($i['model_id'] ?? 0)] ?? null;
                    $parent = $listings["{$o->marketplace_shop_id}:".($i['item_id'] ?? 0).':0'] ?? null;
                    if ($hasCost($exact) || $hasCost($parent) || isset($productCost[$i['product_id'] ?? 0]) || ! empty($i['cost_price'])) {
                        continue;
                    }
                    $l = $exact ?? $parent;
                    $qty = (int) ($i['qty'] ?? 1);
                    if ($l) {
                        $add("l{$l->id}", ['type' => 'listing', 'id' => $l->id, 'name' => $l->name, 'variant' => $l->model_name, 'image' => $l->image ?: ($i['image'] ?? null),
                            'shop' => $l->shop?->shop_name, 'sku' => $l->sku ?: null, 'price' => (int) $l->price, 'stock' => (int) $l->stock,
                            'master_id' => $l->stock_master_id, 'status' => $l->status], $qty, $o->id);
                    } else {
                        // Not in the product list yet (sync products first); shown so the count adds up.
                        $add('n'.md5(($i['name'] ?? '').'|'.($i['variant'] ?? '')), ['type' => 'unsynced', 'id' => null, 'name' => $i['name'] ?? 'Produk Shopee',
                            'variant' => $i['variant'] ?? null, 'image' => $i['image'] ?? null, 'shop' => null, 'sku' => $i['sku'] ?? null,
                            'price' => (int) ($i['price'] ?? 0), 'stock' => null, 'master_id' => null, 'status' => null], $qty, $o->id);
                    }
                }

                continue;
            }
            // Pesanin checkout / Toko Online orders: the product's own HPP.
            $lines = $o->store_id && $o->items
                ? collect($o->items)->map(fn ($i) => [(int) ($i['product_id'] ?? 0), (int) ($i['qty'] ?? 1)])
                : collect([[(int) $o->product_id, (int) $o->quantity]]);
            foreach ($lines as [$pid, $qty]) {
                if ($pid && ! isset($productCost[$pid])) {
                    $add("p{$pid}", ['type' => 'product', 'id' => $pid], $qty, $o->id);
                }
            }
        }

        // Product details for Pesanin products.
        $pids = collect($rows)->where('type', 'product')->pluck('id')->all();
        $products = $pids ? Product::withTrashed()->where('user_id', $user->id)->whereIn('id', $pids)->get(['id', 'name', 'images', 'price', 'sku'])->keyBy('id') : collect();
        foreach ($rows as $k => $r) {
            if ($r['type'] === 'product') {
                $p = $products[$r['id']] ?? null;
                $rows[$k] += ['name' => $p?->name ?? 'Produk dihapus', 'variant' => null, 'image' => $p?->images[0] ?? null, 'shop' => 'Pesanin',
                    'sku' => $p?->sku ?: null, 'price' => (int) ($p?->price ?? 0), 'stock' => null, 'master_id' => null, 'status' => null];
            }
        }

        // Stok Master already linked, and every master SKU so the page can say "this SKU follows master stock" while typing.
        $masters = StockMaster::where('user_id', $user->id)->get(['id', 'sku', 'name', 'stock']);
        $masterHpp = self::masterHpp($masters->pluck('id')->all());
        $byId = $masters->keyBy('id');
        $out = collect($rows)->map(function ($r) use ($byId, $masterHpp) {
            $m = $r['master_id'] ? $byId[$r['master_id']] ?? null : null;
            $r['orders'] = count($r['orders']);
            $r['master'] = $m ? ['id' => $m->id, 'sku' => $m->sku, 'stock' => (int) $m->stock, 'hpp' => $masterHpp[$m->id] ?? null] : null;
            unset($r['master_id']);

            return $r;
        })->sortByDesc('qty')->values();

        return [
            'orders' => collect($rows)->flatMap(fn ($r) => array_keys($r['orders']))->unique()->count(),
            'rows' => $out->all(),
            'masters' => $masters->map(fn ($m) => ['id' => $m->id, 'sku' => $m->sku, 'name' => $m->name, 'stock' => (int) $m->stock, 'hpp' => $masterHpp[$m->id] ?? null])->values()->all(),
        ];
    }

    /**
     * Save what the seller filled. Listings: SKU first (written to Shopee; a SKU that exists in Stok Master joins it
     * and takes master stock), then HPP. Products: HPP.
     * @param  array<int, array{type: string, id: int, cost_price?: int|null, sku?: string|null}>  $items
     */
    public static function save(User $user, array $items): array
    {
        $saved = 0;
        $failed = [];
        $joined = [];

        // 1. New SKUs for listings that have none (one Shopee call per product).
        $skus = [];
        foreach ($items as $it) {
            if ($it['type'] === 'listing' && ! empty($it['sku'])) {
                $skus[(int) $it['id']] = strtoupper(trim($it['sku']));
            }
        }
        if ($skus) {
            $own = MarketplaceListing::where('user_id', $user->id)->whereIn('id', array_keys($skus))->get()->keyBy('id');
            // Only listings that still have no SKU: an existing SKU is changed from Produk Shopee, not from here.
            $skus = collect($skus)->filter(fn ($s, $id) => isset($own[$id]) && ! $own[$id]->sku)->all();
            if ($skus) {
                $res = (new SkuGenerator)->save($user->id, $skus);
                foreach ($res['failed'] as $id => $msg) {
                    $failed[$id] = "SKU: {$msg}";
                }
                foreach (MarketplaceListing::whereIn('id', array_keys($skus))->whereNotNull('stock_master_id')->with('stockMaster:id,sku,stock')->get() as $l) {
                    if (! isset($failed[$l->id]) && $l->stockMaster) {
                        $joined[$l->id] = ['sku' => $l->stockMaster->sku, 'stock' => (int) $l->stockMaster->stock];
                    }
                }
            }
        }

        // 2. HPP.
        foreach ($items as $it) {
            $cost = isset($it['cost_price']) && $it['cost_price'] !== null ? (int) $it['cost_price'] : null;
            if (! $cost) {
                continue;
            }
            if ($it['type'] === 'listing') {
                $l = MarketplaceListing::where('user_id', $user->id)->find((int) $it['id']);
                if (! $l) {
                    continue;
                }
                $l->update(['cost_price' => $cost]);
                if ($l->stock_master_id && ($m = StockMaster::find($l->stock_master_id))) {
                    MasterStock::syncHpp($m); // the other shops' listings of this SKU get the same HPP
                }
                $saved++;
            } elseif ($it['type'] === 'product') {
                $updated = Product::where('user_id', $user->id)->whereKey((int) $it['id'])->update(['cost_price' => $cost]);
                if ($updated) {
                    SalesTargets::forget($user->id);
                }
                $saved += $updated;
            }
        }

        $skuSaved = count(array_diff_key($skus, $failed));

        return ['saved' => $saved, 'skus' => $skuSaved, 'joined' => $joined, 'failed' => $failed];
    }

    /** HPP known for each master (the highest of its listings', as MasterStock::syncHpp uses). */
    private static function masterHpp(array $ids): array
    {
        if (! $ids) {
            return [];
        }

        return MarketplaceListing::whereIn('stock_master_id', $ids)->where('cost_price', '>', 0)
            ->selectRaw('stock_master_id, MAX(cost_price) as hpp')->groupBy('stock_master_id')->pluck('hpp', 'stock_master_id')
            ->map(fn ($v) => (int) $v)->all();
    }

    public static function validate(array $input): array
    {
        $rules = [
            'items' => 'required|array|min:1|max:500',
            'items.*.type' => 'required|in:listing,product',
            'items.*.id' => 'required|integer',
            'items.*.cost_price' => 'nullable|integer|min:0|max:1000000000',
            'items.*.sku' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._\/-]+$/'],
        ];
        $v = validator($input, $rules, ['items.*.sku.regex' => 'SKU hanya boleh huruf, angka, titik, garis miring, strip dan garis bawah (tanpa spasi).']);
        if ($v->fails()) {
            throw new ValidationException($v);
        }

        return $v->validated()['items'];
    }
}

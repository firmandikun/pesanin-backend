<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CollectedProduct;
use Illuminate\Http\Request;

/** Kotak Koleksi: koleksi → edit/atur harga massal → terbitkan ke Shopee (lewat halaman publish). */
class CollectBoxController extends Controller
{
    private function q(Request $r)
    {
        return CollectedProduct::where('user_id', $r->user()->id);
    }

    public function index(Request $r)
    {
        $status = $r->query('status', 'draft');
        $q = $this->q($r)->when(in_array($status, ['draft', 'published']), fn ($x) => $x->where('status', $status))
            ->when($r->query('search'), fn ($x, $s) => $x->where('name', 'like', '%'.$s.'%'))
            ->latest('updated_at');

        return [
            'items' => $q->paginate(min(100, (int) $r->query('per_page', 30))),
            'counts' => ['draft' => $this->q($r)->where('status', 'draft')->count(), 'published' => $this->q($r)->where('status', 'published')->count()],
        ];
    }

    /** Dari extension. Link yang sama dikoleksi lagi → diperbarui, bukan dobel. */
    public function store(Request $r)
    {
        $d = $r->validate([
            'source_url' => 'required|url|max:1000', 'site' => 'nullable|string|max:100',
            'name' => 'required|string|min:3|max:255', 'description' => 'nullable|string|max:5000',
            'cost_price' => 'nullable|numeric|min:0', 'sku' => 'nullable|string|max:100',
            'images' => 'nullable|array|max:24', 'images.*' => 'url|max:1000',
            'meta' => 'nullable|array',
            'meta.category_id' => 'nullable|integer', 'meta.category_path' => 'nullable|string|max:500',
            'meta.brand_id' => 'nullable|integer', 'meta.brand_name' => 'nullable|string|max:255',
            'meta.condition' => 'nullable|in:NEW,USED', 'meta.pre_order' => 'nullable|boolean', 'meta.days_to_ship' => 'nullable|integer',
            'meta.attributes' => 'nullable|array|max:100', 'meta.tiers' => 'nullable|array|max:2', 'meta.models' => 'nullable|array|max:500',
            'meta.video' => 'nullable|string|max:1000',
        ]);
        $url = preg_replace('/[?#].*$/', '', $d['source_url']);
        $hash = hash('sha256', $url);
        $item = $this->q($r)->where('source_hash', $hash)->first();
        $dup = (bool) $item;
        $item ??= new CollectedProduct(['source_hash' => $hash]);
        $item->user_id = $r->user()->id;
        $item->fill([
            'source_url' => $d['source_url'], 'source_site' => $d['site'] ?? parse_url($url, PHP_URL_HOST),
            'name' => mb_substr($d['name'], 0, 255), 'description' => $d['description'] ?? null,
            'cost_price' => (int) round($d['cost_price'] ?? 0), 'sku' => $d['sku'] ?? null,
            'images' => array_values(array_unique($d['images'] ?? [])),
            'meta' => isset($d['meta']) ? collect($r->input('meta'))->only(['category_id', 'category_path', 'brand_id', 'brand_name', 'condition', 'pre_order', 'days_to_ship', 'attributes', 'tiers', 'models', 'video'])->all() : $item->meta,
        ]);
        // Stok dari varian sumber jadi stok awal (bisa diubah di Kotak Koleksi).
        if (! $dup && ! empty($d['meta']['models'])) $item->stock = (int) collect($d['meta']['models'])->sum('stock');
        if (! $dup && ! empty($d['meta']['models'])) {
            $prices = collect($d['meta']['models'])->pluck('price')->filter();
            if ($prices->isNotEmpty() && empty($d['cost_price'])) $item->cost_price = (int) $prices->min();
        }
        if (! $dup) $item->status = 'draft';
        $item->save();

        return response()->json(['item' => $item, 'duplicate' => $dup], $dup ? 200 : 201);
    }

    public function show(Request $r, int $id)
    {
        return $this->q($r)->findOrFail($id);
    }

    public function update(Request $r, int $id)
    {
        $item = $this->q($r)->findOrFail($id);
        $item->update($r->validate([
            'name' => 'sometimes|string|min:3|max:255', 'description' => 'sometimes|nullable|string|max:5000',
            'cost_price' => 'sometimes|integer|min:0', 'price' => 'sometimes|integer|min:0',
            'stock' => 'sometimes|integer|min:0', 'weight' => 'sometimes|integer|min:1',
            'sku' => 'sometimes|nullable|string|max:100', 'images' => 'sometimes|array|max:24', 'images.*' => 'url|max:1000',
            'meta' => 'sometimes|nullable|array',
        ]));

        return $item;
    }

    /** Atur harga/stok/berat massal. Harga dari HPP: persen markup atau tambah rupiah, dibulatkan. */
    public function bulk(Request $r)
    {
        $d = $r->validate([
            'ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer',
            'price_mode' => 'nullable|in:percent,add,set', 'price_value' => 'nullable|numeric|min:0',
            'round' => 'nullable|integer|in:1,100,500,1000',
            'stock' => 'nullable|integer|min:0', 'weight' => 'nullable|integer|min:1',
        ]);
        $round = $d['round'] ?? 100;
        $items = $this->q($r)->whereIn('id', $d['ids'])->get();
        foreach ($items as $it) {
            if (! empty($d['price_mode']) && isset($d['price_value'])) {
                $v = (float) $d['price_value'];
                $p = match ($d['price_mode']) {
                    'percent' => $it->cost_price * (1 + $v / 100),
                    'add' => $it->cost_price + $v,
                    'set' => $v,
                };
                $it->price = (int) (ceil($p / $round) * $round);
            }
            if (isset($d['stock'])) $it->stock = $d['stock'];
            if (isset($d['weight'])) $it->weight = $d['weight'];
            $it->save();
        }

        return ['updated' => $items->count()];
    }

    public function destroy(Request $r)
    {
        $d = $r->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer']);

        return ['deleted' => $this->q($r)->whereIn('id', $d['ids'])->delete()];
    }

    /** Dipanggil halaman publish setelah berhasil tayang di Shopee. */
    public function published(Request $r, int $id)
    {
        $item = $this->q($r)->findOrFail($id);
        $d = $r->validate(['shops' => 'required|array|min:1', 'shops.*.shop_id' => 'required|integer', 'shops.*.shop_name' => 'nullable|string|max:255', 'shops.*.item_id' => 'nullable|integer']);
        $list = collect($item->published ?? []);
        foreach ($d['shops'] as $s) {
            $list = $list->reject(fn ($x) => ($x['shop_id'] ?? 0) == $s['shop_id'])->push($s + ['at' => now()->toIso8601String()]);
        }
        $item->update(['status' => 'published', 'published' => $list->values()->all()]);

        return $item;
    }
}

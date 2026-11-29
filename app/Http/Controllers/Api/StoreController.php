<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\Store;
use App\Support\StoreCheckout;
use App\Support\StoreTemplates;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Toko Online settings: pick a template, then edit the look, sections, products and contacts. */
class StoreController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        $store = Store::where('user_id', $user->id)->first();

        return [
            'store' => $store,
            'url' => $store ? rtrim(config('app.frontend_url'), '/')."/toko/{$store->slug}" : null,
            'templates' => collect(StoreTemplates::all())->map(fn ($t, $k) => ['key' => $k, 'name' => $t['name'], 'description' => $t['description'], 'theme' => $t['theme']])->values(),
            'fonts' => StoreTemplates::FONTS,
            'styles' => StoreTemplates::STYLES,
            'section_types' => StoreTemplates::SECTION_TYPES,
            // Every product of the seller, with whether the store can sell it (own physical stock only).
            'products' => Product::where('user_id', $user->id)->orderBy('name')->get(['id', 'name', 'images', 'category', 'price', 'sale_price', 'status', 'type', 'dropship_product_id'])
                ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'image' => $p->images[0] ?? null, 'category' => $p->category, 'price' => $p->sellingPrice(),
                    'sellable' => $p->status === 'active' && $p->type === 'physical' && ! $p->dropship_product_id,
                    'reason' => $p->status !== 'active' ? 'Produk draft' : ($p->type !== 'physical' ? 'Produk digital' : ($p->dropship_product_id ? 'Produk dropship' : null))]),
            'has_pickup' => (bool) $user->pickupAddress(),
            'orders' => $store ? $store->orders()->where('is_abandoned', false)->count() : 0,
        ];
    }

    /** Create the store from a template (first time). */
    public function store(Request $request)
    {
        $data = $request->validate(['template' => ['required', Rule::in(array_keys(StoreTemplates::all()))]]);
        abort_if(Store::where('user_id', $request->user()->id)->exists(), 422, 'Toko online sudah dibuat.');
        $store = StoreTemplates::make($request->user(), $data['template']);
        ActivityLog::record($request->user(), 'store.create', "Membuat Toko Online {$store->name}");

        return response()->json($store, 201);
    }

    /** Switch template: new look; the sections are replaced only when asked. */
    public function template(Request $request)
    {
        $data = $request->validate(['template' => ['required', Rule::in(array_keys(StoreTemplates::all()))], 'replace_sections' => 'boolean']);
        $store = Store::where('user_id', $request->user()->id)->firstOrFail();
        StoreTemplates::apply($store, $data['template'], $data['replace_sections'] ?? true)->save();

        return $store;
    }

    public function update(Request $request)
    {
        $store = Store::where('user_id', $request->user()->id)->firstOrFail();
        $color = ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'];
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'slug' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique('stores', 'slug')->ignore($store->id)],
            'is_published' => 'boolean',
            'theme' => 'required|array',
            'theme.primary' => $color, 'theme.accent' => $color, 'theme.background' => $color, 'theme.surface' => $color, 'theme.text' => $color,
            'theme.font' => ['nullable', Rule::in(StoreTemplates::FONTS)],
            'theme.heading_font' => ['nullable', Rule::in(StoreTemplates::FONTS)],
            'theme.radius' => 'nullable|in:none,md,lg,full',
            'theme.card' => 'nullable|in:border,shadow,flat',
            'theme.hero' => 'nullable|in:split,full,center',
            'theme.columns' => 'nullable|integer|in:2,3,4,5,6',
            'theme.style' => ['nullable', Rule::in(StoreTemplates::STYLES)],
            'sections' => 'present|array|max:30',
            'sections.*.id' => 'required|string|max:20',
            'sections.*.type' => ['required', Rule::in(StoreTemplates::SECTION_TYPES)],
            'sections.*.enabled' => 'boolean',
            'settings' => 'required|array',
            'settings.tagline' => 'nullable|string|max:160',
            'settings.logo' => 'nullable|url|max:500',
            'settings.whatsapp' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\s-]{8,20}$/'],
            'settings.instagram' => 'nullable|string|max:80',
            'settings.tiktok' => 'nullable|string|max:80',
            'settings.facebook' => 'nullable|string|max:120',
            'settings.address' => 'nullable|string|max:300',
            'settings.product_ids' => 'nullable|array|max:500',
            'settings.product_ids.*' => 'integer',
            'settings.payment_methods' => 'required|array|min:1',
            'settings.payment_methods.*' => Rule::in(StoreCheckout::METHODS),
            'settings.floating_whatsapp' => 'boolean',
            'settings.seo_description' => 'nullable|string|max:300',
        ], ['slug.regex' => 'Alamat toko hanya huruf kecil, angka, dan tanda strip.', 'slug.unique' => 'Alamat toko ini sudah dipakai.', 'settings.payment_methods.required' => 'Pilih minimal satu metode pembayaran.']);

        // Section content is free-form per type: keep it to plain strings/lists of a sane size.
        $data['sections'] = array_map(fn ($s) => self::cleanSection($s), $request->input('sections', []));
        $ids = $data['settings']['product_ids'] ?? null;
        $data['settings']['product_ids'] = $ids ? Product::where('user_id', $store->user_id)->whereIn('id', $ids)->pluck('id')->all() : null;

        $store->fill($data)->save();
        ActivityLog::record($request->user(), 'store.update', "Mengubah Toko Online {$store->name}");

        return $store;
    }

    /** Section content is free-form per block type: plain strings, colors, ids and lists of a sane size. */
    private static function cleanSection(array $s): array
    {
        $str = fn ($v, $max = 300) => is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : null;
        $color = fn ($v) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? $v : null;
        $url = fn ($v) => is_string($v) && preg_match('#^(https?://|/|\#)#', trim($v)) ? mb_substr(trim($v), 0, 500) : null;
        $out = ['id' => $str($s['id'] ?? '', 20), 'type' => $s['type'], 'enabled' => (bool) ($s['enabled'] ?? true)];
        foreach (['title' => 160, 'subtitle' => 300, 'text' => 3000, 'button' => 40, 'category' => 80] as $k => $max) {
            if (array_key_exists($k, $s)) {
                $out[$k] = $str($s[$k], $max);
            }
        }
        foreach (['image', 'link', 'video'] as $k) {
            if (! empty($s[$k])) {
                $out[$k] = $url($s[$k]);
            }
        }
        foreach (['source' => ['all', 'category', 'picked', 'bestseller', 'newest', 'discount'], 'layout' => ['grid', 'carousel', 'split', 'full', 'center'],
            'style' => ['icons', 'chips', 'tiles'], 'align' => ['left', 'center']] as $k => $allowed) {
            if (isset($s[$k]) && in_array($s[$k], $allowed, true)) {
                $out[$k] = $s[$k];
            }
        }
        if ($c = $color($s['background'] ?? null)) {
            $out['background'] = $c;
        }
        foreach (['show_sort', 'reverse'] as $k) {
            if (isset($s[$k])) {
                $out[$k] = (bool) $s[$k];
            }
        }
        if (isset($s['limit'])) {
            $out['limit'] = max(1, min(100, (int) $s['limit']));
        }
        if (! empty($s['ends_at']) && strtotime((string) $s['ends_at'])) {
            $out['ends_at'] = date('c', strtotime((string) $s['ends_at']));
        }
        if (isset($s['product_ids']) && is_array($s['product_ids'])) {
            $out['product_ids'] = array_values(array_unique(array_map('intval', array_slice($s['product_ids'], 0, 50))));
        }
        if (isset($s['items']) && is_array($s['items'])) {
            $out['items'] = array_values(array_map(fn ($i) => is_array($i) ? array_filter([
                'icon' => $str($i['icon'] ?? null, 20), 'title' => $str($i['title'] ?? null, 120), 'subtitle' => $str($i['subtitle'] ?? null, 200),
                'text' => $str($i['text'] ?? null, 500), 'button' => $str($i['button'] ?? null, 40), 'code' => $str($i['code'] ?? null, 40),
                'name' => $str($i['name'] ?? null, 80), 'q' => $str($i['q'] ?? null, 200), 'a' => $str($i['a'] ?? null, 1000),
                'image' => ! empty($i['image']) ? $url($i['image']) : null, 'link' => ! empty($i['link']) ? $url($i['link']) : null,
                'bg' => $color($i['bg'] ?? null), 'bg2' => $color($i['bg2'] ?? null),
                'rating' => isset($i['rating']) ? max(1, min(5, (int) $i['rating'])) : null,
            ], fn ($v) => $v !== null && $v !== '') : [], array_slice($s['items'], 0, 20)));
        }

        return $out;
    }
}

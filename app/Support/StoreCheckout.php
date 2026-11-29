<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Product;
use App\Models\Region;
use App\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Toko Online cart checkout: several products in one order and one parcel.
 * Same money rules as the checkout page (variant + wholesale price, KiriminAja ongkir from the pickup address,
 * coupons, COD fee from the store default). Lines are stored in orders.items; product_id is the first line so
 * everything that still looks at a single product keeps working.
 * Only the seller's own physical products are sold here: dropship items ship from another warehouse.
 */
class StoreCheckout
{
    public const MAX_LINES = 30;

    public const METHODS = ['cod', 'bank_transfer', 'epayment'];

    /** Products shown in (and sold by) the store. */
    public static function products(Store $store, bool $everything = false): Builder
    {
        $ids = $everything ? null : $store->setting('product_ids');

        return Product::where('user_id', $store->user_id)->where('status', 'active')->where('type', 'physical')
            ->whereNull('dropship_product_id')
            ->when(is_array($ids) && $ids, fn ($q) => $q->whereIn('id', $ids));
    }

    /**
     * Units sold per product (real orders only: not abandoned, cancelled or refunded), counting every line of
     * Toko Online carts. Shown on product cards like the "terjual" count buyers know from marketplaces.
     *
     * @return array<int, int>
     */
    public static function soldCounts(Store $store, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $base = fn () => \App\Models\Order::where('user_id', $store->user_id)->where('is_abandoned', false)->whereNotIn('status', ['cancelled', 'refunded']);
        $sold = $base()->whereNull('store_id')->whereIn('product_id', $ids)->selectRaw('product_id, SUM(quantity) as units')->groupBy('product_id')
            ->pluck('units', 'product_id')->map(fn ($n) => (int) $n)->all();
        $base()->whereNotNull('store_id')->whereNotNull('items')->latest('id')->limit(5000)->pluck('items')->each(function ($items) use (&$sold, $ids) {
            foreach ((array) (is_string($items) ? json_decode($items, true) : $items) as $l) {
                $pid = (int) ($l['product_id'] ?? 0);
                if (in_array($pid, $ids, true)) {
                    $sold[$pid] = ($sold[$pid] ?? 0) + (int) ($l['qty'] ?? 1);
                }
            }
        });

        return $sold;
    }

    /** What the storefront needs of a product (never cost price, SKU or settings). */
    public static function publicProduct(Product $p, int $sold = 0): array
    {
        $stock = $p->track_stock && ! $p->allow_oversell;

        return [
            'id' => $p->id, 'slug' => $p->slug, 'name' => $p->name, 'category' => $p->category ?: null,
            'price' => (int) $p->price, 'sale_price' => $p->sale_price ? (int) $p->sale_price : null, 'selling_price' => $p->sellingPrice(),
            'images' => array_values(array_filter($p->images ?? [])), 'description' => $p->description, 'features' => $p->features ?? [],
            'min_purchase' => max(1, (int) $p->min_purchase), 'weight' => (int) $p->weight,
            'wholesale_prices' => $p->wholesale_prices ?? [],
            'variants' => collect($p->variants ?? [])->map(fn ($v) => [
                'name' => (string) ($v['name'] ?? ''), 'price' => ! empty($v['price']) ? (int) $v['price'] : null, 'image' => $v['image'] ?? null,
                'available' => ! $stock || ! isset($v['stock']) || (int) $v['stock'] > 0,
            ])->filter(fn ($v) => $v['name'] !== '')->values()->all(),
            'in_stock' => ! $stock || (int) $p->stock > 0 || collect($p->variants ?? [])->contains(fn ($v) => ! isset($v['stock']) || (int) $v['stock'] > 0),
            'is_preorder' => (bool) $p->is_preorder,
            'sold' => $sold,
            'created_at' => $p->created_at?->toIso8601String(),
        ];
    }

    public static function paymentMethods(Store $store): array
    {
        $m = array_values(array_intersect(self::METHODS, $store->setting('payment_methods') ?: self::METHODS));

        return $m ?: ['bank_transfer'];
    }

    /** E-payment channels a buyer can pick (Midtrans), as in the product checkout. */
    public const CHANNELS = ['bri_va', 'bca_va', 'qris', 'mandiri_bill', 'bni_va'];

    /**
     * What the cart can be paid with: the store's methods that every product in it allows (each product's own
     * "Metode pembayaran" setting), and the e-payment channels every product allows (none set = all).
     *
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    public static function cartPayment(Store $store, Collection $products): array
    {
        $methods = self::paymentMethods($store);
        $channels = self::CHANNELS;
        foreach ($products as $p) {
            $methods = array_values(array_intersect($methods, CheckoutService::paymentMethods($p)));
            $own = $p->form_settings['payment']['epayment']['channels'] ?? [];
            if (is_array($own) && $own) {
                $channels = array_values(array_intersect($channels, $own));
            }
        }

        return [$methods, $channels];
    }

    /**
     * Cart lines priced from the database. Throws a validation error naming the line when a product is gone,
     * a variant is missing, or the quantity is under the minimum.
     *
     * @return array{0: array<int, array>, 1: Collection<int, Product>}
     */
    private static function lines(Store $store, array $items, bool $lock = false): array
    {
        $items = array_slice(array_values(array_filter($items, 'is_array')), 0, self::MAX_LINES);
        if (! $items) {
            throw ValidationException::withMessages(['items' => 'Keranjang masih kosong.']);
        }
        $products = self::products($store)->whereIn('id', array_map(fn ($i) => (int) ($i['product_id'] ?? 0), $items))
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');

        $lines = [];
        foreach ($items as $n => $i) {
            $p = $products[(int) ($i['product_id'] ?? 0)] ?? null;
            if (! $p) {
                throw ValidationException::withMessages(["items.{$n}" => 'Ada produk di keranjang yang sudah tidak dijual. Hapus dari keranjang lalu coba lagi.']);
            }
            $variant = filled($i['variant'] ?? null) ? (string) $i['variant'] : null;
            $names = collect($p->variants ?? [])->pluck('name')->filter()->values();
            if ($names->isNotEmpty() && ! $names->contains($variant)) {
                throw ValidationException::withMessages(["items.{$n}" => "Pilih varian untuk {$p->name}."]);
            }
            if ($names->isEmpty()) {
                $variant = null;
            }
            $qty = max(1, min(1000, (int) ($i['qty'] ?? 1)));
            if ($qty < (int) $p->min_purchase) {
                throw ValidationException::withMessages(["items.{$n}" => "Minimal pembelian {$p->name} adalah {$p->min_purchase}."]);
            }
            $price = $p->unitPrice($variant, $qty);
            $image = collect($p->variants ?? [])->firstWhere('name', $variant)['image'] ?? null;
            $lines[] = ['product_id' => $p->id, 'name' => $p->name, 'variant' => $variant, 'sku' => $p->sku ?: null, 'qty' => $qty,
                'price' => $price, 'weight' => (int) $p->weight, 'image' => $image ?: ($p->images[0] ?? null)];
        }

        return [$lines, $products];
    }

    /** @return array{lines: array, subtotal: int, quantity: int, weight: int, origin: ?string, rates: array, shipping: ?array, shipping_cost: int, shipping_error: ?string, coupon: ?array, coupon_error: ?string, discount: int, cod_fee: int, total: int} */
    public static function quote(Store $store, array $input, bool $lock = false): array
    {
        [$lines, $products] = self::lines($store, $input['items'] ?? [], $lock);
        $subtotal = array_sum(array_map(fn ($l) => $l['price'] * $l['qty'], $lines));
        $qty = array_sum(array_column($lines, 'qty'));
        $weight = max(1, array_sum(array_map(fn ($l) => $l['weight'] * $l['qty'], $lines)));
        [$methods, $channels] = self::cartPayment($store, $products);
        $method = in_array($input['payment_method'] ?? null, $methods, true) ? $input['payment_method'] : null;

        $seller = $store->user;
        $origin = $seller->pickupAddress()?->region;
        $dest = ! empty($input['region_id']) ? Region::find($input['region_id']) : null;
        $rates = [];
        $shipping = null;
        $shippingError = $origin ? null : 'Penjual belum mengatur alamat pickup.';
        if ($origin && $dest) {
            $blocked = $products->first(fn (Product $p) => in_array($dest->province, ProductForm::excludedProvinces($p), true));
            if ($blocked) {
                $shippingError = "Maaf, {$blocked->name} tidak bisa dikirim ke {$dest->province}.";
            } else {
                [$live, $shippingError] = CheckoutService::rates($seller, false, $origin, $dest, $weight, $subtotal, $method);
                if ($live) {
                    $min = min(array_column($live, 'cost'));
                    $rates = array_map(fn ($r) => array_merge($r, ['cheapest' => $r['cost'] === $min]), $live);
                }
                $shipping = collect($rates)->firstWhere('code', $input['courier'] ?? null) ?? collect($rates)->firstWhere('cheapest', true);
            }
        }
        $shippingCost = (int) ($shipping['cost'] ?? 0);

        // Coupons are checked against the first product (type, product list) and the whole cart (minimum, qty).
        $first = $products[$lines[0]['product_id']];
        $coupon = CouponService::apply($first, $input['coupon_code'] ?? null, $subtotal, $qty, $shippingCost, $method, $input['phone'] ?? null);
        $discount = $coupon['discount'] + $coupon['shipping_discount'];
        $codFee = $method === 'cod'
            ? (int) round((($subtotal - $coupon['discount']) + ($shippingCost - $coupon['shipping_discount'])) * (float) $seller->cod_fee_percent / 100)
            : 0;

        return [
            'lines' => $lines, 'subtotal' => $subtotal, 'quantity' => $qty, 'weight' => $weight, 'origin' => $origin?->city,
            'rates' => $rates, 'shipping' => $shipping, 'shipping_cost' => $shippingCost, 'shipping_error' => $rates ? null : $shippingError,
            'coupon' => $coupon['coupon']?->only(['code', 'kind', 'method']), 'coupon_error' => $coupon['error'], 'discount' => $discount,
            'cod_fee' => $codFee, 'total' => max(0, $subtotal + $shippingCost - $discount + $codFee),
            'payment_methods' => $methods, 'epayment_channels' => in_array('epayment', $methods, true) ? $channels : [],
        ];
    }

    public static function rules(Store $store): array
    {
        return [
            'website' => 'prohibited', // honeypot against bots
            'items' => 'required|array|min:1|max:'.self::MAX_LINES,
            'items.*.product_id' => 'required|integer',
            'items.*.variant' => 'nullable|string|max:120',
            'items.*.qty' => 'required|integer|min:1|max:1000',
            'customer_name' => 'required|string|max:120',
            'phone' => ['required', 'string', 'max:30', 'regex:/^(\+?62|0)8[0-9]{7,12}$/'],
            'email' => 'nullable|email|max:150',
            'address' => 'required|string|max:500',
            'region_id' => 'required|exists:regions,id',
            'courier' => 'nullable|string|max:40',
            'payment_method' => 'required|in:'.implode(',', self::paymentMethods($store)),
            'payment_channel' => 'nullable|string|in:'.implode(',', self::CHANNELS),
            'notes' => 'nullable|string|max:500',
            'coupon_code' => 'nullable|string|max:40',
            'utm_source' => 'nullable|string|max:100',
            'utm_medium' => 'nullable|string|max:100',
            'utm_campaign' => 'nullable|string|max:100',
            'utm_term' => 'nullable|string|max:100',
            'utm_content' => 'nullable|string|max:100',
        ];
    }

    public static function place(Store $store, array $data, array $extra = []): Order
    {
        unset($data['website']);

        return DB::transaction(function () use ($store, $data, $extra) {
            $store->loadMissing('user');
            $quote = self::quote($store, $data, true);
            $products = Product::whereIn('id', array_column($quote['lines'], 'product_id'))->get()->keyBy('id');

            // Stock per product + variant over the whole cart (the same item can be in two lines).
            $need = [];
            foreach ($quote['lines'] as $l) {
                $need[$l['product_id']."\0".$l['variant']] = ($need[$l['product_id']."\0".$l['variant']] ?? 0) + $l['qty'];
            }
            foreach ($need as $k => $qty) {
                [$pid, $variant] = explode("\0", $k);
                $p = $products[(int) $pid];
                $left = $p->availableStock($variant ?: null);
                if ($left !== null && $left < $qty && ! $p->allow_oversell) {
                    throw ValidationException::withMessages(['items' => $left > 0 ? "Stok {$p->name} tidak cukup (tersisa {$left})." : "Maaf, {$p->name} sedang habis."]);
                }
            }
            if (! in_array($data['payment_method'], $quote['payment_methods'], true)) {
                throw ValidationException::withMessages(['payment_method' => $quote['payment_methods']
                    ? 'Metode pembayaran ini tidak tersedia untuk produk di keranjang.'
                    : 'Produk di keranjang tidak punya metode pembayaran yang sama. Pesan terpisah, ya.']);
            }
            $channel = $data['payment_method'] === 'epayment' && in_array($data['payment_channel'] ?? null, $quote['epayment_channels'], true) ? $data['payment_channel'] : null;
            if (! empty($data['coupon_code']) && $quote['coupon_error']) {
                throw ValidationException::withMessages(['coupon_code' => $quote['coupon_error']]);
            }
            if (! $quote['shipping']) {
                throw ValidationException::withMessages(['region_id' => $quote['shipping_error'] ?? 'Pengiriman ke lokasi ini belum tersedia.']);
            }

            $region = Region::find($data['region_id']);
            $first = $quote['lines'][0];
            $single = count($quote['lines']) === 1;
            $order = new Order;
            $order->forceFill(['payment_channel' => $channel] + collect($data)->only(['customer_name', 'phone', 'email', 'address', 'payment_method', 'notes',
                'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'])->all() + [
                    'user_id' => $store->user_id,
                    'store_id' => $store->id,
                    'product_id' => $first['product_id'],
                    'channel' => 'website',
                    'source' => 'checkout',
                    'items' => array_map(fn ($l) => collect($l)->except('weight')->all(), $quote['lines']),
                    'variant' => $single ? $first['variant'] : null,
                    'quantity' => $quote['quantity'],
                    'unit_price' => $single ? $first['price'] : 0,
                    'subtotal' => $quote['subtotal'],
                    'weight' => $quote['weight'],
                    'region_id' => $region->id,
                    'province' => $region->province, 'city' => $region->city, 'district' => $region->district,
                    'village' => $region->subdistrict, 'postal_code' => $region->postal_code,
                    'coupon_code' => $quote['coupon']['code'] ?? null,
                    'discount' => $quote['discount'],
                    'courier' => $quote['shipping']['name'] ?? null,
                    'courier_service' => $quote['shipping']['service'] ?? null,
                    'courier_code' => $quote['shipping']['code'] ?? null,
                    'shipping_provider' => $quote['shipping']['provider'] ?? 'manual',
                    'shipping_etd' => $quote['shipping']['etd'] ?? null,
                    'shipping_cost' => $quote['shipping_cost'],
                    'cod_fee' => $quote['cod_fee'],
                    'total' => $quote['total'],
                    'pickup_address_id' => $store->user->pickupAddress()?->id,
                    'over_quota' => OrderQuota::isOver($store->user),
                    'is_abandoned' => false,
                    'status' => 'pending',
                    'payment_status' => 'unpaid',
                    'created_at' => now(),
                ] + $extra + [
                    'cs_staff_id' => CsAssign::pick($products[$first['product_id']])?->id,
                ])->save();

            foreach ($quote['lines'] as $l) {
                if ($products[$l['product_id']]->track_stock) {
                    CheckoutService::decrementStock($products[$l['product_id']], $l['variant'], $l['qty']);
                    $products[$l['product_id']]->refresh();
                }
            }
            if ($quote['coupon']) {
                \App\Models\Coupon::where('user_id', $store->user_id)->where('code', $quote['coupon']['code'])->where('method', $quote['coupon']['method'])->increment('used_count');
            }

            return $order->load('product', 'user');
        });
    }
}

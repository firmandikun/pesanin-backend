<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Support\CodConfirm;
use App\Support\Midtrans\Midtrans;
use App\Support\StoreCheckout;
use App\Support\WhatsApp;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The buyer side of Toko Online: storefront data, cart quote and the cart checkout. */
class PublicStoreController extends Controller
{
    public function show(Request $request, string $slug)
    {
        $store = $this->find($slug, $request->boolean('preview'));
        if ($store->is_published && ! $request->boolean('preview')) {
            $store->increment('views');
        }
        // The editor's live preview gets every sellable product and picks the draft selection itself.
        $preview = $request->boolean('preview');
        $products = StoreCheckout::products($store, $preview)->orderByDesc('id')->limit(300)->get();
        $s = $store->settings ?? [];
        $sold = StoreCheckout::soldCounts($store, $products->pluck('id')->all());

        return [
            'store' => [
                'name' => $store->name, 'slug' => $store->slug, 'template' => $store->template, 'theme' => $store->theme,
                'sections' => array_values(array_filter($store->sections ?? [], fn ($x) => $x['enabled'] ?? true)),
                'settings' => collect($s)->only(['tagline', 'logo', 'whatsapp', 'instagram', 'tiktok', 'facebook', 'address', 'floating_whatsapp', 'seo_description'])->all(),
                'published' => $store->is_published,
            ],
            'selected_ids' => $preview ? $store->setting('product_ids') : null,
            'products' => $products->map(fn ($p) => StoreCheckout::publicProduct($p, $sold[$p->id] ?? 0))->values(),
            'categories' => $products->pluck('category')->filter()->unique()->sort()->values(),
            'payment_methods' => StoreCheckout::paymentMethods($store),
            'cod_fee_percent' => (float) $store->user->cod_fee_percent,
            'origin' => $store->user->pickupAddress()?->region?->city,
            'global_pixels' => \App\Models\TrackingPixel::globalFor($store->user),
            'watermark' => ! \App\Support\Plans::hasFeature($store->user, 'no_watermark'),
        ];
    }

    public function quote(Request $request, string $slug)
    {
        $store = $this->find($slug);
        $q = StoreCheckout::quote($store, $request->only(['items', 'region_id', 'courier', 'payment_method', 'coupon_code', 'phone']));

        return collect($q)->except('weight')->all();
    }

    public function checkout(Request $request, string $slug)
    {
        $store = $this->find($slug);
        $data = $request->validate(StoreCheckout::rules($store), [
            'phone.regex' => 'Nomor WhatsApp tidak valid (contoh: 081234567890).',
            'region_id.required' => 'Pilih Kota / Kecamatan tujuan.',
            'website.prohibited' => 'Pesanan tidak dapat diproses.',
        ]);
        $banned = $store->user->bannedDevices()
            ->where(fn ($q) => $q->where(['type' => 'ip', 'value' => $request->ip()])
                ->orWhere(fn ($qq) => $qq->where('type', 'phone')->where('value', WhatsApp::normalize($data['phone']))))
            ->exists();
        if ($banned) {
            throw ValidationException::withMessages(['phone' => 'Pesanan tidak dapat diproses.']);
        }

        // Signed-in buyer: the order goes to their history. Not signed in: an account can be made right here.
        $buyer = \App\Support\StoreBuyer::resolve($request, $store);
        $token = null;
        if (! $buyer && $request->boolean('create_account')) {
            $acc = $request->validate(['password' => 'required|string|min:6|max:100'], ['password.min' => 'Kata sandi minimal 6 karakter.']);
            if (\App\Models\StoreCustomer::where('store_id', $store->id)->where('phone', WhatsApp::normalize($data['phone']))->exists()) {
                throw ValidationException::withMessages(['phone' => 'Nomor ini sudah punya akun di toko ini. Masuk dulu supaya pesanan tersimpan di akunmu.']);
            }
            $buyer = \App\Support\StoreBuyer::register($store, ['name' => $data['customer_name'], 'phone' => $data['phone'], 'email' => $data['email'] ?? null, 'password' => $acc['password']]);
            $token = \App\Support\StoreBuyer::issue($buyer);
        }

        $order = StoreCheckout::place($store, $data, ['ip_address' => $request->ip()] + ($buyer ? ['store_customer_id' => $buyer->id] : []));

        if ($order->payment_method === 'epayment') {
            $mt = Midtrans::platform();
            if (! $mt) {
                \App\Support\CheckoutService::voidUnpaid($order, 'E-Payment belum dikonfigurasi');
                abort(422, 'Metode E-Payment belum dikonfigurasi.');
            }
            try {
                // The buyer's chosen channel (QRIS / VA) when there is one, else every channel the cart allows.
                $channels = StoreCheckout::cartPayment($store, \App\Models\Product::whereIn('id', array_column($order->items ?? [], 'product_id'))->get())[1];
                $snap = $mt->forOrder($order, $channels, rtrim(config('app.frontend_url'), '/')."/toko/{$store->slug}/checkout?order={$order->code}");
                $order->forceFill(['payment_url' => $snap['redirect_url'], 'payment_ref' => $snap['token'], 'payment_via' => 'platform'])->save();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Midtrans snap {$order->code}: {$e->getMessage()}");
                \App\Support\CheckoutService::voidUnpaid($order, 'Halaman pembayaran Midtrans gagal dibuat');
                abort(422, 'Pembayaran online sedang bermasalah, pesanan belum dibuat. Coba lagi atau pilih metode lain.');
            }
        }

        $capi = [
            'ip' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            'fbp' => is_string($v = $request->input('fbp')) && preg_match('/^fb\.\d\.\d+\.\d+$/', $v) ? $v : null,
            'fbc' => is_string($v = $request->input('fbc')) && preg_match('/^fb\.\d\.\d+\.[A-Za-z0-9_-]+$/', $v) ? $v : null,
            'url' => mb_substr((string) ($request->input('page_url') ?: $request->headers->get('referer')), 0, 1000) ?: null,
        ];
        dispatch(fn () => \App\Support\Meta\ConversionsApi::purchase($order, $capi))->afterResponse();
        \App\Support\OrderQuota::warn($store->user);

        return response()->json(self::successPayload($store, $order) + ($token ? ['buyer_token' => $token, 'buyer' => ['name' => $buyer->name, 'phone' => $buyer->phone]] : []), 201);
    }

    /** After the order: payment info, and where to chat (COD confirmation link, else the store WhatsApp). */
    public static function successPayload(Store $store, $order): array
    {
        $seller = $store->user;
        $codChat = CodConfirm::chatLink($order);
        $wa = $store->setting('whatsapp') ?: $seller->whatsapp;
        $text = "Halo {$store->name}, saya sudah pesan {$order->code} ({$order->productLabel()}) total Rp".number_format((int) $order->total, 0, ',', '.').'.';

        return [
            'cod_confirm_chat' => (bool) $codChat,
            'order' => $order->only(['code', 'customer_name', 'items', 'quantity', 'subtotal', 'discount', 'coupon_code', 'shipping_cost', 'cod_fee', 'total',
                'payment_method', 'courier', 'courier_service', 'shipping_etd']),
            'bank_accounts' => $order->payment_method === 'bank_transfer' ? array_values($seller->bank_accounts ?? []) : [],
            'payment_url' => $order->payment_status === 'paid' ? null : $order->payment_url,
            'snap' => \App\Support\Midtrans\Midtrans::popupFor($order), // popup on the checkout page; payment_url is the fallback
            'whatsapp_url' => $codChat ?? ($wa ? WhatsApp::link($wa, $text) : null),
        ];
    }

    private function find(string $slug, bool $preview = false): Store
    {
        $store = Store::with('user')->where('slug', $slug)->firstOrFail();
        abort_unless($store->is_published || $preview, 404);

        return $store;
    }
}

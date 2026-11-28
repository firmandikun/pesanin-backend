<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\ShopeeReturn;
use App\Support\Shopee\ShopeeClient;
use App\Support\Shopee\ShopeeException;
use App\Support\Shopee\ShopeeSync;
use Illuminate\Http\Request;
use Throwable;

/**
 * Shopee after-sales from Pesanin: answer return / refund requests (accept, offer a partial refund, accept the
 * buyer's offer, dispute), cancel an order because stock ran out, and the seller's private order note.
 */
class ShopeeAfterSalesController extends Controller
{
    private function ret(Request $request, int $id): ShopeeReturn
    {
        $r = ShopeeReturn::where('user_id', $request->user()->id)->with('marketplaceShop')->findOrFail($id);
        abort_if($r->marketplaceShop->is_demo, 422, 'Toko contoh tidak terhubung ke Shopee.');

        return $r;
    }

    private function order(Request $request, int $id): Order
    {
        $o = Order::where('user_id', $request->user()->id)->where('channel', 'shopee')->with('marketplaceShop')->findOrFail($id);
        abort_if(! $o->marketplaceShop || $o->marketplaceShop->is_demo, 422, 'Toko contoh tidak terhubung ke Shopee.');

        return $o;
    }

    private function shopee(callable $fn)
    {
        try {
            return $fn();
        } catch (ShopeeException $e) {
            abort(422, 'Shopee menolak: '.$e->getMessage());
        }
    }

    private function api(ShopeeReturn $r, string $method, string $path, array $data = []): array
    {
        return (new ShopeeClient)->call($r->marketplaceShop, $method, "/api/v2/returns/{$path}", ['return_sn' => $r->return_sn] + $data)['response'] ?? [];
    }

    /** Re-read the return from Shopee and store it. */
    private function refresh(ShopeeReturn $r): array
    {
        $d = $this->api($r, 'GET', 'get_return_detail');
        if ($d) {
            (new ShopeeSync)->upsertReturn($r->marketplaceShop, $d);
        }

        return $d;
    }

    /**
     * Everything needed to answer one request: buyer photos/videos & text, negotiation, solutions, dispute reasons.
     * Shopee's optional blocks vary in shape; anything unexpected is skipped (and logged) instead of failing the page.
     */
    public function show(Request $request, int $id)
    {
        $r = $this->ret($request, $id);
        $err = null;
        try {
            $d = $this->refresh($r);
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Retur {$r->return_sn} detail: ".$e->getMessage());
            $d = [];
            $err = $e instanceof ShopeeException ? 'Shopee menolak: '.$e->getMessage() : 'Rincian terbaru dari Shopee belum bisa diambil, data yang tampil dari sinkron terakhir.';
        }
        $r->refresh();
        $open = in_array($r->status, ShopeeReturn::NEEDS_SELLER, true);
        $list = fn ($v) => is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
        $errors = [];
        $try = function (string $path) use ($r, &$errors) {
            try {
                return $this->api($r, 'GET', $path);
            } catch (Throwable $e) {
                \Illuminate\Support\Facades\Log::info("Retur {$r->return_sn} {$path}: ".$e->getMessage());
                $errors[$path] = $e->getMessage();

                return [];
            }
        };
        $neg = is_array($d['negotiation'] ?? null) ? $d['negotiation'] : [];
        $sol = $open ? $try('get_available_solutions') : [];
        $reasons = $open ? $try('get_return_dispute_reason') : [];
        if ($open && $reasons && ! self::disputeReasons($reasons)) {
            // Unknown shape: keep it in the log so the parser can be taught it.
            \Illuminate\Support\Facades\Log::warning("Retur {$r->return_sn} dispute reasons, bentuk tidak dikenal: ".mb_substr(json_encode($reasons), 0, 2000));
        }

        return [
            'return' => $r,
            'error' => $err,
            'images' => array_values(array_filter(array_map(fn ($x) => is_string($x) ? $x : ($x['url'] ?? $x['image_url'] ?? null), is_array($d['image'] ?? null) ? $d['image'] : []))),
            'videos' => collect($list($d['buyer_videos'] ?? null))->map(fn ($v) => $v['video_url'] ?? null)->filter()->values()->all(),
            'needs_logistics' => (bool) ($d['needs_logistics'] ?? false),
            'negotiation' => $neg ? [
                'status' => $neg['negotiation_status'] ?? null, 'solution' => $neg['latest_solution'] ?? null,
                'offer_amount' => is_numeric($neg['latest_offer_amount'] ?? null) ? (int) round($neg['latest_offer_amount']) : null,
                'offer_by' => is_string($neg['latest_offer_creator'] ?? null) ? $neg['latest_offer_creator'] : null, 'counter_limit' => $neg['counter_offer_limit'] ?? null,
                'max_refund' => is_numeric($neg['max_refundable_amount'] ?? null) ? (int) round($neg['max_refundable_amount']) : null,
            ] : null,
            'solutions' => collect($list($sol['solution'] ?? $sol['solution_list'] ?? null))
                ->map(fn ($x) => ['solution' => $x['name'] ?? $x['solution'] ?? null, 'max_refund' => (int) round((float) ($x['max_refund_amount'] ?? 0))])->filter(fn ($x) => is_string($x['solution']))->values()->all(),
            'dispute_reasons' => self::disputeReasons($reasons),
            'dispute_error' => $open ? ($errors['get_return_dispute_reason'] ?? null) : null,
        ];
    }

    /**
     * Banding reasons out of Shopee's response, whatever its shape: a list of {id, text} objects (any key names),
     * two parallel lists (ids + texts), or an id => text map, at the top level or one level down.
     * @return array<int, array{id: int, text: string}>
     */
    public static function disputeReasons(mixed $res): array
    {
        if (! is_array($res) || ! $res) {
            return [];
        }
        $fromObjects = function (array $list) {
            return collect($list)->filter(fn ($v) => is_array($v))->map(function ($x) {
                $id = collect($x)->first(fn ($v, $k) => is_numeric($v) && preg_match('/id|reason/i', (string) $k));
                $text = collect($x)->first(fn ($v, $k) => is_string($v) && ! is_numeric($v) && trim($v) !== '');

                return ['id' => (int) $id, 'text' => trim((string) $text)];
            })->filter(fn ($x) => $x['id'] && $x['text'] !== '')->values()->all();
        };
        $candidates = [$res, ...array_values(array_filter($res, 'is_array'))];
        foreach ($candidates as $c) {
            if (array_is_list($c) && $c && is_array($c[0] ?? null) && ($out = $fromObjects($c))) {
                return $out;
            }
            // Parallel lists: one of ids, one of texts.
            $lists = array_values(array_filter($c, fn ($v) => is_array($v) && array_is_list($v) && $v));
            $ids = collect($lists)->first(fn ($l) => collect($l)->every(fn ($v) => is_numeric($v)));
            $texts = collect($lists)->first(fn ($l) => collect($l)->every(fn ($v) => is_string($v) && ! is_numeric($v)));
            if ($ids && $texts && count($ids) === count($texts)) {
                return collect($ids)->map(fn ($id, $i) => ['id' => (int) $id, 'text' => trim($texts[$i])])->values()->all();
            }
            // id => text map.
            if (! array_is_list($c) && collect($c)->every(fn ($v, $k) => is_numeric($k) && is_string($v))) {
                return collect($c)->map(fn ($t, $id) => ['id' => (int) $id, 'text' => trim($t)])->values()->all();
            }
        }

        return [];
    }

    /** action: accept (refund in full / accept the return), offer, accept_offer, dispute. */
    public function act(Request $request, int $id)
    {
        $r = $this->ret($request, $id);
        $d = $request->validate([
            'action' => 'required|in:accept,offer,accept_offer,dispute,cancel_dispute',
            'solution' => 'required_if:action,offer|nullable|string|max:40',
            'amount' => 'required_if:action,offer|nullable|integer|min:0',
            'reason_id' => 'required_if:action,dispute|nullable|integer',
            'text' => 'required_if:action,dispute|nullable|string|min:10|max:1000',
            'email' => 'required_if:action,dispute,cancel_dispute|nullable|email',
        ]);
        $this->shopee(fn () => match ($d['action']) {
            'accept' => $this->api($r, 'POST', 'confirm'),
            'offer' => $this->api($r, 'POST', 'offer', ['proposed_solution' => $d['solution'], 'proposed_adjusted_refund_amount' => (float) $d['amount']]),
            'accept_offer' => $this->api($r, 'POST', 'accept_offer'),
            'dispute' => $this->api($r, 'POST', 'dispute', ['email' => $d['email'], 'dispute_reason' => (int) $d['reason_id'], 'dispute_text_reason' => $d['text']]),
            'cancel_dispute' => (new ShopeeClient)->returnCancelDispute($r->marketplaceShop, $r->return_sn, $d['email']),
        });
        try {
            $this->refresh($r);
        } catch (Throwable) {
            // the next sync picks up the new status
        }
        ActivityLog::record($request->user(), 'order.shopee_return', match ($d['action']) {
            'accept' => 'Menyetujui', 'offer' => 'Menawarkan solusi untuk', 'accept_offer' => 'Menerima tawaran pembeli untuk',
            'cancel_dispute' => 'Membatalkan sengketa', default => 'Mengajukan sengketa',
        }." pengembalian Shopee {$r->return_sn}");

        return ['return' => $r->fresh(), 'message' => match ($d['action']) {
            'accept' => 'Pengembalian disetujui di Shopee.', 'offer' => 'Tawaran dikirim ke pembeli.',
            'accept_offer' => 'Tawaran pembeli diterima.', 'cancel_dispute' => 'Sengketa dibatalkan.', default => 'Sengketa diajukan ke Shopee.',
        }];
    }

    /** Bukti sengketa: what the seller already sent to Shopee, and whether a seller-arranged return needs shipping proof. */
    public function proof(Request $request, int $id)
    {
        $r = $this->ret($request, $id);
        $api = new ShopeeClient;
        $p = $this->shopee(fn () => $api->returnQueryProof($r->marketplaceShop, $r->return_sn));
        try {
            $carrier = $api->returnShippingCarrier($r->marketplaceShop, $r->return_sn);
        } catch (ShopeeException) {
            $carrier = []; // not a seller-arranged return
        }
        $media = fn ($list) => collect(is_array($list) ? $list : [])->filter(fn ($x) => is_array($x) && ! empty($x['url']))
            ->map(fn ($x) => ['url' => $x['url'], 'thumbnail' => $x['thumbnail'] ?? $x['url']])->values()->all();

        return [
            'images' => $media($p['image'] ?? null), 'videos' => $media($p['video'] ?? null), 'description' => $p['description'] ?? null,
            'shipping' => $carrier ? [
                'mandatory' => (bool) ($carrier['is_shipping_proof_mandatory'] ?? false),
                'uploaded' => (bool) ($carrier['has_uploaded_seller_arrange_proof'] ?? false),
                'tracking_required' => (bool) ($carrier['shipping_proof_template'][0]['is_tracking_number_required'] ?? false),
                'image_required' => (bool) ($carrier['shipping_proof_template'][0]['is_shipping_image_file_mandatory'] ?? false),
                'carriers' => collect($carrier['reverse_logistics_carrier_list'] ?? [])->map(fn ($c) => ['id' => (int) $c['reverse_logistics_carrier_id'], 'name' => (string) ($c['reverse_logistics_carrier_name'] ?? '')])->values()->all(),
            ] : null,
        ];
    }

    /** Send photo proof (e.g. stills from the packing video) and a description for the dispute. Shopee takes photos only. */
    public function uploadProof(Request $request, int $id)
    {
        $r = $this->ret($request, $id);
        $d = $request->validate([
            'photos' => 'required|array|min:1|max:9',
            'photos.*' => 'file|mimes:jpg,jpeg,png|max:10240',
            'description' => 'nullable|string|max:1000',
        ]);
        $api = new ShopeeClient;
        $photos = $this->shopee(fn () => array_map(
            fn ($f) => $api->returnConvertImage($r->marketplaceShop, $r->return_sn, $f->get(), $f->getClientOriginalName() ?: 'bukti.jpg'),
            $d['photos'],
        ));
        $this->shopee(fn () => $api->returnUploadProof($r->marketplaceShop, $r->return_sn, $photos, $d['description'] ?? null));
        ActivityLog::record($request->user(), 'order.shopee_return', 'Mengirim '.count($photos)." foto bukti sengketa Shopee {$r->return_sn}");

        return ['message' => count($photos).' foto bukti terkirim ke Shopee.', 'photos' => $photos];
    }

    /** Seller-arranged return shipping proof: courier, resi and up to 3 photos. */
    public function uploadShippingProof(Request $request, int $id)
    {
        $r = $this->ret($request, $id);
        $d = $request->validate([
            'carrier_id' => 'required|integer',
            'carrier_name' => 'nullable|string|max:100',
            'tracking_number' => 'nullable|string|max:100',
            'photos' => 'nullable|array|max:3',
            'photos.*' => 'file|mimes:jpg,jpeg,png|max:10240',
            'remarks' => 'nullable|string|max:500',
        ]);
        $api = new ShopeeClient;
        $ids = $this->shopee(fn () => array_map(fn ($f) => $api->uploadImage($f->get(), $f->getClientOriginalName() ?: 'bukti.jpg'), $d['photos'] ?? []));
        $this->shopee(fn () => $api->returnUploadShippingProof($r->marketplaceShop, $r->return_sn, (int) $d['carrier_id'], $d['carrier_name'] ?? null, $d['tracking_number'] ?? null, $ids, $d['remarks'] ?? null));
        ActivityLog::record($request->user(), 'order.shopee_return', "Mengirim bukti pengiriman retur Shopee {$r->return_sn}");

        return ['message' => 'Bukti pengiriman retur terkirim ke Shopee.'];
    }

    /** Rincian Pesanan (like Seller Centre): order, income breakdown, history and any return request. */
    public function detail(Request $request, int $id)
    {
        $o = Order::where('user_id', $request->user()->id)->where('channel', 'shopee')->with('marketplaceShop:id,shop_name,shop_id,is_demo')->findOrFail($id);
        // Income is an estimate until the order completes: refresh it from Shopee when looking at it.
        if ($o->marketplaceShop && ! $o->marketplaceShop->is_demo && ! $o->escrow_final && ! in_array($o->external_status, ['UNPAID', 'CANCELLED'], true)) {
            try {
                (new ShopeeSync)->fees(\App\Models\MarketplaceShop::find($o->marketplace_shop_id), $o);
                $o->refresh()->load('marketplaceShop:id,shop_name,shop_id,is_demo');
            } catch (Throwable) {
                // keep what is stored
            }
        }
        $o = \App\Support\OrderQuota::mask($o, $request->user());
        $history = collect([
            ['Pesanan Baru', 'Pesanan dibuat oleh pembeli.', $o->created_at],
            ['Pembayaran Dikonfirmasi', null, $o->paid_at],
            ['Pesanan Dikirim', $o->tracking_number ? "Diserahkan ke kurir, resi {$o->tracking_number}." : null, $o->shipped_at],
            [$o->external_status === 'CANCELLED' ? 'Pesanan Dibatalkan' : 'Pesanan Selesai', $o->external_status === 'CANCELLED' ? null : 'Pembeli menerima pesanan.', $o->completed_at],
        ])->filter(fn ($h) => $h[2])->map(fn ($h) => ['title' => $h[0], 'desc' => $h[1], 'at' => $h[2]->toIso8601String()])->reverse()->values();

        return [
            'order' => $o,
            // A cancelled order earns nothing: the income Shopee estimated before the cancel no longer applies.
            'cancelled' => $cancelled = $o->external_status === 'CANCELLED',
            'ads' => $ads = $cancelled ? null : $this->adCost($o),
            'cogs' => $cogs = $this->cogs($o),
            // Laba bersih: penghasilan dari Shopee − HPP − biaya iklan per konversi.
            'profit' => ! $cancelled && $o->escrow_amount !== null && $cogs['total'] !== null ? (int) $o->escrow_amount - $cogs['total'] - ($ads['per_conversion'] ?? 0) : null,
            'history' => $history,
            // Cek isi paket (Scan Out): who packed it, when, and the photo (proof for "barang kurang / salah kirim" disputes).
            'packing' => $o->packed_at ? ['at' => $o->packed_at->toIso8601String(), 'by' => $o->packed_by, 'photo' => \App\Support\Packing::photoUrl($o->packing_photo),
                'complete' => collect($o->packing_check ?? [])->every(fn ($c) => ($c['packed'] ?? 0) >= ($c['qty'] ?? 0))] : null,
            'return' => ShopeeReturn::where('marketplace_shop_id', $o->marketplace_shop_id)->where('order_sn', $o->external_order_sn)->latest('id')->first(['id', 'return_sn', 'status', 'refund_amount', 'reason', 'text_reason', 'due_at', 'requested_at', 'tracking_number']),
        ];
    }

    /**
     * Biaya per Konversi of the ads promoting this order's products, exactly as the ads page / Seller Centre show it
     * (ad spend ÷ ad conversions) for the order's day, and the same figure the profit report deducts per order.
     */
    private function adCost(Order $o): ?array
    {
        $day = $o->created_at->copy()->timezone(\App\Support\Dates::TZ);
        $map = \App\Support\Analytics::adConversionMap((int) $o->marketplace_shop_id, $day->copy()->startOfDay(), $day->copy()->endOfDay());
        $seen = [];
        $lines = collect($o->items ?? [])->map(function ($i) use ($map, &$seen) {
            $id = (int) ($i['item_id'] ?? 0);
            if (! isset($map[$id]) || isset($seen[$id])) {
                return null;
            }
            $seen[$id] = true;
            $a = $map[$id];

            return ['item_id' => $id, 'name' => $i['name'] ?? '', 'campaign' => $a['campaign'], 'expense' => $a['expense'], 'conversions' => $a['conversions'],
                'per_conversion' => $a['conversions'] > 0 ? (int) round($a['cost_per_conversion']) : null];
        })->filter()->values();
        if ($lines->isEmpty()) {
            return null;
        }
        $total = (int) $lines->sum(fn ($l) => $l['per_conversion'] ?? 0);

        return ['date' => $day->toDateString(), 'lines' => $lines->all(), 'per_conversion' => $total,
            'net_after_ads' => $o->escrow_amount !== null ? (int) $o->escrow_amount - $total : null];
    }

    /** HPP of what this order sold: the listing's HPP (variation, else product), else the linked Pesanin product's. */
    private function cogs(Order $o): array
    {
        $listings = \App\Models\MarketplaceListing::where('marketplace_shop_id', $o->marketplace_shop_id)
            ->whereIn('item_id', collect($o->items ?? [])->pluck('item_id')->filter()->all() ?: [0])->with('product:id,cost_price')->get();
        $lines = collect($o->items ?? [])->map(function ($i) use ($listings) {
            $l = $listings->first(fn ($x) => (int) $x->item_id === (int) ($i['item_id'] ?? 0) && (int) $x->model_id === (int) ($i['model_id'] ?? 0))
                ?? $listings->first(fn ($x) => (int) $x->item_id === (int) ($i['item_id'] ?? 0) && (int) $x->model_id === 0);
            $hpp = $l ? ((int) $l->cost_price ?: (int) $l->product?->cost_price) : 0;
            if (! $hpp && ! empty($i['product_id'])) {
                $hpp = (int) \App\Models\Product::whereKey($i['product_id'])->value('cost_price');
            }
            $qty = (int) ($i['qty'] ?? 1);

            return ['name' => $i['name'] ?? '', 'variant' => $i['variant'] ?? null, 'qty' => $qty, 'hpp' => $hpp ?: null, 'total' => $hpp ? $hpp * $qty : null];
        })->values();
        $missing = $lines->whereNull('hpp')->count();

        return ['lines' => $lines->all(), 'missing' => $missing, 'total' => $missing ? null : (int) $lines->sum('total'),
            'partial' => (int) $lines->sum('total')];
    }

    /** Cancel an unshipped order because the stock ran out (Shopee asks which products are out of stock). */
    public function cancel(Request $request, int $id)
    {
        $o = $this->order($request, $id);
        abort_unless(in_array($o->external_status, ['UNPAID', 'READY_TO_SHIP', 'PROCESSED'], true), 422, 'Pesanan ini sudah tidak bisa dibatalkan penjual.');
        $d = $request->validate(['items' => 'required|array|min:1', 'items.*.item_id' => 'required|integer', 'items.*.model_id' => 'required|integer']);
        $this->shopee(fn () => (new ShopeeClient)->call($o->marketplaceShop, 'POST', '/api/v2/order/cancel_order', [
            'order_sn' => $o->external_order_sn, 'cancel_reason' => 'OUT_OF_STOCK',
            'item_list' => collect($d['items'])->map(fn ($i) => ['item_id' => (int) $i['item_id'], 'model_id' => (int) $i['model_id']])->values()->all(),
        ]));
        $o->update(['external_status' => 'CANCELLED', 'status' => 'cancelled']);
        try {
            (new ShopeeSync)->order($o->marketplaceShop, $o->external_order_sn);
        } catch (Throwable) {
            // keep the optimistic status; the next sync reconciles
        }
        ActivityLog::record($request->user(), 'order.shopee_cancel', "Membatalkan pesanan Shopee {$o->external_order_sn} (stok habis)");

        return ['order' => $o->fresh(['marketplaceShop']), 'message' => "Pesanan {$o->external_order_sn} dibatalkan (stok habis). Penalti keterlambatan/pembatalan bisa berlaku dari Shopee."];
    }

    public function note(Request $request, int $id)
    {
        $o = $this->order($request, $id);
        $d = $request->validate(['note' => 'nullable|string|max:500']);
        $note = trim((string) ($d['note'] ?? ''));
        $this->shopee(fn () => (new ShopeeClient)->call($o->marketplaceShop, 'POST', '/api/v2/order/set_note', ['order_sn' => $o->external_order_sn, 'note' => $note]));
        $o->forceFill(['seller_note' => $note ?: null])->save();

        return ['seller_note' => $o->seller_note];
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Support\CheckoutService;
use App\Support\WhatsApp;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    private const SORTABLE = ['created_at', 'total', 'customer_name', 'city', 'status', 'payment_status'];

    /** Extra sorts for the Pesanan Shopee list (first item of the order): SKU, product name, quantity, courier. */
    private const SORT_EXPR = ['sku' => '$[0].sku', 'product' => '$[0].name'];

    /** Pengiriman Kilat follow the same sort as the orders (no quantity column: newest first). */
    private static function sortBookings($q, string $sort, string $dir): void
    {
        if (isset(self::SORT_EXPR[$sort])) {
            $path = self::SORT_EXPR[$sort];
            $expr = $q->getConnection()->getDriverName() === 'mysql'
                ? "LOWER(JSON_UNQUOTE(JSON_EXTRACT(items, '{$path}')))"
                : "LOWER(json_extract(items, '{$path}'))";
            $q->orderByRaw("({$expr} IS NULL OR {$expr} = '') asc")->orderByRaw("{$expr} {$dir}");
        } elseif ($sort === 'courier') {
            $q->orderBy('shipping_carrier', $dir);
        } elseif ($sort === 'created_at' || $sort === '') {
            $q->orderBy('booked_at', $dir);
        }
        $q->orderByDesc('booked_at')->orderByDesc('id');
    }

    private static function applySort($q, string $sort, string $dir): void
    {
        if (isset(self::SORT_EXPR[$sort])) {
            $path = self::SORT_EXPR[$sort];
            $expr = $q->getConnection()->getDriverName() === 'mysql'
                ? "LOWER(JSON_UNQUOTE(JSON_EXTRACT(items, '{$path}')))"
                : "LOWER(json_extract(items, '{$path}'))";
            // Orders without that value go last whichever direction.
            $q->orderByRaw("({$expr} IS NULL OR {$expr} = '') asc")->orderByRaw("{$expr} {$dir}");
        } elseif ($sort === 'courier') {
            $q->orderByRaw("COALESCE(NULLIF(courier_service, ''), courier) {$dir}");
        } elseif ($sort === 'quantity') {
            $q->orderBy('quantity', $dir);
        } else {
            $q->orderBy(in_array($sort, self::SORTABLE, true) ? $sort : 'created_at', $dir);

            return;
        }
        $q->orderBy('created_at', 'desc')->orderBy('id', 'desc');
    }

    private const STATUSES = ['pending', 'processing', 'completed', 'cancelled', 'refunded'];

    public function index(Request $request)
    {
        $query = $this->filtered($request);

        $stats = (clone $query)->toBase()->selectRaw("
            COUNT(*) as total_orders,
            COALESCE(SUM(payment_status = 'paid'), 0) as total_paid,
            COALESCE(SUM(payment_status = 'unpaid'), 0) as unpaid_orders,
            COALESCE(SUM(status = 'refunded'), 0) as refunded_orders,
            COALESCE(SUM(shipping_status = 'delivered'), 0) as delivered_orders,
            COALESCE(SUM(shipping_status IN ('picked_up', 'in_transit', 'delivered')), 0) as shipped_orders,
            COALESCE(SUM(quantity), 0) as ordered_items,
            COALESCE(SUM(total), 0) as gross_revenue
        ")->first();
        $stats = array_map('intval', (array) $stats);
        $stats['paid_ratio'] = $stats['total_orders'] ? round($stats['total_paid'] / $stats['total_orders'] * 100, 1) : 0;

        $orders = $query->with(['product:id,name,type', 'marketplaceShop:id,shop_name,is_demo', 'csStaff:id,name,phone'])
            ->tap(fn ($q) => self::applySort($q, (string) $request->query('sort'), $request->query('dir') === 'asc' ? 'asc' : 'desc'))
            ->paginate(min(1000, max(1, $request->integer('per_page', 10))));
        // Orders over the monthly plan quota: buyer details stay locked until the seller upgrades.
        // COD risk before masking (it reads the phone; only the score is added).
        \App\Support\CodRisk::attach($orders->getCollection(), $request->user()->id);
        $orders->getCollection()->each(fn (Order $o) => \App\Support\OrderQuota::mask($o, $request->user()));
        if ($request->query('channel') === 'shopee') {
            \App\Support\Shopee\ShopeeSync::withListingSkus($orders->getCollection());
        }

        $extra = [];
        if ($request->query('channel') === 'shopee') {
            // "Data Shopee diperbarui X lalu" / "tertahan" on the Pesanan Shopee page (cached 15 s, shared by everyone).
            $extra['shopee_sync'] = \App\Support\Shopee\PushQueueHealth::snapshot();
        }
        if ($request->query('channel') === 'shopee' && $request->boolean('facets')) {
            // Pengembalian/Pembatalan badge, as Seller Centre counts it: requests waiting for the seller.
            $shopFilter = fn ($b) => $b->when($request->query('marketplace_shop_id'), fn ($x, $id) => $x->where('marketplace_shop_id', $id));
            $extra['attention'] = [
                'returns' => $shopFilter(\App\Models\ShopeeReturn::where('user_id', $request->user()->id)->whereIn('status', \App\Models\ShopeeReturn::NEEDS_SELLER))->count(),
                'cancel_requests' => $shopFilter($request->user()->orders()->where('channel', 'shopee')->where('external_status', 'IN_CANCEL'))->count(),
            ];
            // Jasa Kirim choices for the Shopee page filter.
            // DISTINCT over every order of the seller (~1.7 s at 70k orders) on each page load; the list rarely changes.
            $shopId = (int) $request->query('marketplace_shop_id');
            $extra['couriers'] = \Illuminate\Support\Facades\Cache::remember("shopee:couriers:{$request->user()->id}:{$shopId}", 600, fn () => $request->user()->orders()->where('channel', 'shopee')
                ->when($shopId, fn ($b, $id) => $b->where('marketplace_shop_id', $id))
                ->selectRaw("COALESCE(NULLIF(courier_service, ''), courier) as c")->distinct()->pluck('c')->filter()->sort()->values()->all());
        }

        return ['orders' => $orders, 'stats' => $stats, 'bookings' => $this->bookings($request)] + $extra;
    }

    /**
     * Shopee "Pengiriman Kilat" reservations for the Perlu dikirim / Siap diserahkan tabs. They are listed beside
     * the orders (Seller Centre counts them in "Perlu Dikirim") but never mixed into order stats or revenue.
     */
    private function bookings(Request $request): array
    {
        $map = ['to_ship' => ['READY_TO_SHIP'], 'processed' => ['PROCESSED'], 'perlu_kirim' => ['READY_TO_SHIP', 'PROCESSED'], 'shipping' => ['SHIPPED'], '' => null];
        $state = (string) $request->query('shopee_state', '');
        if ($request->query('channel') !== 'shopee' || ! array_key_exists($state, $map) || $request->query('kind') === 'order') {
            return ['total' => 0, 'data' => []];
        }
        $q = \App\Models\ShopeeBooking::where('user_id', $request->user()->id)->when($map[$state], fn ($b, $st) => $b->whereIn('booking_status', $st))
            ->when($request->query('shopee_courier'), fn ($b, $c) => $b->where('shipping_carrier', $c))
            ->when($request->query('marketplace_shop_id'), fn ($b, $id) => $b->where('marketplace_shop_id', $id))
            // Status Label: sudah / belum dicetak, same as the orders list (awb_printed_at is set when the label is printed).
            ->when(in_array($request->query('printed'), ['yes', 'no'], true), fn ($b) => $request->query('printed') === 'yes' ? $b->whereNotNull('awb_printed_at') : $b->whereNull('awb_printed_at'))
            ->when($request->query('search'), function ($b, $s) use ($request) {
                $likeLower = '%'.mb_strtolower((string) $s).'%';
                $by = (string) $request->query('search_by', '');
                $b->where(function ($w) use ($s, $likeLower, $by) {
                    if ($by === 'product') {
                        $w->whereRaw('LOWER(CAST(items AS CHAR)) LIKE ?', [$likeLower]);
                    } elseif ($by === 'resi') {
                        $w->where('tracking_number', 'like', "%{$s}%");
                    } elseif ($by === 'sn') {
                        $w->where('booking_sn', 'like', "%{$s}%")
                            ->orWhere('order_sn', 'like', "%{$s}%")
                            ->orWhere('tracking_number', 'like', "%{$s}%");
                    } elseif ($by === 'buyer') {
                        $w->where('booking_sn', 'like', "%{$s}%")->orWhere('order_sn', 'like', "%{$s}%");
                    } else {
                        $w->where('booking_sn', 'like', "%{$s}%")
                            ->orWhere('order_sn', 'like', "%{$s}%")
                            ->orWhere('tracking_number', 'like', "%{$s}%")
                            ->orWhereRaw('LOWER(CAST(items AS CHAR)) LIKE ?', [$likeLower]);
                    }
                });
            });
        $total = (clone $q)->count();

        return ['total' => $total, 'data' => $request->integer('page', 1) > 1 ? [] : $q->with('marketplaceShop:id,shop_name')->tap(fn ($b) => self::sortBookings($b, (string) $request->query('sort'), $request->query('dir') === 'asc' ? 'asc' : 'desc'))->limit(200)->get()];
    }

    public function show(Request $request, Order $order)
    {
        $this->authorizeOwner($request, $order);

        \App\Support\CodRisk::attach(collect([$order]), $request->user()->id);

        return \App\Support\OrderQuota::mask($order->load('product'), $request->user());
    }

    /** "Cek resi": courier checkpoints for one order (Shopee, BinderByte or Pesanin's own history). */
    public function tracking(Request $request, Order $order)
    {
        $this->authorizeOwner($request, $order);

        return \App\Support\Tracking::for($order->load('marketplaceShop'));
    }

    /** "Input Order": the seller fills the same checkout form on behalf of a buyer. */
    public function store(Request $request)
    {
        $request->validate(['product_id' => ['required', Rule::exists('products', 'id')->where('user_id', $request->user()->id)]]);
        $product = $request->user()->products()->with('user')->findOrFail($request->input('product_id'));
        $data = $request->validate(CheckoutService::rules($product), CheckoutService::messages());

        $order = CheckoutService::place($product, $data, ['source' => 'manual', 'utm_source' => $data['utm_source'] ?? 'manual']);
        ActivityLog::record($request->user(), 'order.create', "Input order manual {$order->code}");
        \App\Support\OrderQuota::warn($request->user());

        return response()->json($order, 201);
    }

    public function update(Request $request, Order $order)
    {
        $this->authorizeOwner($request, $order);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'payment_status' => 'sometimes|in:unpaid,paid',
            'shipping_status' => 'sometimes|in:not_shipped,picked_up,in_transit,delivered,returned',
            'tracking_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'tags' => 'nullable|array',
            'customer_name' => 'sometimes|string|max:120',
            'phone' => 'sometimes|string|max:30',
            'address' => 'nullable|string',
        ]);
        $this->applyTransition($order, $data);
        ActivityLog::record($request->user(), 'order.update', "Mengubah pesanan {$order->code}");

        return $order->load('product');
    }

    public function bulkUpdate(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'payment_status' => 'nullable|in:unpaid,paid',
            'action' => 'nullable|in:archive,unarchive,delete',
        ]);
        $orders = $request->user()->orders()->whereIn('id', $data['ids'])->get();

        foreach ($orders as $order) {
            match ($data['action'] ?? null) {
                'archive' => $order->update(['archived_at' => now()]),
                'unarchive' => $order->update(['archived_at' => null]),
                'delete' => $order->delete(),
                default => $this->applyTransition($order, array_filter(['status' => $data['status'] ?? null, 'payment_status' => $data['payment_status'] ?? null])),
            };
        }
        ActivityLog::record($request->user(), 'order.bulk', "Bulk update {$orders->count()} pesanan");

        return ['updated' => $orders->count()];
    }

    /** Digital product: (re)send the access link to the buyer now. */
    public function digitalSend(Request $request, Order $order)
    {
        $this->authorizeOwner($request, $order);
        $order->load('product', 'user');
        abort_unless($order->product?->type === 'digital', 422, 'Pesanan ini bukan produk digital.');
        abort_unless($order->payment_status === 'paid', 422, 'Pesanan belum dibayar.');
        $r = \App\Support\OrderAutomation::deliver($order);
        ActivityLog::record($request->user(), 'order.digital', "Kirim produk digital {$order->code}");

        return $r + ['order' => $order->fresh()];
    }

    public function destroy(Request $request, Order $order)
    {
        $this->authorizeOwner($request, $order);
        $order->delete();
        ActivityLog::record($request->user(), 'order.delete', "Menghapus pesanan {$order->code}");

        return response()->noContent();
    }

    /** Build a wa.me link from a follow-up template and count the follow-up. */
    public function followup(Request $request, Order $order)
    {
        $this->authorizeOwner($request, $order);
        $data = $request->validate(['event' => 'required|string', 'message' => 'nullable|string|max:4096', 'manual' => 'nullable|boolean']);
        abort_if(\App\Support\OrderQuota::locked($order, $request->user()), 402, 'Data pembeli pesanan ini terkunci karena kuota pesanan bulan ini habis. Upgrade paket untuk membukanya.');
        $template = $request->user()->followupTemplates()->where('event', $data['event'])->firstOrFail();
        $order->load('product', 'user');
        // The CS may edit the text in the queue before sending.
        $message = trim((string) ($data['message'] ?? '')) ?: WhatsApp::fill($template->message, $order);
        // Free through the official API when the buyer's 24-hour window is open; otherwise a wa.me link (also free).
        $sent = \App\Support\FollowUp::send($request->user(), $order, $message, ! ($data['manual'] ?? false));
        $order->increment('followup_count');
        // The CS reached out to the buyer: counts as "sudah dihubungi" for Kinerja CS.
        if (! $order->cs_contacted_at) {
            $order->forceFill(['cs_contacted_at' => now()])->save();
        }

        return $sent;
    }

    /** "Antrean follow up": orders still waiting for a WhatsApp message, with the message ready to send. */
    public function followupQueue(Request $request)
    {
        return ['orders' => \App\Support\FollowUp::queue($request->user()), 'window_hours' => \App\Support\FollowUp::WINDOW_HOURS];
    }

    /** Change an order's CS penanggung jawab, or mark it contacted / not contacted. */
    public function assignCs(Request $request, Order $order)
    {
        $this->authorizeOwner($request, $order);
        $data = $request->validate(['cs_staff_id' => 'sometimes|nullable|integer', 'contacted' => 'sometimes|boolean']);
        if (array_key_exists('cs_staff_id', $data)) {
            abort_if($data['cs_staff_id'] && ! \App\Models\CsStaff::where('user_id', $request->user()->id)->whereKey($data['cs_staff_id'])->exists(), 422, 'CS tidak ditemukan.');
            $order->cs_staff_id = $data['cs_staff_id'];
        }
        if (array_key_exists('contacted', $data)) {
            $order->cs_contacted_at = $data['contacted'] ? ($order->cs_contacted_at ?? now()) : null;
        }
        $order->save();
        ActivityLog::record($request->user(), 'order.cs', "Mengubah CS pesanan {$order->code}");

        return $order->load('csStaff:id,name,phone');
    }

    /** Konfirmasi COD by hand: CS confirmed by phone/chat, or the buyer cancelled. */
    public function codConfirm(Request $request, Order $order)
    {
        $this->authorizeOwner($request, $order);
        $d = $request->validate(['status' => 'required|in:confirmed,declined']);
        abort_unless($order->payment_method === 'cod', 422, 'Bukan pesanan COD.');
        \App\Support\CodConfirm::set($order, $d['status']);
        ActivityLog::record($request->user(), 'order.cod_confirm', "Konfirmasi COD {$order->code}: {$d['status']}");

        return $order->only(['id', 'cod_confirm_status', 'cod_confirmed_at']);
    }

    /** Kinerja CS: orders, contacted, paid and closing rate per CS for a period (default: this month). */
    public function csSummary(Request $request)
    {
        [$from, $to] = \App\Support\Dates::range($request->query('from') ?: now('Asia/Jakarta')->startOfMonth()->toDateString(), $request->query('to') ?: now('Asia/Jakarta')->toDateString());

        return ['rows' => \App\Support\CsAssign::summary($request->user(), $from, $to)];
    }

    public function export(Request $request)
    {
        $orders = $this->filtered($request)->with('product:id,name')->latest()->get()->each(fn (Order $o) => \App\Support\OrderQuota::mask($o, $request->user()));
        $cols = ['code', 'created_at', 'customer_name', 'phone', 'address', 'district', 'city', 'province', 'product', 'variant', 'quantity',
            'subtotal', 'shipping_cost', 'cod_fee', 'total', 'payment_method', 'payment_status', 'status', 'courier', 'shipping_status', 'tracking_number', 'utm_source'];

        return response()->streamDownload(function () use ($orders, $cols) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $cols);
            foreach ($orders as $o) {
                fputcsv($out, array_map(fn ($c) => $c === 'product' ? $o->productLabel() : (string) $o->{$c}, $cols));
            }
            fclose($out);
        }, 'orders-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** Status side effects: paid → processing, completed timestamp, restock on cancel/refund. */
    private function applyTransition(Order $order, array $data): void
    {
        if (($data['payment_status'] ?? null) === 'paid' && $order->payment_status !== 'paid') {
            $data['paid_at'] = now();
            if ($order->status === 'pending' && ! isset($data['status'])) {
                $data['status'] = 'processing';
            }
        }
        if (($data['status'] ?? null) === 'completed' && ! $order->completed_at) {
            $data['completed_at'] = now();
        }
        if (in_array($data['status'] ?? null, ['cancelled', 'refunded']) && ! in_array($order->status, ['cancelled', 'refunded'])) {
            $this->restock($order);
        }
        $order->update($data);
    }

    private function restock(Order $order): void
    {
        $product = $order->product;
        if (! $product?->track_stock) {
            return;
        }
        $variants = $product->variants ?? [];
        foreach ($variants as &$v) {
            if (($v['name'] ?? null) === $order->variant && isset($v['stock'])) {
                $v['stock'] += $order->quantity;
                $product->update(['variants' => $variants]);

                return;
            }
        }
        $product->increment('stock', $order->quantity);
    }

    /**
     * The Shopee order tabs (Perlu Dikirim / Perlu diproses / Telah diproses / Dikirim / …) as a query filter.
     * Shared by the orders page and the dashboard cards so their counts always match.
     */
    /** Instant couriers (SPX / GoSend / GrabExpress Instant, Prioritas too): listed and printed under the Instan tab only. */
    public static function instant(Builder $q, bool $is = true): Builder
    {
        return $is
            ? $q->where(fn ($w) => $w->where('courier', 'like', '%instant%')->orWhere('courier_service', 'like', '%instant%'))
            : $q->where(fn ($w) => $w->where(fn ($c) => $c->whereNull('courier')->orWhere('courier', 'not like', '%instant%'))
                ->where(fn ($c) => $c->whereNull('courier_service')->orWhere('courier_service', 'not like', '%instant%')));
    }

    public static function applyShopeeState(Builder $q, string $state, bool $doneAll = false): Builder
    {
        $notInstant = fn ($w) => self::instant($w, false);
        // Like Seller Centre, a buyer's pending cancel request (IN_CANCEL) stays in "Perlu Dikirim" until the seller answers:
        // under "Siap diserahkan" once a resi exists, otherwise under "Perlu dikirim".
        $inCancel = fn ($w, bool $arranged) => $w->where('external_status', 'IN_CANCEL')
            ->where(fn ($t) => $arranged ? $t->whereNotNull('tracking_number')->where('tracking_number', '!=', '') : $t->whereNull('tracking_number')->orWhere('tracking_number', ''));
        match ($state) {
            // Advance Fulfilment orders are shipped by Shopee, not the seller, so they live in their own tab and
            // are excluded from the "Perlu Dikirim" states below.
            'advance' => $q->where('shopee_auto_ship', true)->whereIn('external_status', ['PENDING', 'READY_TO_SHIP', 'PROCESSED', 'RETRY_SHIP']),
            // "Tertunda": paid orders Shopee is still reviewing; they cannot be arranged until Shopee releases them.
            // Instant parcels are kept out of the Perlu Dikirim states (own tab, printed separately).
            'pending' => $q->where('shopee_auto_ship', false)->where('external_status', 'PENDING')->where($notInstant),
            'to_ship' => $q->where('shopee_auto_ship', false)->where(fn ($w) => $w->where('external_status', 'READY_TO_SHIP')->orWhere(fn ($x) => $inCancel($x, false)))->where($notInstant),
            // Seller Centre's "Perlu Dikirim" tab: both of the above.
            'perlu_kirim' => $q->where('shopee_auto_ship', false)->whereIn('external_status', ['PENDING', 'READY_TO_SHIP', 'PROCESSED', 'RETRY_SHIP', 'IN_CANCEL'])->where($notInstant),
            // "Instan": parcels still to send with an instant courier (SPX / GoSend / GrabExpress Instant, Prioritas too).
            // Their deadline is hours, not days, so they get their own tab (and are left out of "Perlu Dikirim").
            'instan' => self::instant($q->where('shopee_auto_ship', false)->whereIn('external_status', ['READY_TO_SHIP', 'PROCESSED', 'RETRY_SHIP', 'IN_CANCEL'])),
            // Already arranged; a failed pickup (RETRY_SHIP) waits for the courier to come back.
            'processed' => $q->where('shopee_auto_ship', false)->where(fn ($w) => $w->whereIn('external_status', ['PROCESSED', 'RETRY_SHIP'])->orWhere(fn ($x) => $inCancel($x, true)))->where($notInstant),
            // Pembatalan diajukan oleh pembeli (IN_CANCEL)
            'in_cancel', 'IN_CANCEL' => $q->where('external_status', 'IN_CANCEL'),
            // Seller Centre keeps a parcel being returned (TO_RETURN) under "Dikirim" too.
            'shipping' => $q->whereIn('external_status', ['SHIPPED', 'TO_CONFIRM_RECEIVE', 'TO_RETURN']),
            // "Selesai" defaults to orders completed today (sent done=all to see every completed order).
            'done' => $q->where('external_status', 'COMPLETED')
                ->when(! $doneAll, fn ($w) => $w->whereBetween('completed_at', \App\Support\Dates::today())),
            'cancelled' => $q->where('external_status', 'CANCELLED'),
            // Pengembalian/Pembatalan → Pembatalan: cancelled orders and buyer cancel requests.
            'pembatalan' => $q->whereIn('external_status', ['CANCELLED', 'IN_CANCEL']),
            'unpaid' => $q->where('external_status', 'UNPAID'),
            default => $q->where('external_status', $state),
        };

        return $q;
    }

    private function filtered(Request $request): Builder
    {
        $q = $request->user()->orders()->getQuery();

        match ($request->query('view', 'all')) {
            'abandoned' => $q->where('is_abandoned', true),
            'archived' => $q->where('is_abandoned', false)->whereNotNull('archived_at'),
            default => $q->active(),
        };

        if ($request->query('from') || $request->query('to')) {
            [$rf, $rt] = \App\Support\Dates::range($request->query('from'), $request->query('to'));
            $q->whereBetween('created_at', [$rf, $rt]);
        }
        if ($type = $request->query('type')) {
            // Marketplace orders are always physical goods, even before their items are linked to a product.
            $q->where(fn ($w) => $w->whereHas('product', fn ($p) => $p->withTrashed()->where('type', $type))
                ->when($type === 'physical', fn ($ww) => $ww->orWhere('channel', 'shopee')));
        }
        foreach (['product_id', 'status', 'payment_status', 'payment_method', 'courier', 'shipping_status', 'source', 'channel', 'marketplace_shop_id'] as $f) {
            $q->when($request->query($f), fn ($qq, $v) => $qq->where($f, $v));
        }
        // "Pesanan Web" never mixes in marketplace orders; the Shopee page asks for channel=shopee explicitly.
        if (! $request->query('channel')) {
            $q->where('channel', '!=', 'shopee');
        }
        // CS penanggung jawab: an id, or "none" for orders nobody handles yet.
        if ($cc = $request->query('cod_confirm')) {
            $q->where('payment_method', 'cod')->where('cod_confirm_status', $cc);
        }
        if ($cs = $request->query('cs_staff_id')) {
            $cs === 'none' ? $q->whereNull('cs_staff_id') : $q->where('cs_staff_id', (int) $cs);
        }
        if ($state = $request->query('shopee_state')) {
            self::applyShopeeState($q, $state, $request->query('done') === 'all');
        }
        // Shopee page: "Pengiriman Kilat" shows reservations only (they live in shopee_bookings, not here).
        if ($request->query('kind') === 'kilat') {
            $q->whereRaw('1 = 0');
        }
        // Dikirim Dari: orders Shopee fulfilled from a "Pengiriman Kilat" reservation vs from the seller's own stock.
        if (in_array($stock = $request->query('stock'), ['seller', 'kilat'], true)) {
            $matched = \App\Models\ShopeeBooking::where('user_id', $request->user()->id)->whereNotNull('order_sn')->select('order_sn');
            $stock === 'kilat' ? $q->whereIn('external_order_sn', $matched) : $q->whereNotIn('external_order_sn', $matched);
        }
        // Jasa Kirim: the option the buyer chose (Hemat Kargo, Reguler…) or the carrier itself.
        if ($c = $request->query('shopee_courier')) {
            $q->where(fn ($w) => $w->where('courier_service', $c)->orWhere('courier', $c));
        }
        // Status Label: sudah / belum dicetak (awb_printed_at diisi saat label dicetak).
        if (in_array($printed = $request->query('printed'), ['yes', 'no'], true)) {
            $printed === 'yes' ? $q->whereNotNull('awb_printed_at') : $q->whereNull('awb_printed_at');
        }
        if ($traffic = $request->query('traffic')) {
            \App\Support\Traffic::scope($q->where('channel', 'website'), $traffic);
        }
        if ($request->query('pickup') === 'picked') {
            $q->where('shipping_status', '!=', 'not_shipped');
        } elseif ($request->query('pickup') === 'none') {
            $q->where('shipping_status', 'not_shipped');
        }
        if ($request->boolean('duplicates')) {
            $dupes = $request->user()->orders()->active()->select('phone')->groupBy('phone')->havingRaw('COUNT(*) > 1');
            $q->whereIn('phone', $dupes);
        }
        if ($s = $request->query('search')) {
            $likeLower = '%'.mb_strtolower((string) $s).'%';
            $by = (string) $request->query('search_by', '');
            $q->where(function ($qq) use ($s, $likeLower, $by) {
                if ($by === 'product') {
                    $qq->whereRaw('LOWER(CAST(items AS CHAR)) LIKE ?', [$likeLower])
                        ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"));
                } elseif ($by === 'buyer') {
                    $qq->where('customer_name', 'like', "%{$s}%")
                        ->orWhere('phone', 'like', "%{$s}%")
                        ->orWhereRaw('LOWER(CAST(custom_fields AS CHAR)) LIKE ?', [$likeLower]);
                } elseif ($by === 'resi') {
                    $qq->where('tracking_number', 'like', "%{$s}%");
                } elseif ($by === 'sn') {
                    $qq->where('code', 'like', "%{$s}%")
                        ->orWhere('external_order_sn', 'like', "%{$s}%")
                        ->orWhere('tracking_number', 'like', "%{$s}%");
                } else {
                    $qq->where('customer_name', 'like', "%{$s}%")
                        ->orWhere('phone', 'like', "%{$s}%")
                        ->orWhere('code', 'like', "%{$s}%")
                        ->orWhere('tracking_number', 'like', "%{$s}%")
                        ->orWhere('external_order_sn', 'like', "%{$s}%")
                        // Shopee: product name / SKU in the items, and the buyer's username (case-insensitive on JSON columns).
                        ->orWhere(fn ($w) => $w->where('channel', 'shopee')->where(fn ($x) => $x->whereRaw('LOWER(CAST(items AS CHAR)) LIKE ?', [$likeLower])
                            ->orWhereRaw('LOWER(CAST(custom_fields AS CHAR)) LIKE ?', [$likeLower])));
                }
            });
        }

        return $q;
    }

    private function authorizeOwner(Request $request, Order $order): void
    {
        abort_unless($order->user_id === $request->user()->id, 404);
    }
}

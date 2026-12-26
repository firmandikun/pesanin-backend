<?php

namespace App\Support\Shopee;

use App\Models\AdSpend;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceShop;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShopeeAdCampaign;
use App\Models\ShopeeAdStat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Pulls a connected Shopee shop's listings, orders, fees and ad spend into Pesanin. */
class ShopeeSync
{
    public function __construct(private ShopeeClient $api = new ShopeeClient) {}

    public function shopInfo(MarketplaceShop $shop): void
    {
        $info = $this->api->shopInfo($shop);
        $shop->update(['shop_name' => $info['shop_name'] ?? $shop->shop_name, 'region' => $info['region'] ?? $shop->region]);
    }

    /** Fetch base info for >50 item IDs concurrently (chunks of 50). */
    private function fetchItemBaseInfos(MarketplaceShop $shop, array $itemIds): array
    {
        $chunks = array_chunk(array_values(array_unique(array_filter(array_map('intval', $itemIds)))), 50);
        if (! $chunks) {
            return [];
        }
        if (count($chunks) === 1) {
            return $this->api->itemBaseInfo($shop, $chunks[0]);
        }
        $specs = [];
        foreach ($chunks as $k => $chunk) {
            $specs[] = [
                'key' => $k, 'shop' => $shop, 'method' => 'GET',
                'path' => '/api/v2/product/get_item_base_info',
                'data' => ['item_id_list' => implode(',', $chunk)],
            ];
        }
        $items = [];
        foreach ($this->api->poolRequests($specs, false, 5) as $res) {
            if ($res['ok']) {
                array_push($items, ...($res['data']['response']['item_list'] ?? []));
            }
        }

        return $items;
    }

    /** Fetch variations for all `has_model` items concurrently. @return array<int, array> */
    private function fetchModelsForItems(MarketplaceShop $shop, array $items): array
    {
        $ids = [];
        foreach ($items as $it) {
            if (! empty($it['has_model']) && ! empty($it['item_id'])) {
                $ids[] = (int) $it['item_id'];
            }
        }
        $ids = array_values(array_unique($ids));
        if (! $ids) {
            return [];
        }
        if (count($ids) === 1) {
            return [$ids[0] => $this->api->modelList($shop, $ids[0])];
        }
        $specs = [];
        foreach ($ids as $id) {
            $specs[] = [
                'key' => $id, 'shop' => $shop, 'method' => 'GET',
                'path' => '/api/v2/product/get_model_list',
                'data' => ['item_id' => $id],
            ];
        }
        $models = [];
        foreach ($this->api->poolRequests($specs, false, 6) as $id => $res) {
            if ($res['ok']) {
                $models[(int) $id] = $res['data']['response'] ?? [];
            }
        }

        return $models;
    }

    /** Fetch order details concurrently across 50-order chunks. */
    private function fetchOrderDetails(MarketplaceShop $shop, array $orderSns): array
    {
        $chunks = array_chunk(array_values(array_unique(array_filter($orderSns))), 50);
        if (! $chunks) {
            return [];
        }
        if (count($chunks) === 1) {
            return $this->api->orderDetail($shop, $chunks[0]);
        }
        $specs = [];
        foreach ($chunks as $k => $chunk) {
            $specs[] = [
                'key' => $k, 'shop' => $shop, 'method' => 'GET',
                'path' => '/api/v2/order/get_order_detail',
                'data' => [
                    'order_sn_list' => implode(',', $chunk),
                    'request_order_status_pending' => 'true',
                    'response_optional_fields' => 'buyer_user_id,pending_terms,buyer_username,recipient_address,item_list,total_amount,shipping_carrier,checkout_shipping_carrier,payment_method,estimated_shipping_fee,actual_shipping_fee,pay_time,package_list,cod,cancel_reason,buyer_cancel_reason,fulfillment_flag',
                ],
            ];
        }
        $details = [];
        foreach ($this->api->poolRequests($specs, false, 5) as $res) {
            if ($res['ok']) {
                array_push($details, ...($res['data']['response']['order_list'] ?? []));
            }
        }

        return $details;
    }

    /** Fetch booking details concurrently across 50-booking chunks. */
    private function fetchBookingDetails(MarketplaceShop $shop, array $bookingSns): array
    {
        $chunks = array_chunk(array_values(array_unique(array_filter($bookingSns))), 50);
        if (! $chunks) {
            return [];
        }
        if (count($chunks) === 1) {
            return $this->api->bookingDetail($shop, $chunks[0]);
        }
        $specs = [];
        foreach ($chunks as $k => $chunk) {
            $specs[] = [
                'key' => $k, 'shop' => $shop, 'method' => 'GET',
                'path' => '/api/v2/order/get_booking_detail',
                'data' => [
                    'booking_sn_list' => implode(',', $chunk),
                    'response_optional_fields' => 'item_list,shipping_carrier,cancel_by,cancel_reason,fulfillment_flag,pickup_done_time',
                ],
            ];
        }
        $details = [];
        foreach ($this->api->poolRequests($specs, false, 5) as $res) {
            if ($res['ok']) {
                array_push($details, ...($res['data']['response']['booking_list'] ?? []));
            }
        }

        return $details;
    }

    /** Refresh listing details (SKU, name, image, price, stock) for specific Shopee item IDs. */
    public function syncItems(MarketplaceShop $shop, array $itemIds): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
        if (! $ids) {
            return 0;
        }
        $skuMap = Product::where('user_id', $shop->user_id)->whereNotNull('sku')->pluck('id', 'sku')->all();
        $items = $this->fetchItemBaseInfos($shop, $ids);
        $models = $this->fetchModelsForItems($shop, $items);
        $count = 0;
        foreach ($items as $item) {
            $count += $this->upsertItem($shop, $item, $skuMap, $models[(int) ($item['item_id'] ?? 0)] ?? null);
        }

        return $count;
    }

    /** @return int listings upserted */
    public function products(MarketplaceShop $shop): int
    {
        $count = 0;
        $offset = 0;
        $syncedItemIds = [];
        $skuMap = Product::where('user_id', $shop->user_id)->whereNotNull('sku')->pluck('id', 'sku')->all();
        do {
            $page = $this->api->itemList($shop, $offset);
            $ids = array_column($page['item'] ?? [], 'item_id');
            if ($ids) {
                $syncedItemIds = array_merge($syncedItemIds, array_map('intval', $ids));
                $items = $this->fetchItemBaseInfos($shop, $ids);
                $models = $this->fetchModelsForItems($shop, $items);
                foreach ($items as $item) {
                    $count += $this->upsertItem($shop, $item, $skuMap, $models[(int) ($item['item_id'] ?? 0)] ?? null);
                }
            }
            $offset = $page['next_offset'] ?? 0;
        } while (! empty($page['has_next_page']));

        // Remove listings that no longer exist in Shopee (deleted / removed from NORMAL & UNLIST).
        // Listings hold seller data (HPP, Stok Master links), so a reply without any item only empties the shop when
        // Shopee explicitly says it has none (total_count 0); a blank/odd reply never wipes everything.
        $stale = MarketplaceListing::where('marketplace_shop_id', $shop->id);
        if ($syncedItemIds) {
            $stale->whereNotIn('item_id', array_values(array_unique($syncedItemIds)));
            DeletedListings::remove($shop->id, $stale->distinct()->pluck('item_id')->all());
        } elseif (isset($page['total_count']) && (int) $page['total_count'] === 0) {
            DeletedListings::remove($shop->id, $stale->distinct()->pluck('item_id')->all());
        }

        $shop->update(['products_synced_at' => now(), 'last_error' => null]);

        return $count;
    }

    private function upsertItem(MarketplaceShop $shop, array $item, array $skuMap, ?array $prefetchedModels = null): int
    {
        // Deleted by the seller in Shopee: gone from Pesanin too (its HPP stays on past orders).
        if (($item['item_status'] ?? '') === DeletedListings::STATUS) {
            DeletedListings::remove($shop->id, [(int) $item['item_id']]);

            return 0;
        }
        $image = $item['image']['image_url_list'][0] ?? null;
        // Parent (item-level) SKU, shown as "SKU Induk". Variation rows carry it alongside their own model SKU.
        $itemSku = ($item['item_sku'] ?? '') ?: null;
        $rows = [];
        if (! empty($item['has_model'])) {
            $models = $prefetchedModels ?? $this->api->modelList($shop, $item['item_id']);
            $tiers = $models['tier_variation'] ?? [];
            foreach ($models['model'] ?? [] as $m) {
                $name = collect($m['tier_index'] ?? [])->map(fn ($idx, $t) => $tiers[$t]['option_list'][$idx]['option'] ?? null)->filter()->implode(', ');
                $rows[] = [$m['model_id'], $name ?: null, $m['model_sku'] ?? null, $m['price_info'][0]['current_price'] ?? 0, $m['stock_info_v2']['summary_info']['total_available_stock'] ?? 0];
            }
        } else {
            $rows[] = [0, null, $itemSku, $item['price_info'][0]['current_price'] ?? 0, $item['stock_info_v2']['summary_info']['total_available_stock'] ?? 0];
        }

        foreach ($rows as [$modelId, $modelName, $sku, $price, $stock]) {
            $listing = MarketplaceListing::firstOrNew(['marketplace_shop_id' => $shop->id, 'item_id' => $item['item_id'], 'model_id' => $modelId]);
            $listing->user_id = $shop->user_id;
            $listing->fill([
                'name' => $item['item_name'], 'model_name' => $modelName, 'sku' => $sku ?: null, 'item_sku' => $itemSku,
                'price' => (int) round($price), 'stock' => (int) $stock, 'status' => $item['item_status'] ?? 'NORMAL', 'image' => $image,
            ]);
            // Auto-link to a Pesanin product when the SKU matches, unless the seller already mapped it.
            if (! $listing->product_id && $sku && isset($skuMap[$sku])) {
                $listing->product_id = $skuMap[$sku];
            }
            $listing->save();
            // Same SKU as an existing stok master → join it.
            \App\Support\MasterStock::autoAttach($listing);
        }

        // Remove variations that were deleted in Shopee for this item.
        $modelIds = array_map(fn ($r) => (int) $r[0], $rows);
        MarketplaceListing::where('marketplace_shop_id', $shop->id)
            ->where('item_id', $item['item_id'])
            ->when($modelIds, fn ($q) => $q->whereNotIn('model_id', $modelIds))
            ->delete();

        return count($rows);
    }

    /**
     * @return int orders upserted. Shopee limits each list call to a 15-day window.
     * First run pulls the last $days by create_time; later runs pull everything *changed* since the last run
     * (update_time), so status changes of older orders are not missed. Open orders are then reconciled.
     */
    public function orders(MarketplaceShop $shop, int $days = 15, bool $manual = false): int
    {
        @set_time_limit(0);
        $count = 0;
        $end = now();
        $first = ! $shop->orders_synced_at;
        if (! $first && config('services.shopee.sync_worker') === 'go') {
            // services/cmd/shopee-worker (HOURLY_EVERY_MINUTES) pulls updated orders and reconciles the open tabs and
            // moves orders_synced_at; bookings, returns and escrow settlement stay here.
            // The seller's "Sinkronkan pesanan" button still re-checks the open tabs right away (Perlu Dikirim /
            // Dikirim orders whose status changed in Seller Centre), instead of waiting for the worker's next round.
            if ($manual) {
                $count = $this->reconcileOpen($shop);
            }
            $this->extras($shop);
            $shop->update(['last_error' => null]);
            $this->settle($shop);

            return $count;
        }
        $start = $first ? now()->subDays($days) : $shop->orders_synced_at->copy()->subHour();
        for ($from = $start->copy(); $from < $end; $from->addDays(15)) {
            $to = $from->copy()->addDays(15)->min($end);
            $count += $this->pull($shop, $from->timestamp, $to->timestamp, $first ? 'create_time' : 'update_time', deferEscrow: true);
        }
        $count += $this->reconcileOpen($shop);
        $this->extras($shop);
        $update = ['orders_synced_at' => $end, 'last_error' => null];
        if ($first) {
            $update['orders_backfilled_from'] = $start->toDateString();
        }
        $shop->update($update);
        $this->settle($shop);

        return $count;
    }

    /** Bookings and returns are optional modules; never fail the order sync for them. */
    private function extras(MarketplaceShop $shop): void
    {
        foreach (['bookings', 'returns'] as $extra) {
            try {
                $this->{$extra}($shop);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Shopee {$extra} {$shop->id}: {$e->getMessage()}");
            }
        }
    }

    /**
     * Pull older orders by create_time so a report for a past period matches Seller Centre. Only the range the
     * shop has not backfilled yet is fetched; upsert dedupes. @return int orders upserted.
     */
    public function backfill(MarketplaceShop $shop, Carbon $from): int
    {
        @set_time_limit(0);
        $from = $from->copy()->startOfDay();
        // Shopee keeps about 2 years of orders; never ask earlier. (Orders can predate when the shop was connected,
        // so we must NOT clamp by the Pesanin record's created_at.)
        $floor = now()->subYears(2)->startOfDay();
        if ($from->lt($floor)) {
            $from = $floor;
        }
        $covered = $shop->orders_backfilled_from?->copy()->startOfDay() ?? now()->subDays(15)->startOfDay();
        if ($from->gte($covered)) {
            return 0;
        }
        $count = 0;
        // Walk backwards from $covered to $from in 5-day windows, updating orders_backfilled_from after each window
        // and deferring per-order escrow calls so 30 days of orders pull in seconds instead of timing out.
        for ($wEnd = $covered->copy(); $wEnd > $from; $wEnd->subDays(5)) {
            $wStart = $wEnd->copy()->subDays(5)->max($from);
            $count += $this->pull($shop, $wStart->timestamp, $wEnd->timestamp, 'create_time', deferEscrow: true);
            $shop->update(['orders_backfilled_from' => $wStart->toDateString()]);
        }
        $this->settle($shop, 30);

        return $count;
    }

    /**
     * Progressive, time-boxed (<= 2.5s per request) sync for a date range [$from, $to] chosen in the UI date filter.
     * Prioritizes date sub-windows in [$from, $to] that have 0 orders locally (e.g. dates before 9 Nov when filtering
     * 30 days) so missing historical days appear immediately on the first step, and bookmarks {winIdx, cursor} in Cache
     * so large months never time out or re-list already scanned pages.
     *
     * @return array{orders: int, settled: int, remaining_orders: int, remaining_escrow: int, remaining: int, shopee_total: int, progress_date?: string}
     */
    public function syncRange(MarketplaceShop $shop, Carbon $from, Carbon $to, bool $force = false): array
    {
        @set_time_limit(0);
        if ($shop->is_demo) {
            return ['orders' => 0, 'settled' => 0, 'remaining_orders' => 0, 'remaining_escrow' => 0, 'remaining' => 0, 'shopee_total' => 0];
        }
        $floor = now()->subYears(2)->startOfDay();
        $start = $from->copy()->startOfDay()->max($floor);
        $end = $to->copy()->endOfDay()->min(now());
        if ($start->gt($end)) {
            return ['orders' => 0, 'settled' => 0, 'remaining_orders' => 0, 'remaining_escrow' => 0, 'remaining' => 0, 'shopee_total' => 0];
        }

        $stateKey = "shopee:range_cursor:{$shop->id}:{$start->toDateString()}:{$end->toDateString()}";
        if ($force) {
            Cache::forget($stateKey);
        }

        $state = Cache::get($stateKey);
        if (! is_array($state) || ! isset($state['windows'])) {
            // Build 5-day windows from $end backwards to $start.
            $emptyWindows = [];
            $populatedWindows = [];
            for ($wEnd = $end->copy(); $wEnd > $start; $wEnd->subDays(5)) {
                $wStart = $wEnd->copy()->subDays(5)->max($start);
                $localCount = Order::where('marketplace_shop_id', $shop->id)
                    ->whereBetween('created_at', [$wStart, $wEnd])
                    ->count();
                $win = ['from' => $wStart->timestamp, 'to' => $wEnd->timestamp, 'label' => $wStart->format('d M').' - '.$wEnd->format('d M')];
                // Prioritize windows that have 0 orders locally (e.g. before 9 Nov when 9-16 Nov is already synced)!
                if ($localCount === 0) {
                    $emptyWindows[] = $win;
                } else {
                    $populatedWindows[] = $win;
                }
            }
            $windows = array_values([...$emptyWindows, ...$populatedWindows]);
            // Also scan update_time windows so orders created earlier that completed/settled in this range are updated.
            $updateWindows = [];
            for ($wEnd = $end->copy(); $wEnd > $start; $wEnd->subDays(5)) {
                $wStart = $wEnd->copy()->subDays(5)->max($start);
                $updateWindows[] = ['from' => $wStart->timestamp, 'to' => $wEnd->timestamp, 'label' => $wStart->format('d M').' - '.$wEnd->format('d M'), 'type' => 'update_time'];
            }
            $windows = array_values([...$windows, ...$updateWindows]);
            $state = [
                'windows' => $windows,
                'win_idx' => 0,
                'cursor' => '',
                'seen_total' => 0,
            ];
        }

        $windows = $state['windows'];
        $totalWins = count($windows);
        $winIdx = (int) ($state['win_idx'] ?? 0);
        $cursor = (string) ($state['cursor'] ?? '');
        $seenTotal = (int) ($state['seen_total'] ?? 0);

        $listingsCache = null;
        $upserted = 0;
        $pagesScanned = 0;
        $t0 = microtime(true);
        $currentLabel = '';

        // Time-box each HTTP request to ~2.5s and at most 3 orderList pages / 150 upserted orders so it never hangs.
        while ($winIdx < $totalWins && $pagesScanned < 3 && $upserted < 150 && (microtime(true) - $t0) < 2.5) {
            $win = $windows[$winIdx];
            $currentLabel = $win['label'] ?? '';
            $timeField = $win['type'] ?? 'create_time';
            $page = $this->api->orderList($shop, (int) $win['from'], (int) $win['to'], $cursor, $timeField);
            $pagesScanned++;

            $pageMap = [];
            foreach ($page['order_list'] ?? [] as $o) {
                if (! empty($o['order_sn'])) {
                    $pageMap[$o['order_sn']] = $o['order_status'] ?? null;
                }
            }
            $seenTotal += count($pageMap);

            if ($pageMap) {
                $local = Order::where('marketplace_shop_id', $shop->id)
                    ->whereIn('external_order_sn', array_keys($pageMap))
                    ->toBase()
                    ->pluck('external_status', 'external_order_sn');

                $needSns = [];
                foreach ($pageMap as $sn => $st) {
                    if (! isset($local[$sn]) || ($st && $local[$sn] !== $st)) {
                        $needSns[] = $sn;
                    }
                }

                if ($needSns) {
                    $listingsCache ??= MarketplaceListing::where('marketplace_shop_id', $shop->id)->get()->keyBy(fn ($l) => $l->item_id.':'.$l->model_id);
                    $deferEscrow = count($needSns) > 5;
                    $existingMap = Order::where('marketplace_shop_id', $shop->id)
                        ->whereIn('external_order_sn', $needSns)
                        ->get()
                        ->keyBy('external_order_sn');
                    foreach ($this->fetchOrderDetails($shop, $needSns) as $detail) {
                        $this->upsertOrder($shop, $detail, $deferEscrow, $listingsCache, $existingMap[$detail['order_sn'] ?? ''] ?? null);
                        $upserted++;
                    }
                }
            }

            if (! empty($page['more']) && ! empty($page['next_cursor'])) {
                $cursor = (string) $page['next_cursor'];
            } else {
                $winIdx++;
                $cursor = '';
            }
        }

        $remainingWindows = max(0, $totalWins - $winIdx);
        if ($remainingWindows > 0) {
            Cache::put($stateKey, [
                'windows' => $windows,
                'win_idx' => $winIdx,
                'cursor' => $cursor,
                'seen_total' => $seenTotal,
            ], 600);
        } else {
            Cache::forget($stateKey);
            if (! $shop->orders_backfilled_from || $start->lt($shop->orders_backfilled_from)) {
                $shop->update(['orders_backfilled_from' => $start->toDateString()]);
            }
        }

        // When all windows are scanned, settle a small batch of missing escrow details.
        $settled = 0;
        if ($remainingWindows === 0 && $upserted === 0) {
            $toSettle = Order::where('marketplace_shop_id', $shop->id)
                ->where('payment_status', 'paid')
                ->whereIn('external_status', self::INCOME_STATUSES)
                ->whereBetween('created_at', [$start, $end])
                ->where(fn ($q) => $q->whereNull('fee_breakdown')->orWhereNull('escrow_amount')->orWhere(fn ($w) => $w->where('external_status', 'COMPLETED')->where('escrow_final', false)))
                ->latest('created_at')
                ->limit(15)
                ->get();
            $settled = $this->settleOrders($shop, $toSettle);
        }

        return [
            'orders' => $upserted,
            'settled' => $settled,
            'remaining_orders' => $remainingWindows,
            'remaining_escrow' => 0,
            'remaining' => $remainingWindows,
            'shopee_total' => $seenTotal,
            'progress_date' => $currentLabel,
        ];
    }

    /** List orders in one window (optionally one status) and upsert their details. */
    private function pull(MarketplaceShop $shop, int $from, int $to, string $field = 'create_time', ?string $status = null, ?array &$seen = null, bool $deferEscrow = false): int
    {
        $count = 0;
        $cursor = '';
        $listingsCache = $deferEscrow ? MarketplaceListing::where('marketplace_shop_id', $shop->id)->get()->keyBy(fn ($l) => $l->item_id.':'.$l->model_id) : null;
        do {
            $page = $this->api->orderList($shop, $from, $to, $cursor, $field, $status);
            $sns = array_column($page['order_list'] ?? [], 'order_sn');
            if ($seen !== null) {
                array_push($seen, ...$sns);
            }
            if ($sns) {
                $existingMap = $deferEscrow
                    ? Order::where('marketplace_shop_id', $shop->id)->whereIn('external_order_sn', $sns)->get()->keyBy('external_order_sn')
                    : collect();
                foreach ($this->fetchOrderDetails($shop, $sns) as $detail) {
                    $this->upsertOrder($shop, $detail, $deferEscrow, $listingsCache, $existingMap[$detail['order_sn'] ?? ''] ?? null);
                    $count++;
                }
            }
            $cursor = $page['next_cursor'] ?? '';
        } while (! empty($page['more']));

        return $count;
    }

    /**
     * Make "Perlu dikirim / Siap diserahkan" match Seller Centre: pull every open order Shopee lists (last 30 days),
     * then refresh local open orders Shopee no longer lists (they moved on to shipped, cancelled, …).
     */
    public function reconcileOpen(MarketplaceShop $shop): int
    {
        // Statuses Shopee accepts as a get_order_list filter, and how far back to look. Parcels still on the way
        // can be weeks old, so "Dikirim" looks back further than the to-ship tabs.
        // RETRY_SHIP / TO_CONFIRM_RECEIVE / TO_RETURN are not accepted as filters; local ones are refreshed by detail.
        $listable = ['READY_TO_SHIP' => 30, 'PROCESSED' => 30, 'SHIPPED' => 60];
        // PENDING ("Tertunda") is not a list filter: those orders are listed as READY_TO_SHIP and their detail
        // (read with request_order_status_pending) tells PENDING, so they are re-checked every run until released.
        $open = ['PENDING', 'READY_TO_SHIP', 'PROCESSED', 'RETRY_SHIP', 'SHIPPED', 'TO_CONFIRM_RECEIVE'];
        $listed = []; // order_sn => status Shopee reports
        $winSpecs = [];
        $winMeta = [];
        $end = now();
        foreach ($listable as $status => $days) {
            for ($from = $end->copy()->subDays($days); $from < $end; $from->addDays(15)) {
                $wFrom = $from->timestamp;
                $wTo = $from->copy()->addDays(15)->min($end)->timestamp;
                $key = count($winSpecs);
                $winSpecs[] = [
                    'key' => $key, 'shop' => $shop, 'method' => 'GET',
                    'path' => '/api/v2/order/get_order_list',
                    'data' => [
                        'time_range_field' => 'create_time', 'time_from' => $wFrom, 'time_to' => $wTo,
                        'page_size' => 100, 'cursor' => '', 'order_status' => $status,
                        'response_optional_fields' => 'order_status',
                    ],
                ];
                $winMeta[$key] = [$status, $wFrom, $wTo];
            }
        }
        foreach ($this->api->poolRequests($winSpecs, false, 6) as $key => $res) {
            if (! $res['ok']) {
                continue;
            }
            [$status, $wFrom, $wTo] = $winMeta[$key];
            $page = $res['data']['response'] ?? [];
            foreach ($page['order_list'] ?? [] as $o) {
                $listed[$o['order_sn']] = $o['order_status'] ?? $status;
            }
            $cursor = $page['next_cursor'] ?? '';
            while (! empty($page['more']) && $cursor !== '') {
                $page = $this->api->orderList($shop, $wFrom, $wTo, $cursor, 'create_time', $status);
                foreach ($page['order_list'] ?? [] as $o) {
                    $listed[$o['order_sn']] = $o['order_status'] ?? $status;
                }
                $cursor = $page['next_cursor'] ?? '';
            }
        }
        $local = Order::where('marketplace_shop_id', $shop->id)->whereNotNull('external_order_sn')
            ->whereIn('external_order_sn', array_keys($listed) ?: [''])->pluck('external_status', 'external_order_sn');
        // Missing locally, or local status differs from Shopee's.
        $refresh = collect($listed)->filter(fn ($st, $sn) => ($local[$sn] ?? null) !== $st)->keys()->all();
        // Local open orders Shopee no longer lists under an open status moved on (delivered, cancelled, …).
        $stale = Order::where('marketplace_shop_id', $shop->id)->whereIn('external_status', $open)
            ->whereNotIn('external_order_sn', array_keys($listed) ?: [''])->pluck('external_order_sn')->filter()->all();
        // Open orders synced before buyer/payment/deadline details were stored: fill them in once.
        $backfill = Order::where('marketplace_shop_id', $shop->id)->whereIn('external_status', $open)
            ->whereNull('payment_channel')->limit(200)->pluck('external_order_sn')->filter()->all();
        // Open orders whose stored items hold no non-empty item SKU (induk) yet: refresh so the AWB label can print
        // SKU Induk / SKU Variasi.
        $skuBackfill = Order::where('marketplace_shop_id', $shop->id)->whereIn('external_status', $open)
            ->where('items', 'not like', '%"item_sku":"%')->limit(100)->pluck('external_order_sn')->filter()->all();
        $allSns = array_values(array_unique([...$refresh, ...$stale, ...$backfill, ...$skuBackfill]));
        $count = 0;
        if ($allSns) {
            $deferEscrow = count($allSns) > 5;
            $listingsCache = $deferEscrow ? MarketplaceListing::where('marketplace_shop_id', $shop->id)->get()->keyBy(fn ($l) => $l->item_id.':'.$l->model_id) : null;
            $existingMap = $deferEscrow ? Order::where('marketplace_shop_id', $shop->id)->whereIn('external_order_sn', $allSns)->get()->keyBy('external_order_sn') : collect();
            foreach ($this->fetchOrderDetails($shop, $allSns) as $detail) {
                $this->upsertOrder($shop, $detail, $deferEscrow, $listingsCache, $existingMap[$detail['order_sn'] ?? ''] ?? null);
                $count++;
            }
        }

        return $count;
    }

    /**
     * "Pengiriman Kilat" reservations: pull the open ones Shopee lists (last 30 days), refresh local open ones it
     * no longer lists, and fetch the tracking number once a booking is arranged. @return int bookings stored
     */
    public function bookings(MarketplaceShop $shop): int
    {
        // Open reservations (30 days), shipped ones and those matched to a buyer order (60 days: parcels on the way).
        $windows = ['READY_TO_SHIP' => 30, 'PROCESSED' => 30, 'SHIPPED' => 60, 'MATCHED' => 60];
        $listed = []; // booking_sn => status Shopee reports
        $winSpecs = [];
        $winMeta = [];
        $end = now();
        foreach ($windows as $status => $days) {
            for ($from = $end->copy()->subDays($days); $from < $end; $from->addDays(15)) {
                $wFrom = $from->timestamp;
                $wTo = $from->copy()->addDays(15)->min($end)->timestamp;
                $key = count($winSpecs);
                $winSpecs[] = [
                    'key' => $key, 'shop' => $shop, 'method' => 'GET',
                    'path' => '/api/v2/order/get_booking_list',
                    'data' => [
                        'time_range_field' => 'create_time', 'time_from' => $wFrom, 'time_to' => $wTo,
                        'page_size' => 100, 'cursor' => '', 'booking_status' => $status,
                    ],
                ];
                $winMeta[$key] = [$status, $wFrom, $wTo];
            }
        }
        foreach ($this->api->poolRequests($winSpecs, false, 6) as $key => $res) {
            if (! $res['ok']) {
                continue;
            }
            [$status, $wFrom, $wTo] = $winMeta[$key];
            $page = $res['data']['response'] ?? [];
            foreach ($page['booking_list'] ?? [] as $bk) {
                $listed[$bk['booking_sn']] = $bk['booking_status'] ?? $status;
            }
            $cursor = $page['next_cursor'] ?? '';
            while (! empty($page['more']) && $cursor !== '') {
                $page = $this->api->bookingList($shop, $wFrom, $wTo, $cursor, 'create_time', $status);
                foreach ($page['booking_list'] ?? [] as $bk) {
                    $listed[$bk['booking_sn']] = $bk['booking_status'] ?? $status;
                }
                $cursor = $page['next_cursor'] ?? '';
            }
        }
        $local = \App\Models\ShopeeBooking::where('marketplace_shop_id', $shop->id)->pluck('booking_status', 'booking_sn');
        // New or changed bookings, plus local ones in a listed status that Shopee no longer lists (moved on).
        $refresh = collect($listed)->filter(fn ($st, $sn) => ($local[$sn] ?? null) !== $st)->keys()->all();
        $stale = $local->filter(fn ($st, $sn) => isset($windows[$st]) && ! isset($listed[$sn]))->keys()->all();
        // Open reservations synced before item image/SKU were stored (items JSON has no "item_sku" key, which was the
        // last field added): refresh once so the Pengiriman Kilat rows and the printed label show thumbnail and SKU.
        $enrich = \App\Models\ShopeeBooking::where('marketplace_shop_id', $shop->id)
            ->whereIn('booking_status', ['READY_TO_SHIP', 'PROCESSED'])
            ->where('items', 'not like', '%"item_sku"%')->limit(100)->pluck('booking_sn')->all();
        $count = 0;
        $allBks = array_values(array_unique([...$refresh, ...$stale, ...$enrich]));
        foreach ($this->fetchBookingDetails($shop, $allBks) as $d) {
            $this->upsertBooking($shop, $d);
            $count++;
        }

        return $count;
    }

    /**
     * Return / refund requests (Seller Centre → Pengembalian/Pembatalan), last 60 days.
     * @return int requests stored
     */
    public function returns(MarketplaceShop $shop, int $days = 60): int
    {
        $count = 0;
        $winSpecs = [];
        $winMeta = [];
        $end = now();
        for ($from = $end->copy()->subDays($days); $from < $end; $from->addDays(15)) {
            $wFrom = $from->timestamp;
            $wTo = $from->copy()->addDays(15)->min($end)->timestamp;
            $key = count($winSpecs);
            $winSpecs[] = [
                'key' => $key, 'shop' => $shop, 'method' => 'GET',
                'path' => '/api/v2/returns/get_return_list',
                'data' => ['page_no' => 0, 'page_size' => 100, 'create_time_from' => $wFrom, 'create_time_to' => $wTo],
            ];
            $winMeta[$key] = [$wFrom, $wTo];
        }
        foreach ($this->api->poolRequests($winSpecs, false, 4) as $key => $res) {
            if (! $res['ok']) {
                continue;
            }
            [$wFrom, $wTo] = $winMeta[$key];
            $page = $res['data']['response'] ?? [];
            foreach ($page['return'] ?? [] as $r) {
                $this->upsertReturn($shop, $r);
                $count++;
            }
            $pageNo = 1;
            while (! empty($page['more']) && $pageNo < 50) {
                $page = $this->api->returnList($shop, $wFrom, $wTo, $pageNo);
                foreach ($page['return'] ?? [] as $r) {
                    $this->upsertReturn($shop, $r);
                    $count++;
                }
                $pageNo++;
            }
        }

        return $count;
    }

    public function upsertReturn(MarketplaceShop $shop, array $r): \App\Models\ShopeeReturn
    {
        $due = $r['return_seller_due_date'] ?? $r['due_date'] ?? null;

        return \App\Models\ShopeeReturn::updateOrCreate(
            ['marketplace_shop_id' => $shop->id, 'return_sn' => (string) $r['return_sn']],
            [
                'user_id' => $shop->user_id,
                'order_sn' => $r['order_sn'] ?? null,
                'status' => $r['status'] ?? 'REQUESTED',
                'reason' => $r['reason'] ?? null,
                'text_reason' => mb_substr((string) ($r['text_reason'] ?? ''), 0, 500) ?: null,
                'refund_amount' => (int) round($r['refund_amount'] ?? 0),
                'buyer_username' => $r['user']['username'] ?? null,
                'tracking_number' => ($r['tracking_number'] ?? '') ?: null,
                'items' => collect($r['item'] ?? [])->map(fn ($i) => [
                    'name' => $i['name'] ?? '', 'variant' => ($i['variation_name'] ?? '') ?: null,
                    'sku' => ($i['variation_sku'] ?? '') ?: (($i['item_sku'] ?? '') ?: null), 'qty' => (int) ($i['amount'] ?? 1),
                    'image' => $i['images'][0] ?? null,
                ])->values()->all(),
                'due_at' => $due ? Carbon::createFromTimestamp($due) : null,
                'requested_at' => ! empty($r['create_time']) ? Carbon::createFromTimestamp($r['create_time']) : null,
            ],
        );
    }

    public function upsertBooking(MarketplaceShop $shop, array $d): \App\Models\ShopeeBooking
    {
        $booking = \App\Models\ShopeeBooking::firstOrNew(['marketplace_shop_id' => $shop->id, 'booking_sn' => $d['booking_sn']]);
        if (($d['booking_status'] ?? null) === 'READY_TO_SHIP' && $booking->exists && Cache::has(self::arrangedBookingKey($booking->id))) {
            $d['booking_status'] = 'PROCESSED';
        }
        // For thumbnails on the Pengiriman Kilat rows: match each item to its product listing by item/model.
        $listings = MarketplaceListing::where('marketplace_shop_id', $shop->id)->get()->keyBy(fn ($l) => $l->item_id.':'.$l->model_id);
        $booking->fill([
            'user_id' => $shop->user_id,
            'order_sn' => ($d['order_sn'] ?? '') ?: null,
            'booking_status' => $d['booking_status'] ?? 'READY_TO_SHIP',
            'shipping_carrier' => $d['shipping_carrier'] ?? $booking->shipping_carrier,
            'items' => collect($d['item_list'] ?? [])->map(function ($i) use ($listings) {
                $listing = $listings[($i['item_id'] ?? 0).':'.($i['model_id'] ?? 0)] ?? $listings[($i['item_id'] ?? 0).':0'] ?? null;

                // SKU/image fall back to the matched product listing when Shopee's booking detail leaves them empty.
                $modelSku = (($i['model_sku'] ?? '') ?: null) ?? ($listing?->sku);
                $itemSku = (($i['item_sku'] ?? '') ?: null) ?? ($listing?->item_sku);

                return [
                    'name' => $i['item_name'] ?? '', 'variant' => ($i['model_name'] ?? '') ?: null,
                    'sku' => $modelSku ?: $itemSku, 'item_sku' => $itemSku, 'model_sku' => $modelSku,
                    'qty' => (int) ($i['model_quantity'] ?? $i['model_quantity_purchased'] ?? 1),
                    'image' => ($i['image_info']['image_url'] ?? null) ?: ($listing->image ?? null),
                ];
            })->values()->all() ?: $booking->items,
            'booked_at' => ! empty($d['create_time']) ? Carbon::createFromTimestamp($d['create_time']) : $booking->booked_at,
        ]);
        if (! $booking->tracking_number && $booking->booking_status !== 'READY_TO_SHIP' && $booking->booking_status !== 'CANCELLED') {
            try {
                $booking->tracking_number = $this->api->bookingTrackingNumber($shop, $booking->booking_sn) ?: null;
            } catch (\Throwable) {
            }
        }
        $booking->save();

        return $booking;
    }

    /** Everything after connecting a shop: profile, listings, orders and ad spend. Never throws. */
    public function initial(MarketplaceShop $shop): void
    {
        @set_time_limit(0);
        foreach (['shopInfo', 'products', 'orders', 'ads'] as $step) {
            try {
                $this->{$step}($shop);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Shopee initial sync {$shop->id} {$step}: {$e->getMessage()}");
                if ($step !== 'ads') {
                    $shop->update(['last_error' => mb_substr($e->getMessage(), 0, 250)]);
                }
            }
        }
    }

    /**
     * Fast poll (every 30s): orders and Pengiriman Kilat reservations created or changed in the last few minutes.
     * Keeps new orders, bookings, and status changes (including COMPLETED) close to real time without Live Push.
     */
    public function recent(MarketplaceShop $shop, int $minutes = 5): int
    {
        $count = 0;
        if (config('services.shopee.sync_worker') === 'go') {
            return 0; // orders and bookings are polled by services/cmd/shopee-worker, applied by shopee:push-process
        }
        $from = now()->subMinutes($minutes)->timestamp;
        $to = now()->timestamp;
        $cursor = '';
        $allSns = [];
        do {
            $page = $this->api->orderList($shop, $from, $to, $cursor, 'update_time');
            $sns = array_column($page['order_list'] ?? [], 'order_sn');
            if ($sns) {
                array_push($allSns, ...$sns);
            }
            $cursor = $page['next_cursor'] ?? '';
        } while (! empty($page['more']));

        if ($allSns) {
            $allSns = array_values(array_unique($allSns));
            $deferEscrow = count($allSns) > 10;
            $listingsCache = $deferEscrow ? MarketplaceListing::where('marketplace_shop_id', $shop->id)->get()->keyBy(fn ($l) => $l->item_id.':'.$l->model_id) : null;
            $existingMap = $deferEscrow ? Order::where('marketplace_shop_id', $shop->id)->whereIn('external_order_sn', $allSns)->get()->keyBy('external_order_sn') : collect();
            foreach ($this->fetchOrderDetails($shop, $allSns) as $detail) {
                $this->upsertOrder($shop, $detail, $deferEscrow, $listingsCache, $existingMap[$detail['order_sn'] ?? ''] ?? null);
                $count++;
            }
        }

        // Also poll recent Pengiriman Kilat (bookings) so new reservations appear within 30s instead of waiting for hourly sync.
        try {
            $count += $this->recentBookings($shop, max($minutes, 15));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Shopee recent bookings {$shop->id}: {$e->getMessage()}");
        }

        return $count;
    }

    /** Fast poll for Pengiriman Kilat bookings created or updated recently. */
    public function recentBookings(MarketplaceShop $shop, int $minutes = 15): int
    {
        $from = now()->subMinutes($minutes)->timestamp;
        $to = now()->timestamp;
        $listed = [];
        foreach (['create_time', 'update_time'] as $field) {
            $cursor = '';
            do {
                $page = $this->api->bookingList($shop, $from, $to, $cursor, $field);
                foreach ($page['booking_list'] ?? [] as $bk) {
                    if (! empty($bk['booking_sn'])) {
                        $listed[$bk['booking_sn']] = $bk['booking_status'] ?? null;
                    }
                }
                $cursor = $page['next_cursor'] ?? '';
            } while (! empty($page['more']));
        }
        if (! $listed) {
            return 0;
        }
        $local = \App\Models\ShopeeBooking::where('marketplace_shop_id', $shop->id)
            ->whereIn('booking_sn', array_keys($listed))
            ->pluck('booking_status', 'booking_sn');
        $refresh = collect($listed)
            ->filter(fn ($st, $sn) => ! isset($local[$sn]) || ($st !== null && $local[$sn] !== $st))
            ->keys()->all();
        $count = 0;
        foreach ($this->fetchBookingDetails($shop, $refresh) as $d) {
            $this->upsertBooking($shop, $d);
            $count++;
        }

        return $count;
    }

    public static function arrangedKey(int $orderId): string
    {
        return "shopee:arranged:{$orderId}";
    }

    public static function arrangedBookingKey(int $bookingId): string
    {
        return "shopee:booking_arranged:{$bookingId}";
    }

    /**
     * Order detail of an order the seller must not arrange: fulfilled by Shopee, or Advance Fulfilment ("Pengiriman
     * Kilat") — `advance_package` = will be matched with a booking, `booking_sn` = already matched. ship_order refuses
     * these with logistics.error_booking_order, and every refusal lowers the API success rate Shopee requires (> 90%).
     */
    public static function shipsItself(array $d): bool
    {
        return ($d['fulfillment_flag'] ?? '') === 'fulfilled_by_shopee'
            || ! empty($d['booking_sn'])
            || filter_var($d['advance_package'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** Shopee accepted ship_order: show the order as arranged now, whatever the next few reads say. */
    public static function markArranged(Order $order): void
    {
        Cache::put(self::arrangedKey($order->id), true, now()->addMinutes(15));
        if (in_array($order->external_status, ['READY_TO_SHIP', 'IN_CANCEL'], true)) {
            $order->update(['external_status' => 'PROCESSED', 'status' => 'processing', 'shipping_status' => 'not_shipped']);
        }
    }

    /** Shopee accepted ship_booking: show the reservation as arranged now, whatever the next few reads say. */
    public static function markBookingArranged(\App\Models\ShopeeBooking $booking): void
    {
        Cache::put(self::arrangedBookingKey($booking->id), true, now()->addMinutes(15));
        if ($booking->booking_status === 'READY_TO_SHIP') {
            $booking->update(['booking_status' => 'PROCESSED']);
        }
    }

    /** Shopee accepted handle_buyer_cancellation (REJECT): return the order to its pre-cancel state immediately. */
    public static function markCancelRejected(Order $order): void
    {
        Cache::put("shopee:cancel_rejected:{$order->id}", true, now()->addMinutes(10));
        if ($order->external_status === 'IN_CANCEL') {
            $order->update([
                'external_status' => $order->tracking_number ? 'PROCESSED' : 'READY_TO_SHIP',
                'status' => 'processing',
            ]);
        }
    }

    /**
     * "Perlu Dikirim" in step with Shopee: compares the parcels Shopee says still need arranging with the orders Pesanin
     * shows as READY_TO_SHIP, and re-reads every order where they disagree (missed push, stale status, arranged in
     * Seller Centre). Only orders that differ are fetched, 50 per call.
     *
     * @return array{missing: int, stale: int} orders added to / moved out of "siap kirim"
     */
    public function reconcileToShip(MarketplaceShop $shop): array
    {
        $r = $this->api->packagesToProcess($shop);
        $onShopee = array_flip(array_unique(array_column($r['packages'], 'order_sn')));
        $local = $shop->orders()->where('external_status', 'READY_TO_SHIP')->where('created_at', '>=', now()->subDays(30))
            ->pluck('external_order_sn')->filter()->all();
        $localSet = array_flip($local);
        $missing = array_keys(array_diff_key($onShopee, $localSet));
        // Without the full list (huge backlog) an order absent from it isn't proof of anything: skip that half.
        $stale = $r['complete'] ? array_values(array_filter($local, fn ($sn) => ! isset($onShopee[$sn]))) : [];
        foreach (array_chunk([...$missing, ...$stale], 50) as $sns) {
            foreach ($this->api->orderDetail($shop, $sns) as $d) {
                $this->upsertOrder($shop, $d);
            }
        }

        return ['missing' => count($missing), 'stale' => count($stale)];
    }

    public function order(MarketplaceShop $shop, string $orderSn): ?Order
    {
        $detail = $this->api->orderDetail($shop, [$orderSn])[0] ?? null;

        return $detail ? $this->upsertOrder($shop, $detail) : null;
    }

    public function booking(MarketplaceShop $shop, string $bookingSn): ?\App\Models\ShopeeBooking
    {
        $detail = $this->api->bookingDetail($shop, [$bookingSn])[0] ?? null;

        return $detail ? $this->upsertBooking($shop, $detail) : null;
    }

    /**
     * Order codes are unique across Pesanin. The same Shopee shop can be connected to more than one account
     * (e.g. reconnected under another login), so a code already taken gets the shop record's id appended.
     */
    public static function orderCode(MarketplaceShop $shop, string $orderSn): string
    {
        $code = 'SP'.$orderSn;

        return Order::where('code', $code)->exists() ? $code.'-'.$shop->id : $code;
    }

    /**
     * Read-time: fill empty item_sku / model_sku on order items from the current product listings, so the list and
     * the printed label show SKU Induk / SKU Variasi even for orders synced before the product had a SKU.
     */
    public static function withListingSkus(iterable $orders): void
    {
        $orders = collect($orders);
        $shopIds = $orders->pluck('marketplace_shop_id')->filter()->unique()->values();
        if ($shopIds->isEmpty()) {
            return;
        }
        $listings = MarketplaceListing::whereIn('marketplace_shop_id', $shopIds)->get(['marketplace_shop_id', 'item_id', 'model_id', 'sku', 'item_sku'])
            ->keyBy(fn ($l) => $l->marketplace_shop_id.':'.$l->item_id.':'.$l->model_id);
        foreach ($orders as $o) {
            if (! is_array($o->items) || ! $o->items) {
                continue;
            }
            $o->items = collect($o->items)->map(function ($i) use ($listings, $o) {
                if (! isset($i['item_id'])) {
                    return $i;
                }
                $modelId = (int) ($i['model_id'] ?? 0);
                $l = $listings[$o->marketplace_shop_id.':'.$i['item_id'].':'.$modelId] ?? $listings[$o->marketplace_shop_id.':'.$i['item_id'].':0'] ?? null;
                if (! $l) {
                    return $i;
                }
                $i['item_sku'] = ($i['item_sku'] ?? null) ?: $l->item_sku;
                $i['model_sku'] = ($i['model_sku'] ?? null) ?: ($modelId ? $l->sku : null);
                $i['sku'] = ($i['sku'] ?? null) ?: ($i['model_sku'] ?: $i['item_sku']);

                return $i;
            })->all();
        }
    }

    public function upsertOrder(MarketplaceShop $shop, array $d, bool $deferEscrow = false, ?\Illuminate\Support\Collection $listingsCache = null, ?Order $existingOrder = null): Order
    {
        $listings = $listingsCache ?? MarketplaceListing::where('marketplace_shop_id', $shop->id)->get()->keyBy(fn ($l) => $l->item_id.':'.$l->model_id);
        $items = collect($d['item_list'] ?? [])->map(function ($i) use ($listings) {
            // Match the product listing by item/model. Shopee's order snapshot often has empty SKUs (e.g. the SKU was
            // added to the product after the order), so fall back to the listing's current SKUs: item_sku = parent
            // (SKU Induk), its own sku = the variation SKU. This keeps the AWB label in sync with the product.
            $listing = $listings[$i['item_id'].':'.($i['model_id'] ?? 0)] ?? $listings[$i['item_id'].':0'] ?? null;
            $itemSku = (($i['item_sku'] ?? '') ?: null) ?? ($listing->item_sku ?? null);
            $modelSku = (($i['model_sku'] ?? '') ?: null) ?? ($listing->sku ?? null);

            return [
                'item_id' => $i['item_id'], 'model_id' => $i['model_id'] ?? 0,
                'name' => $i['item_name'], 'variant' => $i['model_name'] ?? null, 'sku' => $modelSku ?: $itemSku,
                'item_sku' => $itemSku, 'model_sku' => $modelSku,
                'qty' => (int) ($i['model_quantity_purchased'] ?? 1), 'price' => (int) round($i['model_discounted_price'] ?? $i['model_original_price'] ?? 0),
                'image' => $i['image_info']['image_url'] ?? null,
                'product_id' => $listing->product_id ?? $listings[$i['item_id'].':0']->product_id ?? null,
            ];
        })->values();

        // Right after "Atur pengiriman" Shopee can still report READY_TO_SHIP for a while;
        // don't let that stale read move an arranged order back to "Perlu dikirim".
        $existing = $existingOrder ?? Order::where('marketplace_shop_id', $shop->id)->where('external_order_sn', $d['order_sn'])->first();
        $prevStatus = $existing?->external_status;
        // Several workers apply Shopee updates in parallel (shopee:push-work), and a Live Push re-read and a Go
        // snapshot of the same order can arrive in any order: never let an older read of the order (smaller
        // Shopee update_time) overwrite a newer one already applied (e.g. SHIPPED going back to PROCESSED).
        $utKey = "shopee:order_ut:{$shop->id}:{$d['order_sn']}";
        $updateTime = (int) ($d['update_time'] ?? 0);
        if ($existing && $updateTime > 0 && $updateTime < (int) Cache::get($utKey, 0)) {
            return $existing;
        }
        if (($d['order_status'] ?? null) === 'READY_TO_SHIP' && $existing && Cache::has(self::arrangedKey($existing->id))) {
            $d['order_status'] = 'PROCESSED';
        }
        if (($d['order_status'] ?? null) === 'IN_CANCEL' && $existing && Cache::has("shopee:cancel_rejected:{$existing->id}")) {
            $d['order_status'] = ($existing->tracking_number || Cache::has(self::arrangedKey($existing->id))) ? 'PROCESSED' : 'READY_TO_SHIP';
        }
        [$status, $shipping] = $this->mapStatus($d['order_status'] ?? 'UNPAID');
        // Shopee released a "Tertunda" order: give the automatic "Atur Pengiriman" a fresh start (it may have failed
        // on it while it was still pending).
        $released = $existing && $existing->external_status === 'PENDING' && ($d['order_status'] ?? null) === 'READY_TO_SHIP';
        $addr = $d['recipient_address'] ?? [];
        $subtotal = $items->sum(fn ($i) => $i['qty'] * $i['price']);

        $build = function (bool $reRead = false) use ($shop, $d, $items, $addr, $subtotal, $status, $shipping, $released, $existing) {
            $order = (! $reRead && $existing) ? $existing : Order::firstOrNew(['marketplace_shop_id' => $shop->id, 'external_order_sn' => $d['order_sn']]);
            $order->user_id = $shop->user_id;
            $order->fill([
                'code' => $order->code ?? ('SP'.$d['order_sn']),
                'channel' => 'shopee', 'source' => 'marketplace', 'external_status' => $d['order_status'] ?? null,
                // Shopee-fulfilled / Advance Fulfilment orders are shipped by Shopee; the seller must not arrange
                // them manually. Never clear a flag a failed manual-arrange already set.
                'shopee_auto_ship' => self::shipsItself($d) || (bool) ($order->shopee_auto_ship ?? false),
                'items' => $items->all(), 'product_id' => $items->firstWhere('product_id')['product_id'] ?? null,
                'customer_name' => $addr['name'] ?? ($d['buyer_username'] ?? null), 'phone' => $addr['phone'] ?? null,
                'address' => $addr['full_address'] ?? null, 'province' => $addr['state'] ?? null, 'city' => $addr['city'] ?? null,
                'district' => $addr['district'] ?? null, 'postal_code' => $addr['zipcode'] ?? null,
                'variant' => $items->count() > 1 ? $items->count().' produk' : ($items[0]['variant'] ?? null),
                'quantity' => $items->sum('qty'), 'unit_price' => $items[0]['price'] ?? 0, 'subtotal' => $subtotal,
                'shipping_cost' => (int) round($d['actual_shipping_fee'] ?? $d['estimated_shipping_fee'] ?? 0),
                'total' => (int) round($d['total_amount'] ?? $subtotal),
                'payment_method' => 'marketplace', 'payment_status' => ! empty($d['pay_time']) || ! empty($d['cod']) ? 'paid' : 'unpaid',
                'status' => $status, 'shipping_status' => $shipping, 'courier' => $d['shipping_carrier'] ?? null,
                'paid_at' => ! empty($d['pay_time']) ? Carbon::createFromTimestamp($d['pay_time']) : null,
                // When the order is completed, Shopee's update_time is (close to) the completion time; used by the
                // "Selesai" tab to show orders completed today.
                'completed_at' => ($d['order_status'] ?? '') === 'COMPLETED'
                    ? (! empty($d['update_time']) ? Carbon::createFromTimestamp($d['update_time']) : ($order->completed_at ?? now()))
                    : $order->completed_at,
                // Shown like Seller Centre: buyer's payment method and the shipping option they chose at checkout.
                'payment_channel' => ($d['payment_method'] ?? '') ?: ($order->payment_channel ?? ''), // '' = asked, none given (no re-backfill)
                'courier_service' => ($d['checkout_shipping_carrier'] ?? '') ?: $order->courier_service,
                'custom_fields' => array_filter([
                    'buyer_username' => $d['buyer_username'] ?? null,
                    'buyer_user_id' => $d['buyer_user_id'] ?? null,
                    'ship_by' => ! empty($d['ship_by_date']) ? Carbon::createFromTimestamp($d['ship_by_date'])->toIso8601String() : null,
                    'cancel_reason' => ($d['cancel_reason'] ?? '') ?: (($d['buyer_cancel_reason'] ?? '') ?: null),
                ]) + (array) ($order->custom_fields ?? []),
            ]);
            if (! $order->exists && ! empty($d['create_time'])) {
                $order->created_at = Carbon::createFromTimestamp($d['create_time']);
            }
            if ($released) {
                $order->auto_ship_tries = 0;
                $order->auto_ship_error = null;
            }

            return $order;
        };
        // Two syncs (background, manual, 30s poll) can insert the same order at once, and the same Shopee shop may
        // live in another account: on a unique-key clash re-read the row, or give the new row a free code.
        $order = $build();
        for ($try = 0; ; $try++) {
            try {
                $order->save();
                break;
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                if ($try >= 2) {
                    throw $e;
                }
                $order = $build(true);
                if (! $order->exists) {
                    $order->code = 'SP'.$d['order_sn'].'-'.$shop->id.($try ? '-'.Str::lower(Str::random(4)) : '');
                }
            }
        }

        // Stok master lintas toko: deduct a new order once from the shared stock, restore it when cancelled.
        \App\Support\MasterStock::applyOrder($order);

        if ($existing && in_array($prevStatus, ['UNPAID', 'PENDING'], true) && $order->external_status === 'READY_TO_SHIP' && (! $order->created_at || $order->created_at->gte(now()->subHours(6))) && ! \App\Support\Notifier::$muted) {
            \App\Support\Notifier::send(
                $shop->user_id,
                'order',
                'Pesanan Shopee siap diproses',
                trim(implode(' · ', array_filter([$order->external_order_sn, $shop->shop_name, 'Rp'.number_format((float) $order->total, 0, ',', '.')]))),
                "/marketplace/orders/{$order->id}",
                $order->id,
            );
        }

        $pkgTracking = ($d['package_list'][0]['tracking_number'] ?? '') ?: null;
        if ($pkgTracking && ! $order->tracking_number) {
            $order->update(['tracking_number' => $pkgTracking]);
        }

        // Tracking numbers are issued asynchronously after the shipment is arranged.
        if (! $deferEscrow && ! $order->tracking_number && in_array($d['order_status'] ?? '', ['PROCESSED', 'SHIPPED', 'TO_CONFIRM_RECEIVE', 'COMPLETED'], true)) {
            try {
                if ($tn = $this->api->trackingNumber($shop, $d['order_sn'])) {
                    $order->update(['tracking_number' => $tn]);
                }
            } catch (ShopeeException|\Illuminate\Http\Client\ConnectionException) {
                // not issued yet; the next sync retries
            }
        }

        // A failed pickup comes back as RETRY_SHIP; keep Shopee's reason so the seller sees why.
        if (! $deferEscrow && ($d['order_status'] ?? '') === 'RETRY_SHIP') {
            try {
                $last = collect($this->api->trackingInfo($shop, $d['order_sn'])['tracking_info'] ?? [])->sortByDesc('update_time')->first();
                $order->update(['external_note' => $last ? mb_substr(trim($last['description'] ?? ''), 0, 250) : null]);
            } catch (ShopeeException|\Illuminate\Http\Client\ConnectionException) {
                // keep the previous note
            }
        } elseif ($order->external_note && ($d['order_status'] ?? '') !== 'RETRY_SHIP') {
            $order->update(['external_note' => null]);
        }

        // Shopee estimates the seller's income as soon as an order is paid and finalises it when escrow is
        // released (COMPLETED). Refresh the estimate whenever the status moves, until it is final.
        $status = $d['order_status'] ?? '';
        if (! $deferEscrow && ! $shop->is_demo && ! $order->escrow_final && $order->payment_status === 'paid' && in_array($status, self::INCOME_STATUSES, true)
            && ($order->escrow_amount === null || $status === 'COMPLETED' || $existing?->external_status !== $status)) {
            $this->fees($shop, $order);
        }

        if ($updateTime > 0 && $updateTime > (int) Cache::get($utKey, 0)) {
            Cache::put($utKey, $updateTime, now()->addDays(3));
        }

        return $order;
    }

    /** Statuses for which Shopee returns an (estimated or final) income breakdown. */
    public const INCOME_STATUSES = ['PENDING', 'READY_TO_SHIP', 'PROCESSED', 'RETRY_SHIP', 'SHIPPED', 'TO_CONFIRM_RECEIVE', 'COMPLETED', 'TO_RETURN'];

    /** Shopee order_income fields shown to the seller: key => [label, +1 credit / -1 deduction]. */
    public const FEE_LINES = [
        'commission_fee' => ['Biaya Admin', -1],
        'service_fee' => ['Biaya Layanan', -1],
        'seller_order_processing_fee' => ['Biaya Pemrosesan Pesanan', -1],
        'seller_transaction_fee' => ['Biaya Transaksi', -1],
        'order_ams_commission_fee' => ['Biaya Admin AMS (Affiliate)', -1],
        'campaign_fee' => ['Biaya Kampanye', -1],
        'actual_shipping_fee' => ['Ongkir Aktual', -1],
        'shopee_shipping_rebate' => ['Subsidi Ongkir Shopee', 1],
        'buyer_paid_shipping_fee' => ['Ongkir Dibayar Pembeli', 1],
        'shipping_fee_discount_from_3pl' => ['Diskon Ongkir Kurir', 1],
        'seller_shipping_discount' => ['Subsidi Ongkir dari Penjual', -1],
        'reverse_shipping_fee' => ['Ongkir Retur', -1],
        'delivery_seller_protection_fee_premium_amount' => ['Premi Proteksi Pengiriman', -1],
        'shipping_seller_protection_fee_amount' => ['Proteksi Ongkir Penjual', -1],
        'rsf_seller_protection_fee_claim_amount' => ['Klaim Proteksi Ongkir Retur', 1],
        'final_return_to_seller_shipping_fee' => ['Ongkir Pengembalian ke Penjual', -1],
        'fbs_fee' => ['Biaya Fulfilment (FBS)', -1],
        'ads_escrow_top_up_fee_or_technical_support_fee' => ['Top Up Iklan / Dukungan Teknis', -1],
        'sspl_fee' => ['Biaya SSPL', -1],
        'buyer_paid_packaging_fee' => ['Biaya Kemasan Dibayar Pembeli', 1],
        'voucher_from_seller' => ['Voucher Penjual', -1],
        'seller_coin_cash_back' => ['Cashback Koin Penjual', -1],
        'seller_return_refund' => ['Pengembalian Dana ke Pembeli', -1],
        'drc_adjustable_refund' => ['Penyesuaian Refund', -1],
        'withholding_tax' => ['Pajak Pemotongan', -1],
        'escrow_tax' => ['Pajak', -1],
        'seller_lost_compensation' => ['Kompensasi Barang Hilang', 1],
    ];

    /**
     * Shopee fee lines of an order, signed, plus a reconciling "Lainnya" line so they add up to
     * (escrow - product revenue).
     *
     * @return list<array{key: string, label: string, amount: int}>
     */
    public static function feeLines(array $income, int $revenue): array
    {
        $lines = [];
        foreach (self::FEE_LINES as $key => [$label, $sign]) {
            $v = (int) round(abs((float) ($income[$key] ?? 0)));
            if ($v) {
                $lines[] = ['key' => $key, 'label' => $label, 'amount' => $sign * $v];
            }
        }
        $rest = ((int) round($income['escrow_amount'] ?? 0) - $revenue) - array_sum(array_column($lines, 'amount'));
        if ($rest) {
            $lines[] = ['key' => 'other', 'label' => $rest > 0 ? 'Penyesuaian lainnya' : 'Potongan lainnya', 'amount' => $rest];
        }

        return $lines;
    }

    private function applyIncome(Order $order, array $income): void
    {
        $order->update([
            'marketplace_fee' => (int) round(($income['commission_fee'] ?? 0) + ($income['service_fee'] ?? 0) + ($income['seller_transaction_fee'] ?? 0)
                + ($income['seller_order_processing_fee'] ?? 0) + ($income['order_ams_commission_fee'] ?? 0)),
            'seller_shipping_fee' => (int) max(0, round(-($income['final_shipping_fee'] ?? 0))),
            'escrow_amount' => (int) round($income['escrow_amount'] ?? 0),
            // Only a completed order's income is final; before that Shopee returns an estimate.
            'escrow_final' => $order->external_status === 'COMPLETED',
            'fee_breakdown' => self::feeLines($income, (int) $order->subtotal),
        ]);
    }

    public function fees(MarketplaceShop $shop, Order $order): void
    {
        try {
            $income = $this->api->escrowDetail($shop, $order->external_order_sn)['order_income'] ?? null;
        } catch (ShopeeException) {
            return; // escrow not available yet
        }
        if (! $income) {
            return;
        }
        $this->applyIncome($order, $income);
    }

    /** Fetch escrow details for a collection of orders concurrently and store their fee breakdown. */
    private function settleOrders(MarketplaceShop $shop, \Illuminate\Support\Collection $orders): int
    {
        if ($orders->isEmpty()) {
            return 0;
        }
        if ($orders->count() === 1) {
            $this->fees($shop, $orders->first());

            return 1;
        }
        $byId = $orders->keyBy('id');
        $specs = $orders->map(fn (Order $o) => [
            'key' => $o->id, 'shop' => $shop, 'method' => 'GET',
            'path' => '/api/v2/payment/get_escrow_detail',
            'data' => ['order_sn' => $o->external_order_sn],
        ])->values()->all();
        $updated = 0;
        foreach ($this->api->poolRequests($specs, false, 6) as $id => $res) {
            if (! $res['ok']) {
                continue;
            }
            $income = $res['data']['response']['order_income'] ?? null;
            if ($income && isset($byId[$id])) {
                $this->applyIncome($byId[$id], $income);
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Completed orders whose income was only an estimate get the final amount, and orders synced before
     * fee lines were stored get their breakdown (oldest first, a batch per sync).
     */
    public function settle(MarketplaceShop $shop, int $limit = 50): int
    {
        if ($shop->is_demo) {
            return 0;
        }
        $orders = Order::where('marketplace_shop_id', $shop->id)->where('payment_status', 'paid')->where('escrow_final', false)
            ->whereIn('external_status', self::INCOME_STATUSES)
            ->where(fn ($q) => $q->where('external_status', 'COMPLETED')->orWhereNull('fee_breakdown'))
            ->oldest()->limit($limit)->get();

        return $this->settleOrders($shop, $orders);
    }

    /** @return int days of ad spend stored */
    /** Shopee caps the range at one month, so pull at most the last 29 days. */
    public function ads(MarketplaceShop $shop, int $days = 29): int
    {
        $days = min($days, 29);
        // Shopee's ad dates are local (WIB) days; in UTC "now" is still yesterday before 07:00 WIB, and today was missed.
        $today = now(\App\Support\Dates::TZ);
        $rows = $this->api->adsDailyPerformance($shop, $today->copy()->subDays($days)->format('d-m-Y'), $today->format('d-m-Y'));
        foreach ($rows as $r) {
            AdSpend::updateOrCreate(
                ['user_id' => $shop->user_id, 'platform' => 'shopee_ads', 'marketplace_shop_id' => $shop->id, 'spent_on' => Carbon::createFromFormat('d-m-Y', $r['date'])->toDateString(), 'synced' => true],
                ['amount' => (int) round($r['expense'] ?? 0), 'campaign' => 'Shopee Ads (otomatis)'],
            );
        }

        $shop->update(['ads_balance' => $this->api->adsBalance($shop), 'ads_balance_at' => now()]);
        $this->adCampaigns($shop, $days);

        // Refresh product info (SKU, name, image, price, stock) for advertised items that are stale (>6h) or missing.
        $adItemIds = ShopeeAdCampaign::where('marketplace_shop_id', $shop->id)->pluck('item_ids')->flatten()->map(fn ($id) => (int) $id)->unique()->filter()->values();
        if ($adItemIds->isNotEmpty()) {
            $freshIds = MarketplaceListing::where('marketplace_shop_id', $shop->id)
                ->whereIn('item_id', $adItemIds)
                ->where('updated_at', '>=', now()->subHours(6))
                ->pluck('item_id')->map(fn ($id) => (int) $id);
            $staleIds = $adItemIds->diff($freshIds)->values()->all();
            if ($staleIds) {
                try {
                    $this->syncItems($shop, $staleIds);
                } catch (\Throwable) {
                    // Keep ads sync successful even if one item fetch fails
                }
            }
        }

        return count($rows);
    }

    /** Product-ads campaigns, the items they promote, and their daily spend/results. */
    public function adCampaigns(MarketplaceShop $shop, int $days = 29): int
    {
        $list = $this->api->adCampaignList($shop);
        if (! $list) {
            return 0;
        }
        $typeById = collect($list)->pluck('ad_type', 'campaign_id')->all();
        $ids = array_keys($typeById);
        $byId = [];

        $extractIds = function ($source) use (&$extractIds): array {
            if (empty($source)) return [];
            if (is_numeric($source)) return [(int) $source];
            if (is_string($source) && str_contains($source, ',')) {
                return array_map('intval', array_filter(explode(',', $source)));
            }
            if (! is_array($source)) return [];
            $ids = [];
            if (isset($source['item_id']) && is_numeric($source['item_id'])) {
                $ids[] = (int) $source['item_id'];
            }
            if (isset($source['item_id_list'])) {
                $ids = array_merge($ids, $extractIds($source['item_id_list']));
            }
            if (isset($source['item_list'])) {
                $ids = array_merge($ids, $extractIds($source['item_list']));
            }
            if (isset($source['auto_item_list'])) {
                $ids = array_merge($ids, $extractIds($source['auto_item_list']));
            }
            if (isset($source['product_list'])) {
                $ids = array_merge($ids, $extractIds($source['product_list']));
            }
            foreach ($source as $k => $v) {
                if (is_numeric($k)) {
                    if (is_numeric($v)) {
                        $ids[] = (int) $v;
                    } elseif (is_array($v)) {
                        $ids = array_merge($ids, $extractIds($v));
                    }
                }
            }
            return array_values(array_unique(array_filter($ids)));
        };

        foreach ($this->api->adCampaignSettings($shop, $ids) as $c) {
            $cid = (int) ($c['campaign_id'] ?? $c['common_info']['campaign_id'] ?? 0);
            if (! $cid) {
                continue;
            }

            $info = $c['common_info'] ?? $c;
            $autoInfo = $c['auto_product_ads_info'] ?? [];
            $manualInfo = $c['manual_product_ads_info'] ?? [];
            $autoBiddingInfo = $c['auto_bidding_info'] ?? [];

            $name = ($info['ad_name'] ?? $info['campaign_name'] ?? $c['ad_name'] ?? $c['campaign_name'] ?? null);
            $nameLower = mb_strtolower((string) $name);

            // Determine if campaign is a store-wide auto product ad (mode otomatis toko tanpa produk manual)
            $isStoreWideAuto = ($info['ad_type'] ?? null) === 'shop_auto'
                || (empty($info['item_id_list']) && empty($c['item_ids']) && ! empty($autoInfo) && str_contains($nameLower, 'otomatis'));

            $isAutoBidding = ($info['bidding_method'] ?? null) === 'auto'
                || ! empty($autoBiddingInfo)
                || ! empty($autoInfo);

            $adType = $isStoreWideAuto ? 'auto' : ($info['ad_type'] ?? $c['ad_type'] ?? ($typeById[$cid] ?? 'manual'));
            $biddingMethod = $isAutoBidding ? 'auto' : ($info['bidding_method'] ?? null);

            // Target ROAS from Shopee API (GMV Max ROAS)
            $roasTarget = (is_array($autoBiddingInfo) ? ($autoBiddingInfo['roas_target'] ?? $autoBiddingInfo['target'] ?? null) : null)
                ?? (is_array($autoInfo) ? ($autoInfo['roas_target'] ?? $autoInfo['target'] ?? null) : null)
                ?? ($info['roas_target'] ?? $info['target_roas'] ?? $c['roas_target'] ?? null);
            $roasTarget = is_numeric($roasTarget) ? (float) $roasTarget : null;

            // Extract budget from auto_product_ads_info or common_info
            $budget = (is_array($autoInfo) ? ($autoInfo['budget'] ?? $autoInfo['daily_budget'] ?? $autoInfo['total_budget'] ?? $autoInfo['campaign_budget'] ?? null) : null)
                ?? $info['campaign_budget'] ?? $info['budget'] ?? $info['daily_budget'] ?? $info['total_budget']
                ?? $c['budget'] ?? $c['campaign_budget'] ?? null;

            // Status normalization (Shopee returns 'status' in common_info or top-level)
            $rawStatus = $info['status'] ?? $info['campaign_status'] ?? $c['status'] ?? $c['campaign_status'] ?? (is_array($autoInfo) ? ($autoInfo['status'] ?? null) : null);
            $status = $rawStatus ? strtolower((string) $rawStatus) : 'ongoing';

            // Extract promoted items robustly
            $rawItems = array_values(array_unique(array_filter(array_merge(
                $extractIds($info['item_id_list'] ?? null),
                $extractIds($info['item_list'] ?? null),
                $extractIds($info['item_id'] ?? null),
                $extractIds($autoInfo),
                $extractIds($manualInfo),
                $extractIds($c['product_list'] ?? null),
                $extractIds($c['group_info'] ?? null)
            ))));

            $defaultName = $isStoreWideAuto ? 'Iklan Produk Otomatis' : (count($rawItems) > 1 ? "Grup Iklan #{$cid}" : "Kampanye #{$cid}");

            $byId[$cid] = ShopeeAdCampaign::updateOrCreate(
                ['marketplace_shop_id' => $shop->id, 'campaign_id' => $cid],
                [
                    'user_id' => $shop->user_id,
                    'name' => mb_substr((string) ($name ?: $defaultName), 0, 255),
                    'ad_type' => $adType ? mb_substr((string) $adType, 0, 30) : null,
                    'bidding_method' => $biddingMethod ? mb_substr((string) $biddingMethod, 0, 20) : null,
                    'status' => mb_substr((string) $status, 0, 30),
                    'placement' => ! empty($info['campaign_placement'] ?? $info['placement'] ?? null) ? mb_substr((string) ($info['campaign_placement'] ?? $info['placement']), 0, 30) : null,
                    'budget' => is_numeric($budget) ? (int) round($budget) : null,
                    'roas_target' => $roasTarget,
                    'item_ids' => $rawItems,
                ],
            );
        }
        // Promoted products not yet in Pesanin's product list: fetch them now so the ads page shows name and photo.
        $promoted = collect($byId)->pluck('item_ids')->flatten()->unique()->values();
        $missing = $promoted->diff(MarketplaceListing::where('marketplace_shop_id', $shop->id)->whereIn('item_id', $promoted)->pluck('item_id')->map(fn ($id) => (int) $id))->values();
        if ($missing->isNotEmpty()) {
            $skuMap = Product::where('user_id', $shop->user_id)->whereNotNull('sku')->pluck('id', 'sku')->all();
            foreach ($missing->chunk(50) as $chunk) {
                try {
                    foreach ($this->api->itemBaseInfo($shop, $chunk->all()) as $item) {
                        $this->upsertItem($shop, $item, $skuMap);
                    }
                } catch (\Throwable) {
                    // deleted items stay "Produk {id}"
                }
            }
        }

        $today = now(\App\Support\Dates::TZ);
        $from = $today->copy()->subDays(min($days, 29))->format('d-m-Y');
        foreach ($this->api->adCampaignDailyPerformance($shop, array_keys($byId), $from, $today->format('d-m-Y')) as $c) {
            $campaign = $byId[(int) $c['campaign_id']] ?? null;
            foreach ($campaign ? ($c['metrics_list'] ?? []) : [] as $m) {
                if (empty($m['date'])) {
                    continue;
                }
                try {
                    $dateStr = Carbon::parse($m['date'])->toDateString();
                } catch (\Throwable) {
                    continue;
                }
                ShopeeAdStat::updateOrCreate(
                    ['shopee_ad_campaign_id' => $campaign->id, 'date' => $dateStr],
                    [
                        'impressions' => (int) ($m['impression'] ?? 0), 'clicks' => (int) ($m['clicks'] ?? 0),
                        'expense' => (int) round($m['expense'] ?? 0), 'gmv' => (int) round($m['broad_gmv'] ?? 0),
                        'orders' => (int) ($m['broad_order'] ?? 0), 'items_sold' => (int) ($m['broad_order_amount'] ?? 0),
                    ],
                );
            }
        }

        return count($byId);
    }

    /** Shopee order_status → [status, shipping_status]. */
    private function mapStatus(string $s): array
    {
        return match ($s) {
            'UNPAID' => ['pending', 'not_shipped'],
            'PENDING', 'READY_TO_SHIP', 'PROCESSED', 'RETRY_SHIP' => ['processing', 'not_shipped'],
            'SHIPPED', 'TO_CONFIRM_RECEIVE' => ['processing', 'in_transit'],
            'COMPLETED' => ['completed', 'delivered'],
            'TO_RETURN' => ['refunded', 'returned'],
            'IN_CANCEL', 'CANCELLED' => ['cancelled', 'not_shipped'],
            default => ['pending', 'not_shipped'],
        };
    }
}

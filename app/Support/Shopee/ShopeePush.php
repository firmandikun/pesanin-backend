<?php

namespace App\Support\Shopee;

use App\Models\MarketplaceEvent;
use App\Models\MarketplaceShop;

/**
 * Applies one Shopee Live Push event (order status, tracking number, booking, revoked authorisation).
 *
 * Events are stored either by ShopeePushController (processed right away) or by the Go receiver
 * (services/cmd/shopee-push, which only stores them and answers Shopee in milliseconds); the
 * `shopee:push-process` command then works through the stored ones. Every event is claimed with
 * one atomic UPDATE first, so the two paths can never apply the same event twice.
 */
class ShopeePush
{
    public function process(MarketplaceEvent $event): bool
    {
        $claimed = MarketplaceEvent::whereKey($event->id)->whereNull('processed_at')->whereNull('error')->update(['processed_at' => now()]);
        if (! $claimed) {
            return false;
        }

        $payload = is_array($event->payload) ? $event->payload : [];
        try {
            $shops = MarketplaceShop::where('platform', 'shopee')->where('shop_id', $payload['shop_id'] ?? 0)->where('status', 'active')->where('is_demo', false)->get();
            $orderSn = $payload['data']['ordersn'] ?? $payload['data']['order_sn'] ?? null;
            $bookingSn = $payload['data']['booking_sn'] ?? $payload['data']['bookingsn'] ?? null;
            foreach ($shops as $shop) {
                if ($bookingSn && ! isset($payload['booking_detail'])) {
                    (new ShopeeSync)->booking($shop, (string) $bookingSn);
                }
                // Go order sync (services/cmd/shopee-worker) already fetched the detail: apply it without another API call.
                if (is_array($payload['detail'] ?? null) && ! empty($payload['detail']['order_sn'])) {
                    (new ShopeeSync)->upsertOrder($shop, $payload['detail'], (bool) ($payload['defer_escrow'] ?? false));

                    continue;
                }
                if (is_array($payload['booking_detail'] ?? null) && ! empty($payload['booking_detail']['booking_sn'])) {
                    (new ShopeeSync)->upsertBooking($shop, $payload['booking_detail']);

                    continue;
                }
                match ((int) $event->code) {
                    // 3 = order status update, 4 = tracking number update
                    3, 4 => $orderSn ? (new ShopeeSync)->order($shop, $orderSn) : null,
                    // 2 = seller revoked the authorisation
                    2 => $shop->update(['status' => 'disconnected', 'access_token' => null, 'refresh_token' => null]),
                    default => $orderSn ? (new ShopeeSync)->order($shop, (string) $orderSn) : null,
                };
            }
            MarketplaceEvent::whereKey($event->id)->update(['processed_at' => now()]);
        } catch (\Throwable $e) {
            MarketplaceEvent::whereKey($event->id)->update(['error' => mb_substr($e->getMessage(), 0, 250)]);
        }

        return true;
    }

    /**
     * Pulls Live Push messages Shopee failed to deliver (receiver down, network, deploy) and stores them as normal
     * events, so drain() applies them like any other push; then confirms them to Shopee. Applying an event only
     * re-reads the order from Shopee, so a message that also arrived through the webhook does no harm.
     *
     * @return int messages recovered
     */
    public function recoverLost(int $maxPages = 10): int
    {
        if (! ShopeeClient::configured()) {
            return 0;
        }
        $api = new ShopeeClient;
        $n = 0;
        for ($page = 0; $page < $maxPages; $page++) {
            $r = $api->lostPushMessages();
            foreach ($r['messages'] as $m) {
                $payload = $m['payload'] ?: ['shop_id' => $m['shop_id'], 'code' => $m['code'], 'timestamp' => $m['timestamp']];
                MarketplaceEvent::create([
                    'platform' => 'shopee', 'shop_id' => $m['shop_id'] ?? ($payload['shop_id'] ?? null),
                    'code' => $m['code'] ?: (int) ($payload['code'] ?? 0), 'payload' => $payload + ['recovered' => true],
                ]);
                $n++;
            }
            // Confirm only after storing: if anything above failed, Shopee keeps them for the next run.
            if ($r['last_message_id'] !== null && $r['messages']) {
                $api->confirmLostPush($r['last_message_id']);
            }
            if (! $r['has_next']) {
                break;
            }
        }

        return $n;
    }

    /**
     * Marks queued events that nothing needs any more as processed, without applying them, so a backlog (scheduler
     * stopped, stuck lock) drains in minutes instead of hours:
     * - Go order-sync snapshots (payload.source = go-sync) carry the whole order or reservation, so only the newest
     *   queued snapshot per order / reservation is applied; older queued snapshots of the same one are skipped.
     *   Live Push events from Shopee itself are never skipped here.
     * - Events older than a day: drain() never applies those, and model:prune only deletes processed events, so they
     *   would stay forever. The Go hourly sync re-queues the current state of every open order anyway.
     * Skipped events keep their payload (processed_at set, error null) until model:prune deletes them.
     *
     * @return int events skipped
     */
    public function supersede(): int
    {
        $pending = fn () => MarketplaceEvent::where('platform', 'shopee')->whereNull('processed_at')->whereNull('error');
        $skipped = $pending()->where('created_at', '<', now()->subDay())->update(['processed_at' => now()]);

        $newest = [];
        $stale = [];
        $rows = $pending()->where('payload->source', 'go-sync')->orderByDesc('id')->limit(100000)->toBase()
            ->get(['id', 'shop_id', 'payload->data->ordersn as sn', 'payload->data->booking_sn as bsn']);
        foreach ($rows as $row) { // newest first: the first event seen for an order is the one to keep
            $key = $row->sn ? "o:{$row->shop_id}:{$row->sn}" : ($row->bsn ? "b:{$row->shop_id}:{$row->bsn}" : null);
            if ($key === null) {
                continue;
            }
            if (isset($newest[$key])) {
                $stale[] = $row->id;
            } else {
                $newest[$key] = true;
            }
        }
        foreach (array_chunk($stale, 1000) as $ids) {
            $skipped += MarketplaceEvent::whereIn('id', $ids)->whereNull('processed_at')->whereNull('error')->update(['processed_at' => now()]);
        }

        return $skipped;
    }

    /** supersede() at most once a minute, however many workers call it (it scans the waiting snapshots). */
    public function supersedeThrottled(): int
    {
        return \Illuminate\Support\Facades\Cache::add('shopee:supersede_ran', 1, 60) ? $this->supersede() : 0;
    }

    /**
     * Works through events stored but not yet applied (newest day only), oldest first, for at most $seconds.
     * $shuffle: several workers run drain() at once (shopee:push-work); each takes the same oldest batch in a
     * different order so they claim different events instead of queueing behind each other. Safe either way:
     * every event is claimed atomically, and upsertOrder() ignores an older read of an order than one applied.
     */
    public function drain(int $seconds = 50, int $limit = 500, bool $shuffle = false): int
    {
        $until = microtime(true) + $seconds;
        $done = 0;
        while (microtime(true) < $until && $done < $limit) {
            $batch = MarketplaceEvent::where('platform', 'shopee')->whereNull('processed_at')->whereNull('error')
                ->where('created_at', '>=', now()->subDay())->orderBy('id')->limit(50)->get();
            if ($batch->isEmpty()) {
                break;
            }
            if ($shuffle) {
                $batch = $batch->shuffle();
            }
            foreach ($batch as $event) {
                if (microtime(true) >= $until) {
                    break 2;
                }
                $done += $this->process($event) ? 1 : 0;
            }
        }

        return $done;
    }
}

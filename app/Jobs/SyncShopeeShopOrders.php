<?php

namespace App\Jobs;

use App\Models\MarketplaceShop;
use App\Support\Shopee\ShopeeException;
use App\Support\Shopee\ShopeeSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The "Sinkronkan pesanan" button, off the web request: a shop's order sync can take tens of seconds, and with
 * thousands of sellers clicking it inside php-fpm would use up every worker and slow the whole app. The button
 * queues this job (queue shopee-sync, run by pesanin-queue@N) and the page polls status() until it is done.
 */
class SyncShopeeShopOrders implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    /** Queued this long without a worker picking it up: the queue worker isn't running. */
    public const QUEUED_STALE_SECONDS = 180;

    public function __construct(public int $shopId) {}

    public static function key(int $shopId): string
    {
        return "shopee:manual_sync:{$shopId}";
    }

    /** Queue the sync unless one is already queued or running for this shop. @return array the shop's state */
    public static function start(MarketplaceShop $shop): array
    {
        $state = self::status($shop->id);
        if (in_array($state['status'] ?? null, ['queued', 'running'], true)) {
            return $state;
        }
        $state = ['status' => 'queued', 'at' => now()->toIso8601String()];
        Cache::put(self::key($shop->id), $state, now()->addHour());
        self::dispatch($shop->id)->onConnection(config('services.shopee.sync_queue', 'database'))->onQueue('shopee-sync');

        return $state;
    }

    /** queued | running | done (orders) | failed (error) | null. */
    public static function status(int $shopId): ?array
    {
        $s = Cache::get(self::key($shopId));
        $age = isset($s['at']) ? now()->diffInSeconds($s['at'], true) : 0;
        if (($s['status'] ?? null) === 'queued' && $age > self::QUEUED_STALE_SECONDS) {
            return ['status' => 'failed', 'error' => 'Antrean sinkron tidak berjalan (worker antrean belum aktif). Hubungi admin.', 'at' => $s['at']];
        }
        if (($s['status'] ?? null) === 'running' && $age > 960) {
            return ['status' => 'failed', 'error' => 'Sinkron terlalu lama dan dihentikan. Coba lagi.', 'at' => $s['at']];
        }

        return $s;
    }

    public function handle(): void
    {
        $shop = MarketplaceShop::find($this->shopId);
        if (! $shop || $shop->is_demo || $shop->platform !== 'shopee') {
            Cache::forget(self::key($this->shopId));

            return;
        }
        Cache::put(self::key($shop->id), ['status' => 'running', 'at' => now()->toIso8601String()], now()->addHour());
        try {
            $orders = (new ShopeeSync)->orders($shop, manual: true);
            Cache::put(self::key($shop->id), ['status' => 'done', 'orders' => $orders, 'at' => now()->toIso8601String()], now()->addHour());
        } catch (ShopeeException $e) {
            $shop->update(['last_error' => $e->getMessage()]);
            Cache::put(self::key($shop->id), ['status' => 'failed', 'error' => 'Sinkronisasi gagal: '.$e->getMessage(), 'at' => now()->toIso8601String()], now()->addHour());
        } catch (Throwable $e) {
            report($e);
            $shop->update(['last_error' => 'Sinkronisasi terhenti: '.mb_substr($e->getMessage(), 0, 200)]);
            Cache::put(self::key($shop->id), ['status' => 'failed', 'error' => 'Sinkronisasi terhenti karena kesalahan di server Pesanin. Coba lagi.', 'at' => now()->toIso8601String()], now()->addHour());
        }
    }
}

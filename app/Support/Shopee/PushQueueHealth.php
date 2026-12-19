<?php

namespace App\Support\Shopee;

use App\Models\MarketplaceEvent;
use App\Models\User;
use App\Support\Alert;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Health of the Shopee update queue (marketplace_events → shopee:push-process). Every automatic Shopee update
 * (Live Push, the Go worker's 30-second poll and hourly sync) goes through it, so when it stops nothing updates:
 * on 5 Dec 2026 a stuck scheduler lock left 36k events unapplied for hours without anyone noticing.
 *
 * - snapshot(): cheap numbers for the Pesanan Shopee page ("diperbarui X lalu" / "tertahan"), cached 15 s.
 * - check(): run every 5 minutes by `shopee:queue-check`; alerts the admins (bell + Telegram) when the oldest
 *   waiting event is older than STALL_MINUTES, at most once every REMIND_MINUTES, and once more when it recovers.
 *   The test is the AGE of the oldest waiting event, not the count: a long queue that keeps moving (flash sale) is fine.
 */
class PushQueueHealth
{
    public const STALL_MINUTES = 5;

    public const REMIND_MINUTES = 30;

    /** @return array{pending: int, oldest_pending_at: ?string, last_processed_at: ?string, stalled: bool} */
    public static function read(): array
    {
        // Only the last day: drain() never applies older events and supersede() marks them processed.
        $pending = fn () => MarketplaceEvent::where('platform', 'shopee')->whereNull('processed_at')->whereNull('error')
            ->where('created_at', '>=', now()->subDay());
        $oldest = $pending()->min('created_at');
        // Walks the processed_at index from the newest row instead of MAX() over the whole table (12s at 600k rows).
        $last = MarketplaceEvent::where('platform', 'shopee')->whereNotNull('processed_at')->orderByDesc('processed_at')->value('processed_at');
        $oldestAt = $oldest ? Carbon::parse($oldest) : null;

        return [
            'pending' => $pending()->count(),
            'oldest_pending_at' => $oldestAt?->toIso8601String(),
            'last_processed_at' => $last ? Carbon::parse($last)->toIso8601String() : null,
            'stalled' => $oldestAt !== null && $oldestAt->lt(now()->subMinutes(self::STALL_MINUTES)),
        ];
    }

    public static function snapshot(): array
    {
        return Cache::remember('shopee:queue_health', 15, fn () => self::read());
    }

    /** @return string what happened: ok, alerted, reminded-later (already alerted recently), recovered */
    public static function check(): string
    {
        $h = self::read();
        Cache::put('shopee:queue_health', $h, 15);

        if ($h['stalled']) {
            $alertedAt = Cache::get('shopee:queue_alerted_at');
            if ($alertedAt && Carbon::parse($alertedAt)->gt(now()->subMinutes(self::REMIND_MINUTES))) {
                return 'reminded-later';
            }
            $minutes = (int) Carbon::parse($h['oldest_pending_at'])->diffInMinutes(now());
            self::alertAdmins(
                'Antrean update Shopee tertahan',
                number_format($h['pending'], 0, ',', '.')." event menunggu, paling lama {$minutes} menit. Status pesanan & resi Shopee tidak ter-update otomatis sampai antrean jalan lagi (tombol Sinkronkan pesanan tetap bisa dipakai).",
                "Cek di server: php artisan schedule:list | grep push-process, journalctl -u pesanin-scheduler. Kunci macet: php artisan schedule:clear-cache.",
                '⚠️',
            );
            Cache::put('shopee:queue_alerted_at', now()->toIso8601String(), now()->addDay());
            Cache::put('shopee:queue_stalled', true, now()->addDays(2));

            return 'alerted';
        }

        if (Cache::pull('shopee:queue_stalled')) {
            Cache::forget('shopee:queue_alerted_at');
            self::alertAdmins('Antrean update Shopee jalan lagi', 'Status pesanan & resi Shopee kembali ter-update otomatis.', '', '✅');

            return 'recovered';
        }

        return 'ok';
    }

    private static function alertAdmins(string $title, string $body, string $footer, string $icon): void
    {
        foreach (User::where('is_admin', true)->whereNull('suspended_at')->get() as $admin) {
            Alert::send($admin, 'system', $title, $body, '/marketplace/orders', $icon, $footer);
        }
    }
}

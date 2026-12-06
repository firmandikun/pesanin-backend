<?php

namespace App\Support;

use App\Models\SalesTarget;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Target penjualan & pacing: is the month on track? Figures come from Analytics::profit (all channels), the same
 * numbers as the dashboard and the daily summary, so "tercapai" never disagrees with what the seller sees elsewhere.
 *
 * Per metric (revenue, net profit):
 * - actual: month to date, today included;
 * - needed_per_day: what is still missing, spread over the days left (today included);
 * - avg_7d: average of the last 7 full days (today excluded: it is still running);
 * - projection: month to date until yesterday + avg_7d × days left;
 * - status: achieved | on_track (projection ≥ target) | slightly_behind (≥ 90%) | behind.
 */
class SalesTargets
{
    public static function month(?Carbon $now = null): string
    {
        return ($now ?? now())->copy()->setTimezone(Dates::TZ)->format('Y-m');
    }

    /** This month's target, or null. $suggest: last month's target, to prefill the form. */
    public static function current(User $user, ?Carbon $now = null): array
    {
        $month = self::month($now);
        $t = SalesTarget::where('user_id', $user->id)->where('month', $month)->first();
        $last = SalesTarget::where('user_id', $user->id)->where('month', '<', $month)->orderByDesc('month')->first();

        return [
            'month' => $month,
            'revenue_target' => $t?->revenue_target,
            'profit_target' => $t?->profit_target,
            'suggest' => $last ? ['month' => $last->month, 'revenue_target' => $last->revenue_target, 'profit_target' => $last->profit_target] : null,
        ];
    }

    public static function save(User $user, ?int $revenue, ?int $profit, ?Carbon $now = null): array
    {
        // user_id is guarded on the model (never mass-assigned from a request): set it explicitly.
        $t = SalesTarget::firstOrNew(['user_id' => $user->id, 'month' => self::month($now)]);
        $t->user_id = $user->id;
        $t->month = self::month($now);
        $t->fill(['revenue_target' => $revenue ?: null, 'profit_target' => $profit ?: null])->save();
        Cache::forget(self::cacheKey($user, $now)); // the target changed; the sales figures (base cache) did not

        return self::pace($user, $now);
    }

    /**
     * HPP, an expense or another input of the profit figures changed: drop the cached pacing so the target card shows
     * the new laba bersih right away instead of after the hourly refresh.
     */
    public static function forget(int $userId): void
    {
        $today = now()->setTimezone(Dates::TZ)->toDateString();
        Cache::forget("sales_target:base:{$userId}:{$today}");
        Cache::forget("sales_target:pace:{$userId}:".self::month());
    }

    private static function cacheKey(User $user, ?Carbon $now = null): string
    {
        return "sales_target:pace:{$user->id}:".self::month($now);
    }

    /**
     * Target + pacing for the current WIB month, cached 2 minutes; fresh after save().
     * The heavy part (month to date until yesterday, last 7 days: every order of the period goes through
     * Analytics::profit) barely moves during the day, so it is cached for an hour per WIB day; only today's
     * figures are recomputed. An hour still picks up a cancellation or return of an older order the same day.
     */
    public static function pace(User $user, ?Carbon $now = null): array
    {
        $compute = fn () => self::compute($user, $now);

        return $now ? $compute() : Cache::remember(self::cacheKey($user), 120, $compute);
    }

    private static function compute(User $user, ?Carbon $now = null): array
    {
        $target = self::current($user, $now);
        $nowWib = ($now ?? now())->copy()->setTimezone(Dates::TZ);
        $monthStart = $nowWib->copy()->startOfMonth();
        $todayStart = $nowWib->copy()->startOfDay();
        $daysInMonth = $nowWib->daysInMonth;
        $day = $nowWib->day;
        $daysLeft = $daysInMonth - $day + 1; // today included

        $sum = function (Carbon $from, Carbon $to) use ($user) {
            $s = Analytics::profit($user, $from->copy()->utc(), $to->copy()->utc())['summary'];

            return ['revenue' => (int) $s['revenue'], 'net_profit' => (int) $s['net_profit']];
        };
        $base = function () use ($sum, $day, $monthStart, $todayStart) {
            return [
                'until_yesterday' => $day > 1 ? $sum($monthStart, $todayStart->copy()->subSecond()) : ['revenue' => 0, 'net_profit' => 0],
                'last7' => $sum($todayStart->copy()->subDays(7), $todayStart->copy()->subSecond()),
            ];
        };
        ['until_yesterday' => $untilYesterday, 'last7' => $last7] = $now
            ? $base()
            : Cache::remember("sales_target:base:{$user->id}:{$todayStart->toDateString()}", 3600, $base);
        $today = $sum($todayStart, $todayStart->copy()->endOfDay());

        $metric = function (string $key, ?int $goal) use ($untilYesterday, $today, $last7, $daysLeft) {
            $actual = (int) $untilYesterday[$key] + (int) $today[$key];
            $avg = (int) round(((int) $last7[$key]) / 7);
            $projection = (int) $untilYesterday[$key] + $avg * $daysLeft;
            $status = null;
            if ($goal) {
                $status = match (true) {
                    $actual >= $goal => 'achieved',
                    $projection >= $goal => 'on_track',
                    $projection >= $goal * 0.9 => 'slightly_behind',
                    default => 'behind',
                };
            }

            return [
                'target' => $goal, 'actual' => $actual, 'today' => (int) $today[$key],
                'progress' => $goal ? round($actual / $goal * 100, 1) : null,
                'needed_per_day' => $goal ? (int) ceil(max(0, $goal - $actual) / max(1, $daysLeft)) : null,
                'avg_7d' => $avg, 'projection' => $projection, 'status' => $status,
            ];
        };

        return $target + [
            'day' => $day, 'days_in_month' => $daysInMonth, 'days_left' => $daysLeft,
            'expected_progress' => round(($day - 1) / $daysInMonth * 100, 1), // where a straight line would be at the start of today
            'revenue' => $metric('revenue', $target['revenue_target']),
            'profit' => $metric('net_profit', $target['profit_target']),
        ];
    }

    /**
     * Daily nudge (10:00 WIB) when a metric is behind: once a day, from the 3rd of the month (the first days are
     * too noisy), with what to do today. Switch: Pengaturan → Notifikasi (settings.notify.sales_target).
     */
    public static function alert(User $user, ?Carbon $now = null): bool
    {
        if (! Alert::enabled($user, 'sales_target')) {
            return false;
        }
        $p = self::pace($user, $now);
        if ($p['day'] < 3 || (! $p['revenue_target'] && ! $p['profit_target'])) {
            return false;
        }
        $rp = fn (int $n) => 'Rp'.number_format($n, 0, ',', '.');
        $lines = [];
        foreach (['revenue' => 'Omzet', 'profit' => 'Laba bersih'] as $k => $label) {
            $m = $p[$k];
            if (in_array($m['status'], ['behind', 'slightly_behind'], true)) {
                $lines[] = "{$label}: {$rp($m['actual'])} dari target {$rp($m['target'])} ({$m['progress']}%). Perlu {$rp($m['needed_per_day'])}/hari, rata-rata 7 hari terakhir {$rp($m['avg_7d'])}/hari. Proyeksi akhir bulan {$rp($m['projection'])}.";
            }
        }
        $key = "sales_target:alert:{$user->id}:".($now ?? now())->copy()->setTimezone(Dates::TZ)->toDateString();
        if (! $lines || ! Cache::add($key, 1, now()->addDay())) {
            return false;
        }
        Alert::send($user, 'sales_target', "Target {$p['month']} tertinggal, sisa {$p['days_left']} hari", implode("\n\n", $lines),
            '/dashboard', '🎯', 'Ide hari ini: naikkan modal iklan yang untung, pasang voucher toko, atau broadcast ke pelanggan lama.');

        return true;
    }
}

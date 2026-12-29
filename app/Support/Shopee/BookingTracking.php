<?php

namespace App\Support\Shopee;

use App\Models\MarketplaceShop;
use App\Models\ShopeeBooking;
use Illuminate\Support\Collection;

/**
 * Pengiriman Kilat AWB numbers. Shopee issues a reservation's tracking number some minutes after it is arranged;
 * until Pesanin has it the reservation can't be printed (the print worker only takes PROCESSED + tracking number).
 * Orders had a 2-minute filler (shopee:fill-tracking) but reservations had none, so their labels only arrived once
 * Shopee already marked them SHIPPED — too late to print.
 */
class BookingTracking
{
    /**
     * Ask Shopee (concurrently) for the tracking numbers of these PROCESSED reservations that still have none.
     *
     * @param  Collection<int, ShopeeBooking>  $bookings
     * @return array{filled: int, failed: int}
     */
    public static function fill(Collection $bookings, int $concurrency = 6): array
    {
        $todo = $bookings->filter(fn (ShopeeBooking $b) => $b->booking_status === 'PROCESSED' && ! $b->tracking_number);
        if ($todo->isEmpty()) {
            return ['filled' => 0, 'failed' => 0];
        }
        $shops = MarketplaceShop::whereIn('id', $todo->pluck('marketplace_shop_id')->unique())
            ->where('status', 'active')->where('is_demo', false)->get()->keyBy('id');
        $empty = fn ($q) => $q->whereNull('tracking_number')->orWhere('tracking_number', '');
        $api = new ShopeeClient;
        $filled = 0;
        $failed = 0;
        foreach ($todo->filter(fn ($b) => $shops->has($b->marketplace_shop_id))->chunk(60) as $chunk) {
            $specs = $chunk->map(fn ($b) => [
                'key' => $b->id, 'shop' => $shops[$b->marketplace_shop_id], 'method' => 'GET',
                'path' => '/api/v2/logistics/get_booking_tracking_number', 'data' => ['booking_sn' => $b->booking_sn],
            ])->values()->all();
            foreach ($api->poolRequests($specs, false, $concurrency) as $id => $res) {
                $tn = $res['ok'] ? (string) ($res['data']['response']['tracking_number'] ?? '') : '';
                if ($tn === '') {
                    $failed += $res['ok'] ? 0 : 1;

                    continue;
                }
                $n = ShopeeBooking::whereKey($id)->where($empty)->update(['tracking_number' => $tn]);
                $filled += $n;
                if ($n) {
                    $chunk->firstWhere('id', $id)?->setAttribute('tracking_number', $tn);
                }
            }
        }

        return ['filled' => $filled, 'failed' => $failed];
    }

    /** Every PROCESSED reservation without a tracking number (newest first), for the scheduled filler. */
    public static function waiting(int $days = 7, int $limit = 2000): Collection
    {
        return ShopeeBooking::where('booking_status', 'PROCESSED')
            ->where(fn ($q) => $q->whereNull('tracking_number')->orWhere('tracking_number', ''))
            ->where('updated_at', '>=', now()->subDays($days))
            ->orderByDesc('id')->limit($limit)
            ->get(['id', 'marketplace_shop_id', 'booking_sn', 'booking_status', 'tracking_number']);
    }
}

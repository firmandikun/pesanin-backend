<?php

namespace App\Support\Shopee;

use App\Models\MarketplaceShop;
use Illuminate\Support\Collection;

/**
 * Downloads Shopee air waybill PDFs (orders or "Pengiriman Kilat" reservations) for ONE shop and ONE courier,
 * as Shopee requires. Shared by the manual print and the scheduled Telegram send. Throws ShopeeException.
 */
class ShopeeAwb
{
    public function __construct(private ShopeeClient $api = new ShopeeClient) {}

    /** @param  Collection  $orders  orders with tracking_number and external_order_sn */
    public function orders(MarketplaceShop $shop, Collection $orders): string
    {
        $sns = $orders->pluck('external_order_sn')->all();
        $this->api->createShippingDocument($shop, $orders->pluck('tracking_number', 'external_order_sn')->all());
        $this->wait(fn () => $this->api->shippingDocumentResult($shop, $sns));

        return $this->api->downloadShippingDocument($shop, $sns);
    }

    /** @param  Collection  $bookings  bookings with tracking_number and booking_sn */
    public function bookings(MarketplaceShop $shop, Collection $bookings): string
    {
        $sns = $bookings->pluck('booking_sn')->all();
        $this->api->createBookingShippingDocument($shop, $bookings->pluck('tracking_number', 'booking_sn')->all());
        $this->wait(fn () => $this->api->bookingShippingDocumentResult($shop, $sns));

        return $this->api->downloadBookingShippingDocument($shop, $sns);
    }

    /** Shopee builds the document asynchronously; a batch of 50 can take well over 5 s. Stops as soon as it is ready. */
    /* Two-step use for big batches: ask Shopee to build every document first (it works on them in parallel),
       then wait for and download each one. */

    public function startOrders(MarketplaceShop $shop, Collection $orders): void
    {
        $this->api->createShippingDocument($shop, $orders->pluck('tracking_number', 'external_order_sn')->all());
    }

    public function finishOrders(MarketplaceShop $shop, Collection $orders): string
    {
        $sns = $orders->pluck('external_order_sn')->all();
        $this->wait(fn () => $this->api->shippingDocumentResult($shop, $sns));

        return $this->api->downloadShippingDocument($shop, $sns);
    }

    public function startBookings(MarketplaceShop $shop, Collection $bookings): void
    {
        $this->api->createBookingShippingDocument($shop, $bookings->pluck('tracking_number', 'booking_sn')->all());
    }

    public function finishBookings(MarketplaceShop $shop, Collection $bookings): string
    {
        $sns = $bookings->pluck('booking_sn')->all();
        $this->wait(fn () => $this->api->bookingShippingDocumentResult($shop, $sns));

        return $this->api->downloadBookingShippingDocument($shop, $sns);
    }

    private function wait(callable $result): void
    {
        // Up to ~45 s with growing pauses (this path can run inside a web request): on big sale days (12.12) Shopee builds labels slowly.
        $deadline = microtime(true) + 45;
        for ($i = 1; ; $i++) {
            if (! collect($result())->where('status', 'PROCESSING')->count()) {
                return;
            }
            if (microtime(true) >= $deadline) {
                throw new ShopeeException('Resi masih diproses Shopee, cetak ulang pesanan ini beberapa menit lagi.');
            }
            usleep(min(5_000_000, 800_000 * $i));
        }
    }
}

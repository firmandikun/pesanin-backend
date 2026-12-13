<?php

namespace App\Support\Shopee;

use App\Models\Order;
use App\Models\ShopeeBooking;
use Illuminate\Support\Facades\Cache;

/**
 * Arranges shipment for a single READY_TO_SHIP Shopee order or Pengiriman Kilat reservation (booking).
 * Shared by the manual "Atur Pengiriman" action and the background auto-arrange (OrderAutomation).
 */
class ShopeeShipper
{
    public function __construct(private ShopeeClient $api = new ShopeeClient) {}

    public const ADVANCE = 'pesanan Advance Fulfilment dikirim oleh Shopee, tidak perlu atur pengiriman';

    /**
     * Advance Fulfilment / Shopee-fulfilled orders cannot be arranged by the seller: every ship_order for them fails
     * and lowers the app's ship_order success rate (Shopee Open Platform requires > 90%). Orders already marked are
     * skipped; the others (the Go sync does not set the mark) are checked with one get_order_detail per 50 orders
     * of a shop and marked when Shopee says fulfilled_by_shopee. A failed check lets the order through as before.
     *
     * @param  iterable<Order>  $orders
     * @return array<int, bool> by order id: true = Shopee ships it, do not arrange
     */
    private function shopeeFulfilled(iterable $orders): array
    {
        $out = [];
        $check = [];
        foreach ($orders as $o) {
            $out[$o->id] = (bool) $o->shopee_auto_ship;
            if (! $o->shopee_auto_ship && $o->external_order_sn && ! $o->marketplaceShop?->is_demo) {
                $check[$o->marketplace_shop_id][] = $o;
            }
        }
        foreach ($check as $group) {
            $shop = $group[0]->marketplaceShop;
            foreach (array_chunk($group, 50) as $chunk) {
                try {
                    $flags = collect($this->api->orderDetail($shop, array_map(fn ($o) => $o->external_order_sn, $chunk)))
                        ->mapWithKeys(fn ($d) => [$d['order_sn'] ?? '' => $d['fulfillment_flag'] ?? '']);
                } catch (\Throwable) {
                    continue;
                }
                foreach ($chunk as $o) {
                    if (($flags[$o->external_order_sn] ?? '') === 'fulfilled_by_shopee') {
                        $o->update(['shopee_auto_ship' => true]);
                        $out[$o->id] = true;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param  array  $opts  method ('auto'|'pickup'|'dropoff'|'non_integrated'), and optional
     *                       pickup_time_id, branch_id, slug, sender_real_name, tracking_number.
     * @return array{ok: bool, error: ?string}
     */
    public function arrange(Order $order, array $opts = []): array
    {
        if ($this->shopeeFulfilled([$order])[$order->id] ?? false) {
            return ['ok' => false, 'error' => self::ADVANCE];
        }
        if ($order->external_status === 'PENDING') {
            return ['ok' => false, 'error' => 'pesanan masih Tertunda (sedang ditinjau Shopee), atur pengiriman setelah Shopee melepasnya'];
        }
        if (! in_array($order->external_status, ['READY_TO_SHIP', 'IN_CANCEL'], true)) {
            return ['ok' => false, 'error' => 'bukan pesanan siap kirim ('.$order->external_status.')'];
        }
        $shop = $order->marketplaceShop;
        // Sample shop: simulate what Shopee does (PROCESSED + tracking number issued).
        if ($shop->is_demo) {
            $order->update(['external_status' => 'PROCESSED', 'status' => 'processing', 'tracking_number' => 'SPXID0'.random_int(40000000, 49999999)]);

            return ['ok' => true, 'error' => null];
        }
        try {
            if ($order->external_status === 'IN_CANCEL') {
                try {
                    $this->api->handleBuyerCancellation($shop, $order->external_order_sn, 'REJECT');
                } catch (ShopeeException) {
                    // If Shopee allows shipping directly or already cleared IN_CANCEL, proceed to ship_order.
                }
            }
            $param = Cache::get("shopee:ship_param:{$shop->id}:{$order->external_order_sn}")
                ?? ($order->courier ? Cache::get("shopee:ship_param_courier:{$shop->id}:{$order->courier}") : null)
                ?? $this->api->shippingParameter($shop, $order->external_order_sn);
            $needed = $param['info_needed'] ?? [];
            $use = $this->pickMethod($opts['method'] ?? 'auto', $needed);
            if (! array_key_exists($use, $needed)) {
                throw new ShopeeException(match ($use) {
                    'pickup' => 'ekspedisi ini tidak bisa dijemput, pilih drop-off',
                    'dropoff' => 'ekspedisi ini tidak bisa drop-off, pilih pickup',
                    default => 'metode pengiriman tidak tersedia',
                });
            }
            $this->api->shipOrder($shop, $order->external_order_sn, [$use => $this->methodBody($use, (array) $needed[$use], $param, $opts)]);
            ShopeeSync::markArranged($order);
            try {
                if ($tn = $this->api->trackingNumber($shop, $order->external_order_sn)) {
                    $order->update(['tracking_number' => $tn]);
                }
            } catch (ShopeeException) {
                // issued asynchronously; refreshAwb / next sync picks it up
            }

            return ['ok' => true, 'error' => null];
        } catch (ShopeeException $e) {
            // Shopee rejects manual arranging for Advance Fulfilment / Shopee-fulfilled orders; remember so neither the
            // UI nor the automation keep trying (Shopee issues the AWB automatically).
            if (preg_match('/manually arrange|advance fulfil/i', $e->getMessage())) {
                $order->update(['shopee_auto_ship' => true]);
            }

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * "Atur pengiriman" for many orders with Shopee's mass API: one get_mass_shipping_parameter + one mass_ship_order
     * + one get_mass_tracking_number per group of up to 50 single-package orders on the same courier channel, instead of
     * three calls per order. Anything the mass path can't take (buyer cancel request, split parcels, own resi numbers,
     * a package Shopee refused, or the mass API itself failing) goes through arrange() one by one as before.
     *
     * @param  list<array{0: Order, 1: array}>  $items  [order, opts] — opts as for arrange()
     * @return array<int, array{ok: bool, error: ?string}> by order id
     */
    public function arrangeMany(array $items): array
    {
        $results = [];
        $single = [];
        $byShop = [];
        $fulfilled = $this->shopeeFulfilled(array_column($items, 0));
        foreach ($items as [$order, $opts]) {
            if ($fulfilled[$order->id] ?? false) {
                $results[$order->id] = ['ok' => false, 'error' => self::ADVANCE];

                continue;
            }
            $simple = $order->external_status === 'READY_TO_SHIP' && ! $order->marketplaceShop->is_demo
                && ($opts['method'] ?? 'auto') !== 'non_integrated' && empty($opts['tracking_number']);
            if ($simple) {
                $byShop[$order->marketplace_shop_id][] = [$order, $opts];
            } else {
                $single[] = [$order, $opts];
            }
        }

        foreach ($byShop as $group) {
            $shop = $group[0][0]->marketplaceShop;
            // Package number, courier channel and warehouse of each order: Shopee's "to process" package list first
            // (one call per 50 parcels, includes product_location_id), order detail for anything it didn't list.
            $pkg = [];
            try {
                $wanted = array_flip(array_map(fn ($g) => $g[0]->external_order_sn, $group));
                $bySn = collect($this->api->packagesToProcess($shop)['packages'])->filter(fn ($p) => isset($wanted[$p['order_sn']]))->groupBy('order_sn');
                foreach ($bySn as $sn => $list) {
                    if ($list->count() === 1) { // split parcels go through arrange() one by one
                        $pkg[$sn] = ['number' => $list[0]['package_number'], 'channel' => $list[0]['channel'], 'location' => $list[0]['location']];
                    }
                }
            } catch (ShopeeException) {
                // fall back to order detail below
            }
            try {
                $missing = array_values(array_filter(array_map(fn ($g) => $g[0]->external_order_sn, $group), fn ($sn) => ! isset($pkg[$sn])));
                foreach (array_chunk($missing, 50) as $sns) {
                    foreach ($this->api->orderDetail($shop, $sns) as $d) {
                        $list = $d['package_list'] ?? [];
                        if (count($list) === 1 && ! empty($list[0]['package_number'])) {
                            $pkg[$d['order_sn']] = ['number' => (string) $list[0]['package_number'], 'channel' => (int) ($list[0]['logistics_channel_id'] ?? 0) ?: null, 'location' => null];
                        }
                    }
                }
            } catch (ShopeeException) {
                // those orders go one by one
            }
            // Same channel + same chosen method/slot/branch → one mass call.
            $batches = [];
            foreach ($group as [$order, $opts]) {
                $p = $pkg[$order->external_order_sn] ?? null;
                if (! $p) {
                    $single[] = [$order, $opts];

                    continue;
                }
                $key = implode('|', [$p['channel'], $p['location'] ?? '', $opts['method'] ?? 'auto', $opts['pickup_time_id'] ?? '', $opts['branch_id'] ?? '', $opts['slug'] ?? '', $opts['sender_real_name'] ?? '']);
                $batches[$key][] = [$order, $opts, $p];
            }
            foreach ($batches as $batch) {
                foreach (array_chunk($batch, 50) as $chunk) {
                    $this->massChunk($shop, $chunk, $results, $single);
                }
            }
        }

        foreach ($single as [$order, $opts]) {
            $results[$order->id] = $this->arrange($order, $opts);
        }

        return $results;
    }

    /** One mass_ship_order call; refused packages fall back to arrange() for a precise error or a second chance. */
    private function massChunk($shop, array $chunk, array &$results, array &$single): void
    {
        [$order0, $opts0, $p0] = $chunk[0];
        $numbers = array_map(fn ($c) => $c[2]['number'], $chunk);
        try {
            $param = $this->api->massShippingParameter($shop, $numbers, $p0['channel'], $p0['location'] ?? null);
            $needed = $param['info_needed'] ?? [];
            $use = $this->pickMethod($opts0['method'] ?? 'auto', $needed);
            if (! array_key_exists($use, $needed)) {
                throw new ShopeeException('metode pengiriman tidak tersedia untuk kirim massal');
            }
            $r = $this->api->massShipOrder($shop, $numbers, [$use => $this->methodBody($use, (array) $needed[$use], $param, $opts0)], $p0['channel'], $p0['location'] ?? null);
        } catch (ShopeeException) {
            foreach ($chunk as [$o, $opts]) {
                $single[] = [$o, $opts];
            }

            return;
        }
        $ok = [];
        foreach ($chunk as [$o, $opts, $p]) {
            if (in_array($p['number'], $r['success'], true)) {
                ShopeeSync::markArranged($o);
                $results[$o->id] = ['ok' => true, 'error' => null];
                $ok[$p['number']] = $o;
            } else {
                $single[] = [$o, $opts];
            }
        }
        if ($ok) {
            try {
                foreach ($this->api->massTrackingNumber($shop, array_keys($ok)) as $number => $tn) {
                    $ok[$number]->update(['tracking_number' => $tn]);
                }
            } catch (ShopeeException) {
                // issued asynchronously; refreshAwb / next sync picks it up
            }
        }
    }

    /**
     * Arrange shipment for a READY_TO_SHIP "Pengiriman Kilat" reservation (Shopee booking).
     *
     * @return array{ok: bool, error: ?string}
     */
    public function arrangeBooking(ShopeeBooking $booking, array $opts = []): array
    {
        if ($booking->booking_status !== 'READY_TO_SHIP') {
            return ['ok' => false, 'error' => 'bukan reservasi siap kirim ('.$booking->booking_status.')'];
        }
        $shop = $booking->marketplaceShop;
        if ($shop->is_demo) {
            $booking->update(['booking_status' => 'PROCESSED', 'tracking_number' => 'SPXID0'.random_int(40000000, 49999999)]);

            return ['ok' => true, 'error' => null];
        }
        try {
            $param = Cache::get("shopee:bk_ship_param:{$shop->id}:{$booking->booking_sn}")
                ?? ($booking->shipping_carrier ? Cache::get("shopee:bk_ship_param_courier:{$shop->id}:{$booking->shipping_carrier}") : null)
                ?? $this->api->bookingShippingParameter($shop, $booking->booking_sn);
            $needed = $param['info_needed'] ?? [];
            $use = $this->pickMethod($opts['method'] ?? 'auto', $needed);
            if (! array_key_exists($use, $needed)) {
                throw new ShopeeException(match ($use) {
                    'pickup' => 'ekspedisi ini tidak bisa dijemput, pilih drop-off',
                    'dropoff' => 'ekspedisi ini tidak bisa drop-off, pilih pickup',
                    default => 'metode pengiriman tidak tersedia',
                });
            }
            $this->api->shipBooking($shop, $booking->booking_sn, [$use => $this->methodBody($use, (array) $needed[$use], $param, $opts)]);
            ShopeeSync::markBookingArranged($booking);
            try {
                if ($tn = $this->api->bookingTrackingNumber($shop, $booking->booking_sn)) {
                    $booking->update(['tracking_number' => $tn]);
                }
            } catch (ShopeeException) {
                // issued asynchronously; refreshAwb / next sync picks it up
            }

            return ['ok' => true, 'error' => null];
        } catch (ShopeeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** Honour an explicit method; "auto" prefers pickup (courier comes), then drop-off. */
    private function pickMethod(string $pref, array $needed): string
    {
        if (in_array($pref, ['pickup', 'dropoff', 'non_integrated'], true)) {
            return $pref;
        }

        return array_key_exists('pickup', $needed) ? 'pickup' : (array_key_exists('dropoff', $needed) ? 'dropoff' : 'pickup');
    }

    /** ship_order body for one method, filled with only the fields Shopee listed in info_needed. */
    private function methodBody(string $method, array $fields, array $param, array $item): object
    {
        if ($method === 'pickup') {
            return (object) $this->pickup($param['pickup']['address_list'] ?? [], $item['pickup_time_id'] ?? null);
        }
        $body = [];
        foreach ($fields as $field) {
            $value = match ($field) {
                'branch_id' => $item['branch_id'] ?? ($param['dropoff']['branch_list'][0]['branch_id'] ?? null),
                'slug' => $item['slug'] ?? ($param['dropoff']['slug_list'][0]['slug'] ?? null),
                'sender_real_name' => $item['sender_real_name'] ?? null,
                'tracking_no', 'tracking_number' => $item['tracking_number'] ?? null,
                default => null,
            };
            if ($value === null || $value === '') {
                throw new ShopeeException(match ($field) {
                    'branch_id' => 'pilih counter drop-off',
                    'sender_real_name' => 'isi nama pengirim untuk drop-off',
                    'tracking_no', 'tracking_number' => 'isi nomor resi dari ekspedisi',
                    default => "data {$field} wajib diisi",
                });
            }
            $body[$field === 'tracking_no' ? 'tracking_number' : $field] = $value;
        }

        return (object) $body;
    }

    private function pickup(array $addresses, ?string $timeId = null): array
    {
        if (! $addresses) {
            throw new ShopeeException('alamat pickup toko belum diatur di Shopee Seller Centre');
        }
        $addr = collect($addresses)->first(fn ($a) => in_array('pickup_address', $a['address_flag'] ?? [], true)) ?? $addresses[0];
        $slots = collect($addr['time_slot_list'] ?? []);
        $slot = $slots->first(fn ($t) => (string) $t['pickup_time_id'] === (string) $timeId) ?? $slots->first();

        return ['address_id' => $addr['address_id'], 'pickup_time_id' => $slot['pickup_time_id'] ?? null];
    }
}

<?php

namespace App\Support\Shopee;

use App\Models\MarketplaceShop;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;

/**
 * Thin Shopee Open Platform v2 client.
 * Signing: HMAC-SHA256(partner_id . path . timestamp [. access_token . shop_id], partner_key).
 */
class ShopeeClient
{
    private int $partnerId;

    private string $partnerKey;

    private string $host;

    public function __construct()
    {
        $this->partnerId = (int) config('services.shopee.partner_id');
        $this->partnerKey = (string) config('services.shopee.partner_key');
        $this->host = (string) config('services.shopee.host');
    }

    public static function configured(): bool
    {
        return config('services.shopee.partner_id') && config('services.shopee.partner_key');
    }

    public function sign(string $path, int $timestamp, ?string $accessToken = null, ?int $shopId = null): string
    {
        $base = $this->partnerId.$path.$timestamp.($accessToken ?? '').($shopId ?? '');

        return hash_hmac('sha256', $base, $this->partnerKey);
    }

    /** URL the seller opens to authorise one of their shops for this app. */
    public function authUrl(string $state): string
    {
        $path = '/api/v2/shop/auth_partner';
        $ts = time();
        $redirect = config('services.shopee.redirect').'?state='.urlencode($state);

        return $this->host.$path.'?'.http_build_query([
            'partner_id' => $this->partnerId, 'timestamp' => $ts, 'sign' => $this->sign($path, $ts), 'redirect' => $redirect,
        ]);
    }

    public function getToken(string $code, int $shopId): array
    {
        return $this->publicPost('/api/v2/auth/token/get', ['code' => $code, 'shop_id' => $shopId, 'partner_id' => $this->partnerId]);
    }

    public function refreshToken(string $refreshToken, int $shopId): array
    {
        return $this->publicPost('/api/v2/auth/access_token/get', ['refresh_token' => $refreshToken, 'shop_id' => $shopId, 'partner_id' => $this->partnerId]);
    }

    /**
     * Live Push messages Shopee could not deliver in the last 3 days and nobody confirmed yet (earliest 100 per call).
     * @return array{messages: list<array{shop_id: ?int, code: int, timestamp: int, payload: array}>, has_next: bool, last_message_id: ?int}
     */
    public function lostPushMessages(): array
    {
        $r = $this->partnerGet('/api/v2/push/get_lost_push_message')['response'] ?? [];
        $messages = [];
        foreach ($r['push_message_list'] ?? [] as $m) {
            $payload = is_string($m['data'] ?? null) ? json_decode($m['data'], true) : ($m['data'] ?? null);
            $messages[] = [
                'shop_id' => isset($m['shop_id']) ? (int) $m['shop_id'] : null, 'code' => (int) ($m['code'] ?? 0),
                'timestamp' => (int) ($m['timestamp'] ?? 0), 'payload' => is_array($payload) ? $payload : [],
            ];
        }

        return ['messages' => $messages, 'has_next' => (bool) ($r['has_next_page'] ?? false), 'last_message_id' => isset($r['last_message_id']) ? (int) $r['last_message_id'] : null];
    }

    /** Tell Shopee every lost message up to $lastMessageId has been stored, so it stops returning them. */
    public function confirmLostPush(int $lastMessageId): void
    {
        $this->partnerPost('/api/v2/push/confirm_consumed_lost_push_message', ['last_message_id' => $lastMessageId]);
    }

    /** Verify a Live Push call: Authorization = HMAC-SHA256(url|body, partner_key). */
    public function verifyPush(string $url, string $body, ?string $authorization): bool
    {
        // Live Push is signed with its own "Live Push Partner Key" (console → Push Mechanism); fall back to the API partner key.
        $key = (string) (config('services.shopee.push_key') ?: $this->partnerKey);

        return $authorization !== null && $key !== '' && hash_equals(hash_hmac('sha256', $url.'|'.$body, $key), $authorization);
    }

    // ── Shop-level API ──────────────────────────────────────────────

    public function shopInfo(MarketplaceShop $shop): array
    {
        return $this->get($shop, '/api/v2/shop/get_shop_info');
    }

    public function itemList(MarketplaceShop $shop, int $offset, int $pageSize = 100): array
    {
        return $this->get($shop, '/api/v2/product/get_item_list', [
            'offset' => $offset, 'page_size' => $pageSize, 'item_status' => ['NORMAL', 'UNLIST'],
        ])['response'] ?? [];
    }

    /* ---------- Kesehatan akun (v2.account_health) ---------- */

    public function shopPerformance(MarketplaceShop $shop): array
    {
        return $this->get($shop, '/api/v2/account_health/get_shop_performance')['response'] ?? [];
    }

    /** Penalty point records of the current quarter (all pages, up to 500). */
    public function penaltyPoints(MarketplaceShop $shop): array
    {
        return $this->pages($shop, '/api/v2/account_health/get_penalty_point_history', 'penalty_point_list');
    }

    public function lateOrders(MarketplaceShop $shop): array
    {
        return $this->pages($shop, '/api/v2/account_health/get_late_orders', 'late_order_list');
    }

    public function listingsWithIssues(MarketplaceShop $shop): array
    {
        return $this->pages($shop, '/api/v2/account_health/get_listings_with_issues', 'listing_list');
    }

    /** page_no / page_size lists of account_health, read until total_count (max 5 pages of 100). */
    private function pages(MarketplaceShop $shop, string $path, string $key): array
    {
        $out = [];
        for ($page = 1; $page <= 5; $page++) {
            $r = $this->get($shop, $path, ['page_no' => $page, 'page_size' => 100])['response'] ?? [];
            $out = [...$out, ...($r[$key] ?? [])];
            if (count($out) >= (int) ($r['total_count'] ?? 0) || empty($r[$key])) {
                break;
            }
        }

        return $out;
    }

    /* ---------- Ulasan pembeli (v2.product.get_comment / reply_comment) ---------- */

    /** One page of the shop's product reviews, newest first. */
    public function comments(MarketplaceShop $shop, string $cursor = '', int $pageSize = 100, ?int $itemId = null): array
    {
        return $this->get($shop, '/api/v2/product/get_comment', array_filter(['cursor' => $cursor, 'page_size' => $pageSize, 'item_id' => $itemId], fn ($v) => $v !== null))['response'] ?? [];
    }

    /**
     * Reply to reviews. @param array<int|string,string> $replies comment_id => text (≤ 100)
     * @return array<string,string> comment_id => Shopee's reason, for the replies it refused
     */
    public function replyComments(MarketplaceShop $shop, array $replies): array
    {
        $res = $this->post($shop, '/api/v2/product/reply_comment', [
            'comment_list' => collect($replies)->map(fn ($text, $id) => ['comment_id' => (int) $id, 'comment' => $text])->values()->all(),
        ]);

        return collect($res['response']['result_list'] ?? [])->filter(fn ($r) => ! empty($r['fail_error']))
            ->mapWithKeys(fn ($r) => [(string) $r['comment_id'] => (string) ($r['fail_message'] ?: $r['fail_error'])])->all();
    }

    /** @param int[] $itemIds up to 50 */
    public function itemBaseInfo(MarketplaceShop $shop, array $itemIds): array
    {
        return $this->get($shop, '/api/v2/product/get_item_base_info', ['item_id_list' => implode(',', $itemIds)])['response']['item_list'] ?? [];
    }

    /** Views, likes, units sold, rating and review count per product. @param int[] $itemIds up to 50 */
    public function itemExtraInfo(MarketplaceShop $shop, array $itemIds): array
    {
        return $this->get($shop, '/api/v2/product/get_item_extra_info', ['item_id_list' => implode(',', $itemIds)])['response']['item_list'] ?? [];
    }

    /** "Naikkan Produk": up to 5 items at a time, each stays boosted 4 hours. @return array<int, string> failed item_id => reason */
    public function boostItems(MarketplaceShop $shop, array $itemIds): array
    {
        $res = $this->post($shop, '/api/v2/product/boost_item', ['item_id_list' => array_values(array_map('intval', $itemIds))]);

        return collect($res['response']['failure_list'] ?? [])->mapWithKeys(fn ($f) => [(int) ($f['item_id'] ?? 0) => (string) ($f['failed_reason'] ?? 'ditolak Shopee')])->all();
    }

    /** Items boosted right now. @return array<int, int> item_id => seconds left */
    public function boostedList(MarketplaceShop $shop): array
    {
        return collect($this->get($shop, '/api/v2/product/get_boosted_list')['response']['item_list'] ?? [])
            ->mapWithKeys(fn ($i) => [(int) $i['item_id'] => (int) ($i['cool_down_second'] ?? 0)])->all();
    }

    /** @param array<int, int> $prices model_id (0 = no variations) => original price @return array<int, string> failed model_id => reason */
    public function updatePrice(MarketplaceShop $shop, int $itemId, array $prices): array
    {
        $res = $this->post($shop, '/api/v2/product/update_price', [
            'item_id' => $itemId,
            'price_list' => collect($prices)->map(fn ($p, $m) => array_filter(['model_id' => (int) $m ?: null, 'original_price' => (float) $p], fn ($v) => $v !== null))->values()->all(),
        ]);

        return collect($res['response']['failure_list'] ?? [])->mapWithKeys(fn ($f) => [(int) ($f['model_id'] ?? 0) => (string) ($f['failed_reason'] ?? 'ditolak Shopee')])->all();
    }

    public function updateItem(MarketplaceShop $shop, int $itemId, array $fields): array
    {
        return $this->post($shop, '/api/v2/product/update_item', ['item_id' => $itemId] + $fields)['response'] ?? [];
    }

    /** @param array<int, bool> $items item_id => true to hide (arsip), false to show again @return array<int, string> failed item_id => reason */
    public function unlistItems(MarketplaceShop $shop, array $items): array
    {
        $res = $this->post($shop, '/api/v2/product/unlist_item', [
            'item_list' => collect($items)->map(fn ($u, $id) => ['item_id' => (int) $id, 'unlist' => (bool) $u])->values()->all(),
        ]);

        return collect($res['response']['failure_list'] ?? [])->mapWithKeys(fn ($f) => [(int) ($f['item_id'] ?? 0) => (string) ($f['failed_reason'] ?? 'ditolak Shopee')])->all();
    }

    /**
     * Promotions an item is in now or soon (Shopee campaigns, flash sale, discounts…), per model.
     * @param int[] $itemIds up to 50 @return array<int, list<array>> item_id => promotions
     */
    public function itemPromotions(MarketplaceShop $shop, array $itemIds): array
    {
        $r = $this->get($shop, '/api/v2/product/get_item_promotion', ['item_id_list' => implode(',', array_map('intval', $itemIds))])['response'] ?? [];

        return collect($r['success_list'] ?? [])->mapWithKeys(fn ($s) => [(int) $s['item_id'] => array_values($s['promotion'] ?? [])])->all();
    }

    /** Delete a product from the Shopee shop for good (Shopee refuses items with ongoing orders or promotions). */
    public function deleteItem(MarketplaceShop $shop, int $itemId): void
    {
        $this->post($shop, '/api/v2/product/delete_item', ['item_id' => $itemId]);
    }

    public function deleteModel(MarketplaceShop $shop, int $itemId, int $modelId): void
    {
        $this->post($shop, '/api/v2/product/delete_model', ['item_id' => $itemId, 'model_id' => $modelId]);
    }

    /** @param list<array{tier_index: int[], original_price: float, seller_stock: array, model_sku?: string}> $models */
    public function addModels(MarketplaceShop $shop, int $itemId, array $models): array
    {
        return $this->post($shop, '/api/v2/product/add_model', ['item_id' => $itemId, 'model_list' => $models])['response']['model'] ?? [];
    }

    /**
     * Replace the item's variation tiers (standardise format; variation_id / option_id 0 = seller-defined)
     * and map every existing model to its tier_index.
     */
    public function updateTierVariation(MarketplaceShop $shop, int $itemId, array $tiers, array $modelList): void
    {
        $this->post($shop, '/api/v2/product/update_tier_variation', ['item_id' => $itemId, 'standardise_tier_variation' => $tiers, 'model_list' => $modelList]);
    }

    public function modelList(MarketplaceShop $shop, int $itemId): array
    {
        return $this->get($shop, '/api/v2/product/get_model_list', ['item_id' => $itemId])['response'] ?? [];
    }

    public function updateStock(MarketplaceShop $shop, int $itemId, int $modelId, int $stock): array
    {
        return $this->post($shop, '/api/v2/product/update_stock', [
            'item_id' => $itemId,
            'stock_list' => [['model_id' => $modelId, 'seller_stock' => [['stock' => $stock]]]],
        ]);
    }

    /**
     * Set the stock of several models of one item in one call. @param array<int,int> $stocks model_id => stock
     * @return array<int,string> model_id => Shopee's reason, for the models it refused (empty = all set)
     */
    public function updateStocks(MarketplaceShop $shop, int $itemId, array $stocks): array
    {
        $res = $this->post($shop, '/api/v2/product/update_stock', [
            'item_id' => $itemId,
            'stock_list' => collect($stocks)->map(fn ($stock, $modelId) => ['model_id' => (int) $modelId, 'seller_stock' => [['stock' => max(0, (int) $stock)]]])->values()->all(),
        ]);

        return collect($res['response']['failure_list'] ?? [])->mapWithKeys(fn ($f) => [(int) ($f['model_id'] ?? 0) => (string) ($f['failed_reason'] ?? 'ditolak Shopee')])->all();
    }

    public function orderList(MarketplaceShop $shop, int $from, int $to, string $cursor = '', string $field = 'create_time', ?string $status = null): array
    {
        return $this->get($shop, '/api/v2/order/get_order_list', array_filter([
            'time_range_field' => $field, 'time_from' => $from, 'time_to' => $to, 'page_size' => 100, 'cursor' => $cursor,
            'order_status' => $status, 'response_optional_fields' => 'order_status',
        ], fn ($v) => $v !== null))['response'] ?? [];
    }

    /** Shopee "Pengiriman Kilat" reservations (bookings). Same windowing rules as orders (≤ 15 days). */
    public function bookingList(MarketplaceShop $shop, int $from, int $to, string $cursor = '', string $field = 'create_time', ?string $status = null): array
    {
        return $this->get($shop, '/api/v2/order/get_booking_list', array_filter([
            'time_range_field' => $field, 'time_from' => $from, 'time_to' => $to, 'page_size' => 100, 'cursor' => $cursor,
            'booking_status' => $status,
        ], fn ($v) => $v !== null))['response'] ?? [];
    }

    /** Return / refund requests created in [from, to] (≤ 15 days). page_no starts at 0. */
    public function returnList(MarketplaceShop $shop, int $from, int $to, int $pageNo = 0): array
    {
        return $this->get($shop, '/api/v2/returns/get_return_list', [
            'page_no' => $pageNo, 'page_size' => 100, 'create_time_from' => $from, 'create_time_to' => $to,
        ])['response'] ?? [];
    }

    /** @param string[] $bookingSns up to 50 */
    public function bookingDetail(MarketplaceShop $shop, array $bookingSns): array
    {
        return $this->get($shop, '/api/v2/order/get_booking_detail', [
            'booking_sn_list' => implode(',', $bookingSns),
            'response_optional_fields' => 'item_list,shipping_carrier,cancel_by,cancel_reason,fulfillment_flag,pickup_done_time',
        ])['response']['booking_list'] ?? [];
    }

    public function bookingTrackingNumber(MarketplaceShop $shop, string $bookingSn): ?string
    {
        return $this->get($shop, '/api/v2/logistics/get_booking_tracking_number', ['booking_sn' => $bookingSn])['response']['tracking_number'] ?? null;
    }

    /** @param string[] $orderSns up to 50 */
    public function orderDetail(MarketplaceShop $shop, array $orderSns): array
    {
        return $this->get($shop, '/api/v2/order/get_order_detail', [
            'order_sn_list' => implode(',', $orderSns),
            // Report Shopee's "Tertunda" orders (still under Shopee review) as PENDING instead of READY_TO_SHIP,
            // so they are not arranged until Shopee releases them.
            'request_order_status_pending' => 'true',
            'response_optional_fields' => 'buyer_user_id,pending_terms,buyer_username,recipient_address,item_list,total_amount,shipping_carrier,checkout_shipping_carrier,payment_method,estimated_shipping_fee,actual_shipping_fee,pay_time,package_list,cod,cancel_reason,buyer_cancel_reason,fulfillment_flag',
        ])['response']['order_list'] ?? [];
    }

    /** Seller wallet transactions; each carries the wallet's `current_balance` right after it. Range ≤ 15 days. */
    public function walletTransactions(MarketplaceShop $shop, int $pageSize = 20, ?int $from = null, ?int $to = null): array
    {
        $params = array_filter(['page_no' => 0, 'page_size' => $pageSize, 'create_time_from' => $from, 'create_time_to' => $to], fn ($v) => $v !== null);

        return $this->get($shop, '/api/v2/payment/get_wallet_transaction_list', $params)['response']['transaction_list'] ?? [];
    }

    /** Seller Centre's "Income Overview": pending_amount (not yet released) and released_amount. */
    public function incomeOverview(MarketplaceShop $shop): array
    {
        $r = $this->get($shop, '/api/v2/payment/get_income_overview');

        return $r['response']['total_income'] ?? $r['total_income'] ?? [];
    }

    public function escrowDetail(MarketplaceShop $shop, string $orderSn): array
    {
        return $this->get($shop, '/api/v2/payment/get_escrow_detail', ['order_sn' => $orderSn])['response'] ?? [];
    }

    public function shippingParameter(MarketplaceShop $shop, string $orderSn): array
    {
        return $this->get($shop, '/api/v2/logistics/get_shipping_parameter', ['order_sn' => $orderSn])['response'] ?? [];
    }

    public function shipOrder(MarketplaceShop $shop, string $orderSn, array $method): array
    {
        return $this->post($shop, '/api/v2/logistics/ship_order', ['order_sn' => $orderSn] + $method);
    }

    // ── Kirim massal (v2.logistics mass_*) ─────────────────────────
    // Up to 50 packages per call, all on the same logistics_channel_id (and product_location_id).

    /** @param string[] $packageNumbers */
    public function massShippingParameter(MarketplaceShop $shop, array $packageNumbers, ?int $channelId = null, ?string $locationId = null): array
    {
        return $this->post($shop, '/api/v2/logistics/get_mass_shipping_parameter', array_filter([
            'package_list' => array_map(fn ($p) => ['package_number' => (string) $p], array_values($packageNumbers)),
            'logistics_channel_id' => $channelId, 'product_location_id' => $locationId ?: null,
        ], fn ($v) => $v !== null))['response'] ?? [];
    }

    /**
     * @param string[] $packageNumbers
     * @param array $method ['pickup' => [...]] | ['dropoff' => [...]] | ['non_integrated' => [...]]
     * @return array{success: string[], fail: array<string, string>} package_number => Shopee's reason
     */
    public function massShipOrder(MarketplaceShop $shop, array $packageNumbers, array $method, ?int $channelId = null, ?string $locationId = null): array
    {
        $res = $this->post($shop, '/api/v2/logistics/mass_ship_order', array_filter([
            'package_list' => array_map(fn ($p) => ['package_number' => (string) $p], array_values($packageNumbers)),
            'logistics_channel_id' => $channelId, 'product_location_id' => $locationId ?: null,
        ], fn ($v) => $v !== null) + $method);
        $r = $res['response'] ?? $res; // the reference documents the lists both inside and outside "response"

        return [
            'success' => array_map(fn ($s) => (string) $s['package_number'], $r['success_list'] ?? []),
            'fail' => collect($r['fail_list'] ?? [])->mapWithKeys(fn ($f) => [(string) $f['package_number'] => (string) ($f['fail_reason'] ?? 'ditolak Shopee')])->all(),
        ];
    }

    /**
     * Packages Shopee says still need arranging (package_status 2 = ToProcess, fulfilled by the seller), earliest
     * ship-by date first. Includes the product_location_id mass shipping needs, and split parcels as separate rows.
     *
     * @return array{packages: list<array{order_sn: string, package_number: string, channel: ?int, location: ?string}>, complete: bool}
     */
    public function packagesToProcess(MarketplaceShop $shop, int $maxPages = 20): array
    {
        $out = [];
        $cursor = '';
        for ($page = 0; $page < $maxPages; $page++) {
            $r = $this->post($shop, '/api/v2/order/search_package_list', [
                'filter' => ['package_status' => 2],
                'pagination' => array_filter(['page_size' => 50, 'cursor' => $cursor], fn ($v) => $v !== ''),
                'sort' => ['sort_type' => 1, 'ascending' => true],
            ])['response'] ?? [];
            foreach ($r['packages_list'] ?? [] as $p) {
                if (! empty($p['package_number']) && ! empty($p['order_sn'])) {
                    $out[] = [
                        'order_sn' => (string) $p['order_sn'], 'package_number' => (string) $p['package_number'],
                        'channel' => isset($p['logistics_channel_id']) ? (int) $p['logistics_channel_id'] : null,
                        'location' => ($p['product_location_id'] ?? '') ?: null,
                    ];
                }
            }
            $cursor = (string) ($r['pagination']['next_cursor'] ?? '');
            if (empty($r['pagination']['more']) || $cursor === '') {
                return ['packages' => $out, 'complete' => true];
            }
        }

        return ['packages' => $out, 'complete' => false];
    }

    /** @param string[] $packageNumbers up to 50 */
    public function packageDetail(MarketplaceShop $shop, array $packageNumbers): array
    {
        return $this->get($shop, '/api/v2/order/get_package_detail', ['package_number_list' => implode(',', $packageNumbers)])['response']['package_list'] ?? [];
    }

    /** @param string[] $packageNumbers @return array<string, string> package_number => tracking_number (issued ones only) */
    public function massTrackingNumber(MarketplaceShop $shop, array $packageNumbers): array
    {
        $r = $this->post($shop, '/api/v2/logistics/get_mass_tracking_number', [
            'package_list' => array_map(fn ($p) => ['package_number' => (string) $p], array_values($packageNumbers)),
        ])['response'] ?? [];

        return collect($r['success_list'] ?? [])->filter(fn ($s) => ! empty($s['tracking_number']))
            ->mapWithKeys(fn ($s) => [(string) $s['package_number'] => (string) $s['tracking_number']])->all();
    }

    public function bookingShippingParameter(MarketplaceShop $shop, string $bookingSn): array
    {
        return $this->get($shop, '/api/v2/logistics/get_booking_shipping_parameter', ['booking_sn' => $bookingSn])['response'] ?? [];
    }

    public function shipBooking(MarketplaceShop $shop, string $bookingSn, array $method): array
    {
        return $this->post($shop, '/api/v2/logistics/ship_booking', ['booking_sn' => $bookingSn] + $method);
    }

    /** Respond to a buyer's cancellation request (IN_CANCEL): $operation = 'REJECT' or 'ACCEPT'. */
    public function handleBuyerCancellation(MarketplaceShop $shop, string $orderSn, string $operation = 'REJECT'): array
    {
        return $this->post($shop, '/api/v2/order/handle_buyer_cancellation', [
            'order_sn' => $orderSn,
            'operation' => strtoupper($operation),
        ])['response'] ?? [];
    }

    /** Courier checkpoints of a shipped order: [logistics_status, tracking_info[{update_time, description, logistics_status}]]. */
    public function trackingInfo(MarketplaceShop $shop, string $orderSn): array
    {
        return $this->get($shop, '/api/v2/logistics/get_tracking_info', ['order_sn' => $orderSn])['response'] ?? [];
    }

    public function trackingNumber(MarketplaceShop $shop, string $orderSn): ?string
    {
        return $this->get($shop, '/api/v2/logistics/get_tracking_number', ['order_sn' => $orderSn])['response']['tracking_number'] ?? null;
    }

    /** @param array<string, string|null> $orders order_sn => tracking number (Shopee rejects the document without it) */
    public function createShippingDocument(MarketplaceShop $shop, array $orders): array
    {
        return $this->post($shop, '/api/v2/logistics/create_shipping_document', [
            'order_list' => array_map(
                fn ($sn) => array_filter(['order_sn' => (string) $sn, 'tracking_number' => $orders[$sn], 'shipping_document_type' => 'THERMAL_AIR_WAYBILL']),
                array_keys($orders),
            ),
        ])['response']['result_list'] ?? [];
    }

    public function shippingDocumentResult(MarketplaceShop $shop, array $orderSns): array
    {
        return $this->post($shop, '/api/v2/logistics/get_shipping_document_result', [
            'order_list' => array_map(fn ($sn) => ['order_sn' => $sn, 'shipping_document_type' => 'THERMAL_AIR_WAYBILL'], $orderSns),
        ])['response']['result_list'] ?? [];
    }

    /** Returns the PDF bytes of the air waybills. */
    public function downloadShippingDocument(MarketplaceShop $shop, array $orderSns): string
    {
        $res = $this->request($shop, 'POST', '/api/v2/logistics/download_shipping_document', [
            'shipping_document_type' => 'THERMAL_AIR_WAYBILL',
            'order_list' => array_map(fn ($sn) => ['order_sn' => $sn], $orderSns),
        ], raw: true);
        if (! is_string($res)) {
            throw new ShopeeException('Dokumen resi belum siap, coba beberapa saat lagi.');
        }

        return $res;
    }

    /** @param array<string, string|null> $bookings booking_sn => tracking number. Same flow as orders, booking endpoints. */
    public function createBookingShippingDocument(MarketplaceShop $shop, array $bookings): array
    {
        return $this->post($shop, '/api/v2/logistics/create_booking_shipping_document', [
            'booking_list' => array_map(
                fn ($sn) => array_filter(['booking_sn' => (string) $sn, 'tracking_number' => $bookings[$sn], 'shipping_document_type' => 'THERMAL_AIR_WAYBILL']),
                array_keys($bookings),
            ),
        ])['response']['result_list'] ?? [];
    }

    public function bookingShippingDocumentResult(MarketplaceShop $shop, array $bookingSns): array
    {
        return $this->post($shop, '/api/v2/logistics/get_booking_shipping_document_result', [
            'booking_list' => array_map(fn ($sn) => ['booking_sn' => $sn, 'shipping_document_type' => 'THERMAL_AIR_WAYBILL'], $bookingSns),
        ])['response']['result_list'] ?? [];
    }

    /** PDF bytes of the reservations' air waybills. */
    public function downloadBookingShippingDocument(MarketplaceShop $shop, array $bookingSns): string
    {
        $res = $this->request($shop, 'POST', '/api/v2/logistics/download_booking_shipping_document', [
            'shipping_document_type' => 'THERMAL_AIR_WAYBILL',
            'booking_list' => array_map(fn ($sn) => ['booking_sn' => $sn], $bookingSns),
        ], raw: true);
        if (! is_string($res)) {
            throw new ShopeeException('Dokumen resi belum siap, coba beberapa saat lagi.');
        }

        return $res;
    }

    /*
     * Seller chat (v2.sellerchat.*). Restricted module: callable in sandbox, but Shopee's docs list no app
     * type for live, so access must be granted by Shopee. Field names below were confirmed against sandbox
     * where possible (to_id is required to send); the rest follow Shopee's chat payloads.
     */
    public function chatConversations(MarketplaceShop $shop, int $pageSize = 25, string $type = 'all', ?string $nextNano = null): array
    {
        return $this->get($shop, '/api/v2/sellerchat/get_conversation_list', array_filter([
            'direction' => 'older', 'type' => $type, 'page_size' => $pageSize, 'next_timestamp_nano' => $nextNano,
        ]))['response'] ?? [];
    }

    public function chatUnreadCount(MarketplaceShop $shop): int
    {
        return (int) ($this->get($shop, '/api/v2/sellerchat/get_unread_conversation_count')['response']['total_unread_count'] ?? 0);
    }

    public function chatMessages(MarketplaceShop $shop, string $conversationId, int $pageSize = 50, ?string $offset = null): array
    {
        return $this->get($shop, '/api/v2/sellerchat/get_message', array_filter([
            'conversation_id' => $conversationId, 'page_size' => $pageSize, 'offset' => $offset,
        ]))['response'] ?? [];
    }

    /** Upload a photo for chat (multipart). @return string the image URL Shopee hosts */
    public function chatUploadImage(MarketplaceShop $shop, string $bytes, string $filename): string
    {
        $this->ensureFreshToken($shop);
        $path = '/api/v2/sellerchat/upload_image';
        $ts = time();
        $url = $this->host.$path.'?'.http_build_query([
            'partner_id' => $this->partnerId, 'timestamp' => $ts, 'access_token' => $shop->access_token,
            'shop_id' => $shop->shop_id, 'sign' => $this->sign($path, $ts, $shop->access_token, $shop->shop_id),
        ]);
        $res = Http::timeout(60)->acceptJson()->attach('file', $bytes, $filename)->post($url);
        $r = $this->unwrap($res->json() ?? [], $res->status())['response'] ?? [];
        $img = $r['url'] ?? $r['image_url'] ?? $r['thumb_url'] ?? null;
        if (! $img) {
            throw new ShopeeException('Shopee tidak mengembalikan URL gambar.');
        }

        return $img;
    }

    public function chatSend(MarketplaceShop $shop, int $toId, string $text): array
    {
        return $this->post($shop, '/api/v2/sellerchat/send_message', ['to_id' => $toId, 'message_type' => 'text', 'content' => ['text' => $text]])['response'] ?? [];
    }

    public function chatRead(MarketplaceShop $shop, string $conversationId, string $lastMessageId): void
    {
        $this->post($shop, '/api/v2/sellerchat/read_conversation', ['conversation_id' => $conversationId, 'last_read_message_id' => $lastMessageId]);
    }

    /* ---------- Upload produk (v2.product.add_item and friends) ---------- */

    /** Full category tree (Indonesian names), cached a day per shop region. */
    public function categories(MarketplaceShop $shop): array
    {
        return \Illuminate\Support\Facades\Cache::remember("shopee:categories:{$this->partnerId}:".($shop->region ?: 'ID'), now()->addDay(), fn () => collect(
            $this->get($shop, '/api/v2/product/get_category', ['language' => 'id'])['response']['category_list'] ?? []
        )->map(fn ($c) => ['id' => (int) $c['category_id'], 'parent' => (int) $c['parent_category_id'], 'name' => $c['display_category_name'] ?: $c['original_category_name'], 'leaf' => ! $c['has_children']])->all());
    }

    /** Attributes of a leaf category; input_type 1 dropdown, 2 dropdown+custom, 3 text, 4/5 multi-select. */
    public function attributes(MarketplaceShop $shop, int $categoryId): array
    {
        return \Illuminate\Support\Facades\Cache::remember("shopee:attrs:{$this->partnerId}:{$categoryId}", now()->addDay(), function () use ($shop, $categoryId) {
            $tree = $this->get($shop, '/api/v2/product/get_attribute_tree', ['category_id_list' => $categoryId, 'language' => 'id'])['response']['list'][0]['attribute_tree'] ?? [];
            $label = fn ($x) => collect($x['multi_lang'] ?? [])->firstWhere('language', 'id')['value'] ?? preg_replace('/^\[S\]/', '', $x['name'] ?? '');

            return collect($tree)->map(fn ($a) => [
                'id' => (int) $a['attribute_id'], 'name' => $label($a), 'mandatory' => (bool) ($a['mandatory'] ?? false),
                'input_type' => (int) ($a['attribute_info']['input_type'] ?? 3),
                'validation' => (int) ($a['attribute_info']['input_validation_type'] ?? 0), // 1 int, 2 text, 3 float, 4 date
                'units' => $a['attribute_info']['attribute_unit_list'] ?? [],
                'values' => collect($a['attribute_value_list'] ?? [])->map(fn ($v) => ['id' => (int) $v['value_id'], 'name' => $label($v)])->values()->all(),
            ])->sortByDesc('mandatory')->values()->all();
        });
    }

    /** Brands allowed in a category; brand_id 0 = "Tidak ada merek". */
    public function brands(MarketplaceShop $shop, int $categoryId): array
    {
        return \Illuminate\Support\Facades\Cache::remember("shopee:brands:{$this->partnerId}:{$categoryId}", now()->addDay(), function () use ($shop, $categoryId) {
            $list = [];
            $offset = 0;
            $mandatory = false;
            do {
                $r = $this->get($shop, '/api/v2/product/get_brand_list', ['category_id' => $categoryId, 'status' => 1, 'offset' => $offset, 'page_size' => 100, 'language' => 'id'])['response'] ?? [];
                $mandatory = (bool) ($r['is_mandatory'] ?? $mandatory);
                foreach ($r['brand_list'] ?? [] as $b) {
                    $list[] = ['id' => (int) $b['brand_id'], 'name' => $b['display_brand_name'] ?: $b['original_brand_name']];
                }
                $offset = (int) ($r['next_offset'] ?? 0);
            } while (! empty($r['has_next_page']) && count($list) < 2000);

            return ['mandatory' => $mandatory, 'list' => $list];
        });
    }

    /** Couriers enabled in the shop (an item must use at least one). */
    public function enabledChannels(MarketplaceShop $shop): array
    {
        return collect($this->get($shop, '/api/v2/logistics/get_channel_list')['response']['logistics_channel_list'] ?? [])
            ->filter(fn ($c) => ($c['enabled'] ?? false) && empty($c['mask_channel_id']))
            ->map(fn ($c) => ['id' => (int) $c['logistics_channel_id'], 'name' => $c['logistics_channel_name']])->values()->all();
    }

    /** Category ids Shopee suggests for an item name (and optionally its cover image_id), best first. */
    public function categoryRecommend(MarketplaceShop $shop, string $name, ?string $imageId = null): array
    {
        return array_map('intval', $this->get($shop, '/api/v2/product/category_recommend', array_filter(['item_name' => $name, 'product_cover_image' => $imageId]))['response']['category_id'] ?? []);
    }

    public function itemLimit(MarketplaceShop $shop, int $categoryId): array
    {
        return $this->get($shop, '/api/v2/product/get_item_limit', ['category_id' => $categoryId])['response'] ?? [];
    }

    // ── Bukti sengketa retur (v2.returns) ───────────────────────────

    /**
     * Put one proof photo on Shopee's image server for a return (multipart "upload_image", jpg/png ≤ 10 MB).
     * @return array{url: string, thumbnail: string} for upload_proof
     */
    public function returnConvertImage(MarketplaceShop $shop, string $returnSn, string $bytes, string $filename): array
    {
        $this->ensureFreshToken($shop);
        $path = '/api/v2/returns/convert_image';
        $ts = time();
        $url = $this->host.$path.'?'.http_build_query([
            'partner_id' => $this->partnerId, 'timestamp' => $ts, 'access_token' => $shop->access_token,
            'shop_id' => $shop->shop_id, 'sign' => $this->sign($path, $ts, $shop->access_token, $shop->shop_id),
        ]);
        $res = Http::timeout(60)->acceptJson()->attach('upload_image', $bytes, $filename)->post($url, ['return_sn' => $returnSn]);
        $r = $this->unwrap($res->json() ?? [], $res->status())['response'] ?? [];
        if (empty($r['url'])) {
            throw new ShopeeException('Shopee tidak mengembalikan URL foto bukti.');
        }

        return ['url' => (string) $r['url'], 'thumbnail' => (string) ($r['thumbnail'] ?? $r['url'])];
    }

    /** @param array<int, array{url: string, thumbnail: string}> $photos from returnConvertImage */
    public function returnUploadProof(MarketplaceShop $shop, string $returnSn, array $photos, ?string $description = null): void
    {
        $this->post($shop, '/api/v2/returns/upload_proof', array_filter([
            'return_sn' => $returnSn, 'photo' => array_values($photos), 'description' => $description,
        ], fn ($v) => $v !== null && $v !== []));
    }

    /** Seller's dispute proof already on Shopee: images, videos, description. */
    public function returnQueryProof(MarketplaceShop $shop, string $returnSn): array
    {
        return $this->get($shop, '/api/v2/returns/query_proof', ['return_sn' => $returnSn])['response'] ?? [];
    }

    /** Only compensation disputes can be cancelled by the seller. */
    public function returnCancelDispute(MarketplaceShop $shop, string $returnSn, string $email): array
    {
        return $this->post($shop, '/api/v2/returns/cancel_dispute', ['return_sn' => $returnSn, 'email' => $email])['response'] ?? [];
    }

    /** Seller-arranged return shipping: carriers and which proof fields Shopee requires. */
    public function returnShippingCarrier(MarketplaceShop $shop, string $returnSn): array
    {
        return $this->get($shop, '/api/v2/returns/get_shipping_carrier', ['return_sn' => $returnSn])['response'] ?? [];
    }

    /** @param string[] $imageIds media_space image ids (max 3) */
    public function returnUploadShippingProof(MarketplaceShop $shop, string $returnSn, int $carrierId, ?string $carrierName, ?string $trackingNumber, array $imageIds = [], ?string $remarks = null): void
    {
        $this->post($shop, '/api/v2/returns/upload_shipping_proof', array_filter([
            'return_sn' => $returnSn, 'reverse_logistics_carrier_id' => $carrierId, 'reverse_logistics_carrier_name' => $carrierName,
            'tracking_number' => $trackingNumber, 'image_id_list' => array_map(fn ($id) => ['image_id' => $id], array_slice($imageIds, 0, 3)),
            'remarks' => $remarks,
        ], fn ($v) => $v !== null && $v !== '' && $v !== []));
    }

    /** media_space upload: partner-level (no shop), multipart "image"; returns image_id usable in any shop. */
    public function uploadImage(string $bytes, string $filename): string
    {
        $path = '/api/v2/media_space/upload_image';
        $ts = time();
        $url = $this->host.$path.'?'.http_build_query(['partner_id' => $this->partnerId, 'timestamp' => $ts, 'sign' => $this->sign($path, $ts)]);
        $res = Http::timeout(60)->acceptJson()->attach('image', $bytes, $filename)->post($url);
        $json = $this->unwrap($res->json() ?? [], $res->status());
        $id = $json['response']['image_info']['image_id'] ?? $json['response']['image_info_list'][0]['image_info']['image_id'] ?? null;
        if (! $id) {
            throw new ShopeeException('Shopee tidak mengembalikan image_id untuk '.$filename);
        }

        return $id;
    }

    /**
     * Upload one MP4 through Shopee's multipart video flow.
     *
     * The returned upload id is the value accepted by v2.product.add_item. Completing the
     * upload starts Shopee's transcoding; it is not the same thing as merely uploading a file.
     */
    public function uploadVideo(string $bytes, string $filename, ?MarketplaceShop $shop = null): string
    {
        $initPayload = [
            'file_md5' => md5($bytes),
            'file_size' => strlen($bytes),
        ];
        $init = $shop
            ? $this->post($shop, '/api/v2/media_space/init_video_upload', $initPayload)
            : $this->partnerPost('/api/v2/media_space/init_video_upload', $initPayload);
        $response = $init['response'] ?? [];
        $uploadId = (string) ($response['video_upload_id'] ?? '');
        if ($uploadId === '') {
            throw new ShopeeException('Shopee tidak mengembalikan video_upload_id.');
        }

        // media_space enforces max 4 MiB per part; cap suggested part_size at 4 MiB.
        $partSize = min(4 * 1024 * 1024, max(1024 * 1024, (int) ($response['part_size'] ?? 4 * 1024 * 1024)));
        $parts = str_split($bytes, $partSize);
        $startedAt = microtime(true);
        $partSeqList = [];
        foreach ($parts as $index => $part) {
            $this->uploadVideoPart($uploadId, $index, $part, $filename, $shop);
            $partSeqList[] = $index;
        }
        $uploadCost = max(1, (int) round((microtime(true) - $startedAt) * 1000));

        $completePayload = [
            'video_upload_id' => $uploadId,
            'part_seq_list' => $partSeqList,
            'report_data' => ['upload_cost' => $uploadCost],
        ];
        if ($shop) {
            $this->post($shop, '/api/v2/media_space/complete_video_upload', $completePayload);
        } else {
            $this->partnerPost('/api/v2/media_space/complete_video_upload', $completePayload, 120);
        }
        if ($shop) {
            $this->waitVideo($shop, $uploadId);
        }

        return $uploadId;
    }

    /**
     * Tunggu transcode Shopee (get_video_upload_result) supaya add_item tidak memakai video yang belum siap.
     * FAILED/CANCELLED → error; status tak terbaca atau masih diproses saat batas waktu → ID tetap dipakai.
     */
    private function waitVideo(MarketplaceShop $shop, string $uploadId, int $limitSeconds = 45): void
    {
        $until = time() + $limitSeconds;
        do {
            try {
                $res = $this->get($shop, '/api/v2/media_space/get_video_upload_result', ['video_upload_id' => $uploadId])['response'] ?? [];
            } catch (\Throwable) {
                return;
            }
            $status = (string) ($res['status'] ?? '');
            if ($status === '' || $status === 'SUCCEEDED') {
                return;
            }
            if (in_array($status, ['FAILED', 'CANCELLED'], true)) {
                throw new ShopeeException('Shopee gagal memproses video: '.((string) ($res['message'] ?? '') ?: $status));
            }
            sleep(3);
        } while (time() < $until);
    }

    private function uploadVideoPart(string $uploadId, int $partSeq, string $bytes, string $filename, ?MarketplaceShop $shop = null): void
    {
        $path = '/api/v2/media_space/upload_video_part';
        $ts = time();
        $common = ['partner_id' => $this->partnerId, 'timestamp' => $ts];
        if ($shop) {
            $this->ensureFreshToken($shop);
            $common += [
                'access_token' => $shop->access_token,
                'shop_id' => $shop->shop_id,
                'sign' => $this->sign($path, $ts, $shop->access_token, $shop->shop_id),
            ];
        } else {
            $common['sign'] = $this->sign($path, $ts);
        }
        $url = $this->host.$path.'?'.http_build_query($common);
        $res = Http::timeout(120)->acceptJson()
            ->attach('part_content', $bytes, $filename, ['Content-Type' => 'video/mp4'])
            ->post($url, [
                'video_upload_id' => $uploadId,
                'part_seq' => $partSeq,
                'content_md5' => md5($bytes),
            ]);
        $this->unwrap($res->json() ?? [], $res->status());
    }

    public function addItem(MarketplaceShop $shop, array $item): array
    {
        return $this->post($shop, '/api/v2/product/add_item', $item)['response'] ?? [];
    }

    public function initTierVariation(MarketplaceShop $shop, int $itemId, array $tiers, array $models): array
    {
        return $this->post($shop, '/api/v2/product/init_tier_variation', ['item_id' => $itemId, 'tier_variation' => $tiers, 'model' => $models])['response'] ?? [];
    }

    /** Saldo iklan (Ads credit) in the shop's currency. */
    public function adsBalance(MarketplaceShop $shop): int
    {
        return (int) round($this->get($shop, '/api/v2/ads/get_total_balance')['response']['total_balance'] ?? 0);
    }

    /** All product-ads campaign ids of the shop. */
    /**
     * Edit a manual product ad (incl. ad groups): "pause", "resume" or "change_roas_target" (auto-bidding ads).
     * reference_id must be unique per request.
     */
    public function editManualAd(MarketplaceShop $shop, int $campaignId, string $action, array $extra = []): array
    {
        return $this->post($shop, '/api/v2/ads/edit_manual_product_ads', [
            'reference_id' => 'pesanin-'.$campaignId.'-'.\Illuminate\Support\Str::random(12),
            'campaign_id' => $campaignId, 'edit_action' => $action,
        ] + $extra)['response'] ?? [];
    }

    /** Create a manual product ad (individual item) via Shopee Ads API. */
    public function createManualProductAd(MarketplaceShop $shop, array $payload): array
    {
        return $this->post($shop, '/api/v2/ads/create_manual_product_ads', [
            'reference_id' => 'pesanin-create-'.\Illuminate\Support\Str::random(14),
        ] + $payload)['response'] ?? [];
    }

    /** Check whether the shop is eligible for Shop GMV Max (GMS) campaigns. */
    public function checkGmsEligibility(MarketplaceShop $shop): array
    {
        return $this->get($shop, '/api/v2/ads/check_create_gms_product_campaign_eligibility')['response'] ?? [];
    }

    /** Create a Shop GMV Max (GMS / Ad Group) campaign via Shopee Ads API. */
    public function createGmsProductCampaign(MarketplaceShop $shop, array $payload): array
    {
        return $this->post($shop, '/api/v2/ads/create_gms_product_campaign', [
            'reference_id' => 'pesanin-gms-'.\Illuminate\Support\Str::random(14),
        ] + $payload)['response'] ?? [];
    }

    /** Add or remove items from a Shop GMV Max (GMS / Ad Group) campaign. */
    public function editGmsItemProductCampaign(MarketplaceShop $shop, int $campaignId, string $action, array $itemIds): array
    {
        return $this->post($shop, '/api/v2/ads/edit_gms_item_product_campaign', [
            'campaign_id' => $campaignId,
            'edit_action' => $action,
            'item_id_list' => array_values(array_map('intval', $itemIds)),
        ])['response'] ?? [];
    }

    /** Recommended items for product ads. */
    public function adsRecommendedItems(MarketplaceShop $shop): array
    {
        return $this->get($shop, '/api/v2/ads/get_recommended_item_list')['response']['item_list'] ?? [];
    }

    /** Recommended daily budget for a product ad. */
    public function adsBudgetSuggestion(MarketplaceShop $shop, int $itemId, string $biddingMethod = 'auto'): array
    {
        return $this->get($shop, '/api/v2/ads/get_create_product_ad_budget_suggestion', [
            'item_id' => $itemId,
            'bidding_method' => $biddingMethod,
        ])['response'] ?? [];
    }

    /** Recommended ROAS / ROI target for a product ad. */
    public function adsRoiTargetSuggestion(MarketplaceShop $shop, int $itemId): array
    {
        return $this->get($shop, '/api/v2/ads/get_product_recommended_roi_target', [
            'item_id' => $itemId,
        ])['response'] ?? [];
    }

    public function adCampaignIds(MarketplaceShop $shop): array
    {
        return array_column($this->adCampaignList($shop), 'campaign_id');
    }

    /** All product-ads campaigns [{campaign_id, ad_type}] of the shop. */
    public function adCampaignList(MarketplaceShop $shop): array
    {
        $list = [];
        $seen = [];
        // Query both 'all' and 'auto' to ensure automated product campaigns are always discovered.
        foreach (['all', 'auto'] as $type) {
            $offset = 0;
            do {
                $r = $this->get($shop, '/api/v2/ads/get_product_level_campaign_id_list', [
                    'ad_type' => $type, 'offset' => $offset, 'limit' => 100,
                ])['response'] ?? [];
                foreach ($r['campaign_list'] ?? [] as $c) {
                    $cid = (int) ($c['campaign_id'] ?? 0);
                    if (! $cid) {
                        continue;
                    }
                    if (! isset($seen[$cid])) {
                        $seen[$cid] = count($list);
                        $list[] = [
                            'campaign_id' => $cid,
                            'ad_type' => $type === 'auto' ? 'auto' : ($c['ad_type'] ?? null),
                        ];
                    } elseif ($type === 'auto') {
                        $list[$seen[$cid]]['ad_type'] = 'auto';
                    }
                }
                $offset += 100;
            } while (! empty($r['has_next_page']) && $offset < 5000);
        }

        return $list;
    }

    /** Name, status, budget and promoted item ids per campaign (max 100 ids per call). */
    public function adCampaignSettings(MarketplaceShop $shop, array $ids): array
    {
        return collect(array_chunk($ids, 100))->flatMap(fn ($chunk) => $this->get($shop, '/api/v2/ads/get_product_level_campaign_setting_info', [
            'campaign_id_list' => implode(',', $chunk), 'info_type_list' => '1,2,3,4',
        ])['response']['campaign_list'] ?? [])->all();
    }

    /**
     * Daily metrics per campaign (dates d-m-Y, range ≤ 1 month, start ≠ end).
     * Docs show `response` as an array of {shop_id, region, campaign_list[]}, but the live API (checked 2026-11-07)
     * returns a single object; both shapes are accepted.
     */
    public function adCampaignDailyPerformance(MarketplaceShop $shop, array $ids, string $startDate, string $endDate): array
    {
        return collect(array_chunk($ids, 100))->flatMap(function ($chunk) use ($shop, $startDate, $endDate) {
            $res = $this->get($shop, '/api/v2/ads/get_product_campaign_daily_performance', [
                'campaign_id_list' => implode(',', $chunk), 'start_date' => $startDate, 'end_date' => $endDate,
            ])['response'] ?? [];

            return array_is_list($res) ? collect($res)->flatMap(fn ($r) => $r['campaign_list'] ?? []) : ($res['campaign_list'] ?? []);
        })->all();
    }

    /** Shopee Ads daily spend; needs the Ads permission on the app. Dates are d-m-Y. */
    public function adsDailyPerformance(MarketplaceShop $shop, string $startDate, string $endDate): array
    {
        return $this->get($shop, '/api/v2/ads/get_all_cpc_ads_daily_performance', ['start_date' => $startDate, 'end_date' => $endDate])['response'] ?? [];
    }

    /** Generic signed shop-level call for endpoints without a dedicated helper. */
    public function call(MarketplaceShop $shop, string $method, string $path, array $data = []): array
    {
        return $this->request($shop, strtoupper($method), $path, $data);
    }


    // ── Transport ───────────────────────────────────────────────────

    /* ---------- Produk Potensial / Standardized Shop Product (v2.product.*ssp*) ---------- */

    /** Search SSPs by title (≥ 3 chars) or by uploaded image ids; Shopee returns at most 50. */
    public function searchSsp(MarketplaceShop $shop, ?string $title, array $imageIds = []): array
    {
        $body = $imageIds ? ['image_id_list' => array_values($imageIds)] : ['title' => (string) $title];

        return $this->post($shop, '/api/v2/product/search_ssp_list', $body)['response']['ssp_list'] ?? [];
    }

    /** Details of one SSP or CSSP (cssp_id wins when both are given). */
    public function sspDetail(MarketplaceShop $shop, ?int $sspId, ?int $csspId = null): array
    {
        return $this->get($shop, '/api/v2/product/get_ssp_detail', array_filter(['ssp_id' => $sspId, 'cssp_id' => $csspId]))['response'] ?? [];
    }

    /** The shop's SSP enrollment recommendations: auto_enroll_items, possible_to_be_enroll_items, auto_enroll_time. */
    public function sspRecommendation(MarketplaceShop $shop): array
    {
        return $this->get($shop, '/api/v2/product/get_ssp_recommendation')['response'] ?? [];
    }

    /** @param array<int, array{model_id:int, cssp_id:int, ssp_id?:int}> $pairs */
    public function linkItemToSsp(MarketplaceShop $shop, int $itemId, array $pairs): array
    {
        return $this->post($shop, '/api/v2/product/link_item_to_ssp', ['item_id' => $itemId, 'model_cssp_pairs' => array_values($pairs)]);
    }

    /** @param array<int, array{model_id:int, cssp_id:int, ssp_id?:int}> $pairs */
    public function unlinkItemFromSsp(MarketplaceShop $shop, int $itemId, array $pairs): array
    {
        return $this->post($shop, '/api/v2/product/unlink_item_from_ssp', ['item_id' => $itemId, 'model_cssp_pairs' => array_values($pairs)]);
    }

    private function get(MarketplaceShop $shop, string $path, array $params = []): array
    {
        return $this->request($shop, 'GET', $path, $params);
    }

    private function post(MarketplaceShop $shop, string $path, array $body = []): array
    {
        return $this->request($shop, 'POST', $path, $body);
    }

    private function request(MarketplaceShop $shop, string $method, string $path, array $data, bool $raw = false): array|string
    {
        $this->ensureFreshToken($shop);
        $ts = time();
        $common = [
            'partner_id' => $this->partnerId, 'timestamp' => $ts, 'access_token' => $shop->access_token,
            'shop_id' => $shop->shop_id, 'sign' => $this->sign($path, $ts, $shop->access_token, $shop->shop_id),
        ];

        $url = $this->host.$path.'?'.http_build_query($common);
        $http = Http::timeout(30)->acceptJson();
        $res = $method === 'GET'
            ? $http->get($url.'&'.$this->query($data))
            : $http->withBody(json_encode($data, JSON_UNESCAPED_SLASHES), 'application/json')->post($url);

        if ($raw && str_contains((string) $res->header('Content-Type'), 'pdf')) {
            return $res->body();
        }

        return $this->unwrap($res->json() ?? [], $res->status());
    }

    private function publicPost(string $path, array $body): array
    {
        $ts = time();
        $url = $this->host.$path.'?'.http_build_query(['partner_id' => $this->partnerId, 'timestamp' => $ts, 'sign' => $this->sign($path, $ts)]);
        $res = Http::timeout(30)->acceptJson()->withBody(json_encode($body), 'application/json')->post($url);

        return $this->unwrap($res->json() ?? [], $res->status());
    }

    /** Partner-level GET (no shop, signed with partner_id + path + timestamp). */
    private function partnerGet(string $path, array $params = []): array
    {
        $ts = time();
        $url = $this->host.$path.'?'.http_build_query(['partner_id' => $this->partnerId, 'timestamp' => $ts, 'sign' => $this->sign($path, $ts)])
            .($params ? '&'.$this->query($params) : '');
        $res = Http::timeout(30)->acceptJson()->get($url);

        return $this->unwrap($res->json() ?? [], $res->status());
    }

    /**
     * Execute multiple shop-signed requests concurrently in bounded batches.
     *
     * @param  list<array{key: string|int, shop: MarketplaceShop, method: string, path: string, data: array}>  $specs
     * @return array<string|int, array{ok: true, data: array|string}|array{ok: false, error: ShopeeException}>
     */
    public function poolRequests(array $specs, bool $raw = false, int $concurrency = 5): array
    {
        $results = [];
        $valid = [];
        $checkedShops = [];
        foreach ($specs as $spec) {
            $shop = $spec['shop'];
            if (! array_key_exists($shop->id, $checkedShops)) {
                try {
                    $this->ensureFreshToken($shop);
                    $checkedShops[$shop->id] = null;
                } catch (ShopeeException $e) {
                    $checkedShops[$shop->id] = $e;
                }
            }
            if ($checkedShops[$shop->id] !== null) {
                $results[$spec['key']] = ['ok' => false, 'error' => $checkedShops[$shop->id]];
            } else {
                $valid[] = $spec;
            }
        }

        foreach (array_chunk($valid, $concurrency) as $batch) {
            $ts = time();
            $responses = Http::pool(function (Pool $pool) use ($batch, $ts) {
                $reqs = [];
                foreach ($batch as $spec) {
                    $shop = $spec['shop'];
                    $path = $spec['path'];
                    $common = [
                        'partner_id' => $this->partnerId, 'timestamp' => $ts, 'access_token' => $shop->access_token,
                        'shop_id' => $shop->shop_id, 'sign' => $this->sign($path, $ts, $shop->access_token, $shop->shop_id),
                    ];
                    $url = $this->host.$path.'?'.http_build_query($common);
                    $http = $pool->as((string) $spec['key'])->timeout(30)->acceptJson();
                    $reqs[] = $spec['method'] === 'GET'
                        ? $http->get($url.'&'.$this->query($spec['data']))
                        : $http->withBody(json_encode($spec['data'], JSON_UNESCAPED_SLASHES), 'application/json')->post($url);
                }

                return $reqs;
            });

            foreach ($batch as $spec) {
                $k = (string) $spec['key'];
                $res = $responses[$k] ?? null;
                if ($res instanceof \Throwable || ! $res) {
                    $results[$spec['key']] = ['ok' => false, 'error' => new ShopeeException($res instanceof \Throwable ? $res->getMessage() : 'Request failed')];
                    continue;
                }
                if ($raw && str_contains((string) $res->header('Content-Type'), 'pdf')) {
                    $results[$spec['key']] = ['ok' => true, 'data' => $res->body()];
                    continue;
                }
                try {
                    $json = $this->unwrap($res->json() ?? [], $res->status());
                    if ($raw) {
                        throw new ShopeeException('Dokumen resi belum siap, coba beberapa saat lagi.');
                    }
                    $results[$spec['key']] = ['ok' => true, 'data' => $json];
                } catch (ShopeeException $e) {
                    $results[$spec['key']] = ['ok' => false, 'error' => $e];
                }
            }
        }

        return $results;
    }

    /** Partner-level JSON endpoint (media uploads do not belong to a single shop). */
    private function partnerPost(string $path, array $body, int $timeout = 30): array
    {
        $ts = time();
        $url = $this->host.$path.'?'.http_build_query([
            'partner_id' => $this->partnerId,
            'timestamp' => $ts,
            'sign' => $this->sign($path, $ts),
        ]);
        $res = Http::timeout($timeout)->acceptJson()->withBody(json_encode($body, JSON_UNESCAPED_SLASHES), 'application/json')->post($url);

        return $this->unwrap($res->json() ?? [], $res->status());
    }

    /** Shopee wants repeated keys for array params (item_status=A&item_status=B). */
    private function query(array $params): string
    {
        $parts = [];
        foreach ($params as $k => $v) {
            foreach ((array) $v as $item) {
                $parts[] = urlencode($k).'='.urlencode((string) $item);
            }
        }

        return implode('&', $parts);
    }

    private function unwrap(array $json, int $status): array
    {
        // Some endpoints answer "-" for "no error" (e.g. v2.push lost-push responses).
        if (! empty($json['error']) && $json['error'] !== '-') {
            throw new ShopeeException(($json['message'] ?? '') ?: $json['error'], $json['error']);
        }
        if ($status >= 400) {
            throw new ShopeeException("Shopee API HTTP {$status}");
        }

        return $json;
    }

    /** Access tokens live ~4 hours; refresh 5 minutes early. Refresh tokens live 30 days. */
    /** Token akses yang masih berlaku ≥5 menit (di-refresh di sini kalau perlu). Untuk service Go: hanya Laravel yang me-refresh. */
    public function freshToken(MarketplaceShop $shop): array
    {
        $this->ensureFreshToken($shop);
        $shop->refresh();

        return ['access_token' => $shop->access_token, 'expires_at' => $shop->access_expires_at?->toIso8601String(), 'shop_id' => (int) $shop->shop_id];
    }

    private function ensureFreshToken(MarketplaceShop $shop): void
    {
        if ($shop->is_demo) {
            throw new ShopeeException('Toko contoh tidak terhubung ke Shopee.');
        }
        if ($shop->access_expires_at && $shop->access_expires_at->subMinutes(5)->isFuture()) {
            return;
        }
        if (! $shop->refresh_token || ! $shop->shop_id) {
            throw new ShopeeException('Otorisasi toko belum lengkap, hubungkan ulang toko.');
        }
        try {
            $t = $this->refreshToken($shop->refresh_token, $shop->shop_id);
        } catch (ShopeeException $e) {
            $shop->update(['status' => 'expired', 'last_error' => 'Otorisasi kedaluwarsa, hubungkan ulang toko.']);
            throw $e;
        }
        $shop->update([
            'access_token' => $t['access_token'], 'refresh_token' => $t['refresh_token'],
            'access_expires_at' => now()->addSeconds($t['expire_in'] ?? 14400),
            'refresh_expires_at' => now()->addDays(30), 'status' => 'active', 'last_error' => null,
        ]);
    }
}

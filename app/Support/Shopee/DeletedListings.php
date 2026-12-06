<?php

namespace App\Support\Shopee;

use App\Models\MarketplaceListing;
use App\Models\Order;
use App\Support\SalesTargets;
use Illuminate\Support\Collection;

/**
 * Products the seller deleted in Shopee (item_status SELLER_DELETE) leave Pesanin: their listings are removed from the
 * product list, bulk HPP, Stok Master and stock pushes. Their HPP is first written onto the past orders that sold
 * them, so laba bersih of those orders stays the same after the listing is gone.
 */
class DeletedListings
{
    public const STATUS = 'SELLER_DELETE';

    /** @param  int[]  $itemIds  Shopee item_id of one shop */
    public static function remove(int $shopId, array $itemIds): int
    {
        $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
        if (! $itemIds) {
            return 0;
        }
        $listings = MarketplaceListing::where('marketplace_shop_id', $shopId)->whereIn('item_id', $itemIds)->get();
        if ($listings->isEmpty()) {
            return 0;
        }
        self::keepHppOnOrders($shopId, $listings);
        $userId = (int) $listings->first()->user_id;
        $n = MarketplaceListing::whereKey($listings->modelKeys())->delete();
        SalesTargets::forget($userId);

        return $n;
    }

    /** Every SELLER_DELETE listing still stored (cleanup for data synced before this rule). */
    public static function purgeAll(): int
    {
        $n = 0;
        MarketplaceListing::where('status', self::STATUS)->select('marketplace_shop_id', 'item_id')->distinct()->get()
            ->groupBy('marketplace_shop_id')
            ->each(function (Collection $rows, $shopId) use (&$n) {
                $n += self::remove((int) $shopId, $rows->pluck('item_id')->all());
            });

        return $n;
    }

    /** Copy each listing's HPP into the order items that sold it (items[].cost_price), where none is there yet. */
    private static function keepHppOnOrders(int $shopId, Collection $listings): void
    {
        $cost = [];
        foreach ($listings as $l) {
            if ((int) $l->cost_price > 0) {
                $cost[$l->item_id.':'.(int) $l->model_id] = (int) $l->cost_price;
            }
        }
        if (! $cost) {
            return;
        }
        $items = array_unique(array_map(fn ($k) => (int) explode(':', $k)[0], array_keys($cost)));
        Order::where('marketplace_shop_id', $shopId)->whereNotNull('items')
            ->where(fn ($w) => array_map(fn ($id) => $w->orWhere('items', 'like', "%{$id}%"), $items))
            ->chunkById(200, function ($orders) use ($cost) {
                foreach ($orders as $o) {
                    $changed = false;
                    $lines = collect($o->items)->map(function ($i) use ($cost, &$changed) {
                        if (! empty($i['cost_price'])) {
                            return $i;
                        }
                        $c = $cost[($i['item_id'] ?? 0).':'.($i['model_id'] ?? 0)] ?? $cost[($i['item_id'] ?? 0).':0'] ?? null;
                        if ($c) {
                            $changed = true;

                            return $i + ['cost_price' => $c];
                        }

                        return $i;
                    });
                    if ($changed) {
                        $o->forceFill(['items' => $lines->all()])->saveQuietly();
                    }
                }
            });
    }
}

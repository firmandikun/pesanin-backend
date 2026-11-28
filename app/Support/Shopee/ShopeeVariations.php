<?php

namespace App\Support\Shopee;

use App\Models\MarketplaceListing;
use App\Models\MarketplaceShop;

/**
 * Variasi produk Shopee from Pesanin: read the tiers and models, add an option (e.g. a new colour) with its models,
 * delete one variant, delete the whole product, and see which promotions an item is in.
 */
class ShopeeVariations
{
    public function __construct(private ShopeeClient $api = new ShopeeClient) {}

    /** @return array{tiers: list<array{name: string, options: list<array{name: string, image_id: ?string, image: ?string}>}>, models: list<array>} */
    public function get(MarketplaceShop $shop, int $itemId): array
    {
        $r = $this->api->modelList($shop, $itemId);
        $tiers = [];
        if (! empty($r['standardise_tier_variation'])) {
            foreach ($r['standardise_tier_variation'] as $t) {
                $tiers[] = ['name' => (string) ($t['variation_name'] ?? ''), 'options' => array_map(fn ($o) => [
                    'name' => (string) ($o['variation_option_name'] ?? ''), 'image_id' => $o['image_id'] ?? null, 'image' => $o['image_url'] ?? null,
                ], $t['variation_option_list'] ?? [])];
            }
        } else {
            foreach ($r['tier_variation'] ?? [] as $t) {
                $tiers[] = ['name' => (string) ($t['name'] ?? ''), 'options' => array_map(fn ($o) => [
                    'name' => (string) ($o['option'] ?? ''), 'image_id' => $o['image']['image_id'] ?? null, 'image' => $o['image']['image_url'] ?? null,
                ], $t['option_list'] ?? [])];
            }
        }
        $models = array_map(fn ($m) => [
            'model_id' => (int) $m['model_id'],
            'tier_index' => array_map('intval', $m['tier_index'] ?? []),
            'name' => implode(', ', array_map(fn ($i, $t) => $tiers[$t]['options'][$i]['name'] ?? '?', $m['tier_index'] ?? [], array_keys($m['tier_index'] ?? []))),
            'sku' => $m['model_sku'] ?? null,
            'price' => (int) round((float) ($m['price_info'][0]['original_price'] ?? 0)),
            'stock' => (int) ($m['stock_info_v2']['summary_info']['total_available_stock'] ?? ($m['stock_info_v2']['seller_stock'][0]['stock'] ?? 0)),
            'has_promotion' => (bool) ($m['has_promotion'] ?? false),
        ], $r['model'] ?? []);

        return ['tiers' => $tiers, 'models' => $models];
    }

    /**
     * Add one option to a tier and create its models — one for every option of the other tier (if any) — all with the
     * same price and stock. Shopee wants the full tier list back with every existing model mapped, so nothing else moves.
     *
     * @return int models created
     */
    public function addOption(MarketplaceShop $shop, int $itemId, int $tier, string $name, int $price, int $stock, ?string $skuPrefix = null): int
    {
        $v = $this->get($shop, $itemId);
        if (! isset($v['tiers'][$tier])) {
            throw new ShopeeException('produk ini belum punya variasi tingkat '.($tier + 1).'; tambahkan variasi lewat Seller Centre dulu');
        }
        if (collect($v['tiers'][$tier]['options'])->contains(fn ($o) => mb_strtolower($o['name']) === mb_strtolower($name))) {
            throw new ShopeeException("pilihan \"{$name}\" sudah ada");
        }
        $tiers = $v['tiers'];
        $tiers[$tier]['options'][] = ['name' => $name, 'image_id' => null, 'image' => null];
        $newIndex = count($tiers[$tier]['options']) - 1;

        $this->api->updateTierVariation($shop, $itemId,
            array_map(fn ($t) => [
                'variation_id' => 0, 'variation_name' => $t['name'],
                'variation_option_list' => array_map(fn ($o) => array_filter([
                    'variation_option_id' => 0, 'variation_option_name' => $o['name'], 'image_id' => $o['image_id'],
                ], fn ($x) => $x !== null), $t['options']),
            ], $tiers),
            array_map(fn ($m) => ['model_id' => $m['model_id'], 'tier_index' => $m['tier_index']], $v['models']),
        );

        // Combinations with the new option: [new] for one tier, [new, j] / [i, new] for every option of the other tier.
        $combos = count($tiers) === 1 ? [[$newIndex]]
            : array_map(fn ($j) => $tier === 0 ? [$newIndex, $j] : [$j, $newIndex], array_keys($tiers[1 - $tier]['options']));
        $models = array_map(fn ($idx) => array_filter([
            'tier_index' => $idx, 'original_price' => (float) $price, 'seller_stock' => [['stock' => max(0, $stock)]],
            'model_sku' => $skuPrefix ? mb_substr($skuPrefix.'-'.implode('-', array_map(fn ($i, $t) => $tiers[$t]['options'][$i]['name'], $idx, array_keys($idx))), 0, 100) : null,
        ], fn ($x) => $x !== null), $combos);
        $created = $this->api->addModels($shop, $itemId, $models);
        (new ShopeeSync)->syncItems($shop, [$itemId]);

        return count($created) ?: count($models);
    }

    public function deleteModel(MarketplaceShop $shop, int $itemId, int $modelId): void
    {
        $this->api->deleteModel($shop, $itemId, $modelId);
        MarketplaceListing::where('marketplace_shop_id', $shop->id)->where('item_id', $itemId)->where('model_id', $modelId)->delete();
    }

    public function deleteItem(MarketplaceShop $shop, int $itemId): void
    {
        $this->api->deleteItem($shop, $itemId);
        MarketplaceListing::where('marketplace_shop_id', $shop->id)->where('item_id', $itemId)->delete();
    }

    /**
     * Promotions per item, simplified for the product list: type, price, ongoing/upcoming, end time.
     * @param int[] $itemIds @return array<int, list<array{type: string, price: ?int, stage: ?string, starts_at: ?int, ends_at: ?int, model_id: ?int}>>
     */
    public function promotions(MarketplaceShop $shop, array $itemIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $itemIds))), 50) as $chunk) {
            foreach ($this->api->itemPromotions($shop, $chunk) as $itemId => $promos) {
                $out[$itemId] = array_map(fn ($p) => [
                    'type' => (string) ($p['promotion_type'] ?? ''), 'price' => isset($p['promotion_price_info'][0]['promotion_price']) ? (int) round((float) $p['promotion_price_info'][0]['promotion_price']) : null,
                    'stage' => $p['promotion_staging'] ?? null, 'starts_at' => isset($p['start_time']) ? (int) $p['start_time'] : null,
                    'ends_at' => isset($p['end_time']) ? (int) $p['end_time'] : null, 'model_id' => isset($p['model_id']) ? (int) $p['model_id'] : null,
                ], $promos);
            }
        }

        return $out;
    }
}

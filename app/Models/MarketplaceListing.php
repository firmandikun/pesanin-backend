<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketplaceListing extends Model
{
    protected static function booted(): void
    {
        // A new HPP changes laba bersih: the sales target card must not keep the old figure.
        static::saved(function (MarketplaceListing $l) {
            if ($l->wasChanged('cost_price') || ($l->wasRecentlyCreated && $l->cost_price)) {
                \App\Support\SalesTargets::forget((int) $l->user_id);
            }
        });
    }

    protected $guarded = ['id'];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(MarketplaceShop::class, 'marketplace_shop_id');
    }

    public function stockMaster(): BelongsTo
    {
        return $this->belongsTo(StockMaster::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

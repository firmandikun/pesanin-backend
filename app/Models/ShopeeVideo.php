<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopeeVideo extends Model
{
    public const TEMPLATES = ['showcase', 'promo', 'fitur'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['spec' => 'array', 'linked_item_ids' => 'array', 'scheduled_at' => 'datetime', 'posted_at' => 'datetime'];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(MarketplaceShop::class, 'marketplace_shop_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ShopeeVideoAccount::class, 'shopee_video_account_id');
    }
}

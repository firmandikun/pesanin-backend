<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Chat between a Toko Online buyer and the store; shown in the seller's inbox as channel "store". */
class StoreMessage extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['read' => 'boolean', 'product' => 'array'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(StoreCustomer::class, 'store_customer_id');
    }
}

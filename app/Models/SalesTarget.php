<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A seller's monthly target (month = WIB "YYYY-MM"): omzet and/or net profit, for the whole business. */
class SalesTarget extends Model
{
    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return ['revenue_target' => 'integer', 'profit_target' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

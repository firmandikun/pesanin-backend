<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A seller's online store (Toko Online): template, theme, page sections and checkout settings. */
class Store extends Model
{
    protected $guarded = ['id', 'user_id', 'views'];

    protected function casts(): array
    {
        return [
            'theme' => 'array',
            'sections' => 'array',
            'settings' => 'array',
            'is_published' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings ?? [], $key, $default);
    }
}

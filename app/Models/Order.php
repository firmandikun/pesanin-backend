<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Order extends Model
{
    protected $guarded = ['id', 'user_id'];

    protected $hidden = ['checkout_token'];

    /** Shipped by the Pesanin warehouse (adopted dropship product): the seller does not ship it. */
    protected $appends = ['is_dropship'];

    public function getIsDropshipAttribute(): bool
    {
        return (bool) $this->dropship_product_id;
    }

    protected function casts(): array
    {
        return [
            'bump_selected' => 'boolean',
            'is_abandoned' => 'boolean',
            'shopee_auto_ship' => 'boolean',
            'escrow_final' => 'boolean',
            'fee_breakdown' => 'array',
            'tags' => 'array',
            'bump_items' => 'array',
            'custom_fields' => 'array',
            'items' => 'array',
            'paid_at' => 'datetime',
            'shipped_at' => 'datetime',
            'completed_at' => 'datetime',
            'archived_at' => 'datetime',
            'digital_sent_at' => 'datetime',
            'dropship_paid_at' => 'datetime',
            'over_quota' => 'boolean',
            'packed_at' => 'datetime',
            'packing_check' => 'array',
            'cs_contacted_at' => 'datetime',
            'cod_confirm_sent_at' => 'datetime',
            'cod_confirmed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            $order->code ??= 'FK'.now()->format('ymd').strtoupper(Str::random(5));
        });
        // A dropship order that becomes paid goes to the warehouse queue (admins are notified once).
        static::saved(function (Order $order) {
            if ($order->dropship_product_id && ! $order->is_abandoned && $order->payment_status === 'paid'
                && ($order->wasChanged('payment_status') || ($order->wasRecentlyCreated && $order->payment_status === 'paid'))) {
                \App\Support\Dropship::notifyPaid($order);
            }
        });
        // Notify the seller the moment an order lands: new order, or a draft checkout completed.
        static::created(fn (Order $order) => \App\Support\Notifier::newOrder($order));
        static::updated(function (Order $order) {
            if ($order->wasChanged('is_abandoned') && ! $order->is_abandoned) {
                \App\Support\Notifier::newOrder($order);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function dropshipProduct(): BelongsTo
    {
        return $this->belongsTo(DropshipProduct::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** CS penanggung jawab: confirms the order with the buyer (assigned in turn at checkout). */
    public function csStaff(): BelongsTo
    {
        return $this->belongsTo(CsStaff::class);
    }

    public function marketplaceShop(): BelongsTo
    {
        return $this->belongsTo(MarketplaceShop::class);
    }

    /** Toko Online the order was placed in (cart order: every product is in `items`). */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * What is in the parcel: the stored lines (Shopee / Toko Online cart), else the one product of a checkout page.
     *
     * @return array<int, array{product_id: ?int, name: string, variant: ?string, sku: ?string, qty: int, price: int, image: ?string}>
     */
    public function lines(): array
    {
        if ($this->items) {
            return array_map(fn ($i) => [
                'product_id' => $i['product_id'] ?? null, 'name' => (string) ($i['name'] ?? 'Produk'), 'variant' => ($i['variant'] ?? null) ?: null,
                'sku' => ($i['sku'] ?? null) ?: null, 'qty' => max(1, (int) ($i['qty'] ?? 1)), 'price' => (int) ($i['price'] ?? 0), 'image' => $i['image'] ?? null,
            ], $this->items);
        }

        return [['product_id' => $this->product_id, 'name' => (string) ($this->product?->name ?? 'Produk'), 'variant' => $this->variant ?: null,
            'sku' => $this->product?->sku, 'qty' => max(1, (int) ($this->quantity ?: 1)), 'price' => (int) $this->unit_price, 'image' => $this->product?->images[0] ?? null]];
    }

    /** Short product text for messages and labels: "Kaos" or "Kaos (L) x2, Topi x1" for a cart. */
    public function productLabel(): string
    {
        $lines = $this->lines();
        if (count($lines) === 1 && ! $this->items) {
            return $lines[0]['name'];
        }

        return collect($lines)->map(fn ($l) => $l['name'].($l['variant'] ? " ({$l['variant']})" : '').' x'.$l['qty'])->implode(', ');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_abandoned', false)->whereNull('archived_at');
    }
}

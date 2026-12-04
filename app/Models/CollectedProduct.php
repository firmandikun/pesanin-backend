<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CollectedProduct extends Model
{
    protected $guarded = ['id', 'user_id'];

    protected $casts = ['images' => 'array', 'published' => 'array', 'meta' => 'array', 'cost_price' => 'integer', 'price' => 'integer', 'stock' => 'integer', 'weight' => 'integer'];
}

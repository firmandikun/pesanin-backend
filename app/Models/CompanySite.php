<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Web Company: a company-profile website built from blocks (see App\Support\CompanyTemplates). */
class CompanySite extends Model
{
    protected $guarded = ['id', 'user_id', 'views'];

    protected function casts(): array
    {
        return ['theme' => 'array', 'sections' => 'array', 'settings' => 'array', 'is_published' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

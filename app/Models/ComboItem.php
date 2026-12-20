<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One dish inside a combo. */
class ComboItem extends Model
{
    protected $fillable = ['combo_id', 'menu_item_id', 'quantity', 'display_order'];

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }
}

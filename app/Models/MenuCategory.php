<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenuCategory extends Model
{
    protected $fillable = ['name', 'description', 'display_order', 'is_active', 'station_id', 'serve_days', 'serve_from', 'serve_to'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'serve_days' => 'array'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }
}
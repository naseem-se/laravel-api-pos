<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderItem extends Model
{
    protected $fillable = ['order_id', 'menu_item_id', 'name', 'price', 'quantity', 'subtotal', 'cost', 'notes', 'station_id', 'started_at', 'ready_at', 'order_combo_id', 'combo_item_id'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'cost' => 'decimal:4',
            'started_at' => 'datetime',
            'ready_at' => 'datetime',
        ];
    }

    public function kitchenStatus(): string
    {
        return $this->ready_at ? 'ready' : ($this->started_at ? 'preparing' : 'pending');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    /** The combo this dish was sold in, if any. */
    public function combo(): BelongsTo
    {
        return $this->belongsTo(OrderCombo::class, 'order_combo_id');
    }

    public function modifiers(): HasMany
    {
        return $this->hasMany(OrderItemModifier::class);
    }
}
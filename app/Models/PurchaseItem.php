<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseItem extends Model
{
    protected $fillable = [
        'purchase_id', 'inventory_item_id', 'item_name', 'unit',
        'quantity', 'stock_quantity', 'unit_cost', 'line_total', 'expires_on',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'stock_quantity' => 'decimal:4',
            'expires_on' => 'date:Y-m-d',
            'unit_cost' => 'decimal:4',
            'line_total' => 'decimal:2',
        ];
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function deliveryItems(): HasMany
    {
        return $this->hasMany(PurchaseDeliveryItem::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }
}
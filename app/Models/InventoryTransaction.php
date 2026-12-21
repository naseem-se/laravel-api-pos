<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryTransaction extends Model
{
    protected $fillable = [
        'inventory_item_id', 'branch_id', 'type', 'reason',
        'quantity_change', 'unit_cost', 'balance_after', 'expires_on', 'quantity_left', 'reference_type',
        'reference_id', 'notes', 'created_by_user_id', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'quantity_change' => 'decimal:4',
            'unit_cost' => 'decimal:4',
            'balance_after' => 'decimal:4',
            'expires_on' => 'date:Y-m-d',
            'quantity_left' => 'decimal:4',
        ];
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
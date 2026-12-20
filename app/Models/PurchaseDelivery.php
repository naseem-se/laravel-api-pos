<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Goods that came in, or went back to the supplier. Never edited: a mistake is put right with a return.
class PurchaseDelivery extends Model
{
    protected $fillable = [
        'purchase_id', 'created_by_user_id', 'type', 'happened_on',
        'amount', 'reference', 'notes', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return ['happened_on' => 'date:Y-m-d', 'amount' => 'decimal:2'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseDeliveryItem::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}

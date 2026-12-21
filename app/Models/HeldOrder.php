<?php

namespace App\Models;

use App\Models\Concerns\StaysInItsLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A cart put aside to finish later. Placing the order removes it. */
class HeldOrder extends Model
{
    use StaysInItsLocation;

    protected $fillable = [
        'user_id', 'branch_id', 'table_id', 'customer_name', 'customer_phone', 'delivery_address', 'delivery_fee', 'notes', 'items', 'idempotency_key',
    ];

    protected $hidden = ['idempotency_key'];

    protected function casts(): array
    {
        return ['items' => 'array', 'delivery_fee' => 'float'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'table_id');
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\Immutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money taken for an order, or given back when the amount is negative.
 * Rows are never changed: a mistake is corrected with a refund.
 */
class Payment extends Model
{
    use Immutable;

    public const UPDATED_AT = null;

    public const METHODS = ['cash', 'card', 'online'];

    protected $fillable = [
        'order_id', 'shift_id', 'user_id', 'method', 'amount', 'tendered',
        'refunded_sales', 'refunded_tax', 'reason', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'tendered' => 'decimal:2',
            'refunded_sales' => 'decimal:2',
            'refunded_tax' => 'decimal:2',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}

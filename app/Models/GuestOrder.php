<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a guest sent from the code on their table. It becomes an order only when staff accept it. */
class GuestOrder extends Model
{
    protected $fillable = [
        'table_id', 'status', 'customer_name', 'notes', 'items', 'lines', 'total_amount',
        'idempotency_key', 'order_id', 'handled_by_user_id', 'handled_at', 'decline_reason',
    ];

    protected $attributes = ['status' => 'waiting'];

    protected function casts(): array
    {
        return ['items' => 'array', 'lines' => 'array', 'total_amount' => 'float', 'handled_at' => 'datetime'];
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'table_id');
    }

    // Staff decide only on guest orders from the tables of their own location.
    public function resolveRouteBinding($value, $field = null)
    {
        return $this->resolveRouteBindingQuery($this, $value, $field)
            ->whereHas('table', fn ($table) => $table->visibleTo(Auth::user()))->first();
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by_user_id');
    }
}

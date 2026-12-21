<?php

namespace App\Models;

use App\Models\Concerns\StaysInItsLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $branch_id
 * @property int|null $placed_by_user_id
 * @property int $order_number
 * @property int|null $table_id
 * @property-read DiningTable|null $table
 * @property string $order_type
 * @property string $status
 * @property string $discount_amount
 * @property bool $is_priority
 * @property \Illuminate\Support\Carbon|null $closed_at when it was served and fully paid, so became a sale
 * @property string|null $customer_name
 * @property string|null $notes
 */
class Order extends Model
{
    use StaysInItsLocation;

    // The state machine, in one place — every legal transition. This
    // is the direct equivalent of the Node build's ORDER_STATUS_FLOW
    // constant; both the service (enforcement) and any future
    // frontend logic should read from a single source of truth like
    // this rather than duplicating the map.
    public const STATUS_FLOW = [
        'pending' => ['preparing', 'cancelled'],
        'preparing' => ['ready', 'cancelled'],
        'ready' => ['served', 'cancelled'],
        'served' => ['completed'],
        'completed' => [],
        'cancelled' => [],
    ];

    public const OPEN_STATUSES = ['pending', 'preparing', 'ready', 'served'];

    // Open orders are a handful among years of completed ones. Left to itself MySQL
    // reads the whole history by date to find them, so name the index.
    public function scopeInStatus(Builder $query, array $statuses): void
    {
        $query->whereIn('status', $statuses);
        if (array_diff($statuses, self::OPEN_STATUSES) === []) {
            $query->forceIndex('orders_status_index');
        }
    }

    protected $fillable = [
        'is_priority', 'idempotency_key', 'discount_reason', 'discounted_by_user_id',
        'branch_id', 'order_number', 'order_type', 'table_id',
        'customer_name', 'customer_id', 'placed_by_user_id', 'status', 'closed_at', 'split_from_order_id', 'merged_into_order_id',
        'subtotal_amount', 'tax_rate_percent', 'tax_amount', 'discount_amount', 'total_amount', 'notes',
        'delivery_address', 'delivery_fee', 'rider_name',
    ];

    protected function casts(): array
    {
        return [
            'subtotal_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'closed_at' => 'datetime',
            'is_priority' => 'boolean',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    /** Tax on part of the order's price, at the rate it was placed with. */
    public function taxOn(float $amount): float
    {
        if ($this->tax_rate_percent !== null) {
            return round($amount * (float) $this->tax_rate_percent / 100, 2);
        }
        $subtotal = (float) $this->subtotal_amount; // an order from before the rate was kept

        return $subtotal > 0 ? round((float) $this->tax_amount * $amount / $subtotal, 2) : 0;
    }

    // Money taken less money returned.
    public function paidAmount(): float
    {
        return round((float) $this->payments->sum('amount'), 2);
    }

    public function balanceDue(): float
    {
        return $this->closed_at || $this->status === 'cancelled'
            ? 0
            : max(0, round((float) $this->total_amount - $this->paidAmount(), 2));
    }

    public function paymentStatus(): string
    {
        $paid = $this->paidAmount();

        if ($this->closed_at) {
            return match (true) {
                $paid >= (float) $this->total_amount => 'paid',
                $paid > 0 => 'part_refunded',
                default => 'refunded',
            };
        }
        if ($this->status === 'cancelled') {
            return $this->payments->isEmpty() ? 'unpaid' : 'refunded';
        }

        return $this->balanceDue() <= 0 ? 'paid' : ($paid > 0 ? 'part_paid' : 'unpaid');
    }

    public function paymentMethods(): string
    {
        return $this->payments->where('amount', '>', 0)->pluck('method')->unique()->map(fn ($method) => ucfirst($method))->join(' + ');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('changed_at')->orderBy('id');
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'table_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function combos(): HasMany
    {
        return $this->hasMany(OrderCombo::class);
    }

    public function splitFrom(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'split_from_order_id');
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'merged_into_order_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function placedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'placed_by_user_id');
    }
}
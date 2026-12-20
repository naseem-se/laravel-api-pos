<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $status
 * @property string $subtotal_amount
 * @property string $tax_amount
 * @property string $discount_amount
 * @property string $total_amount
 */
class Purchase extends Model
{
    // Goods are still to come.
    public const OPEN_STATUSES = ['draft', 'part_received'];

    protected $fillable = [
        'branch_id', 'supplier_id', 'created_by_user_id',
        'purchase_number', 'supplier_invoice_number', 'status', 'purchase_date',
        'subtotal_amount', 'tax_amount', 'discount_amount', 'total_amount',
        'received_at', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date',
            'received_at' => 'datetime',
            'subtotal_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(PurchaseDelivery::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PurchasePayment::class);
    }
}
<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    use Audited;
    public const AUDITED = [
        'branch_id', 'category', 'description', 'vendor', 'amount', 'payment_method', 'reference',
        'expense_date', 'receipt_path', 'notes', 'is_void', 'void_reason',
    ];

    // Why the next save happens. Goes into the audit log.
    public ?string $auditReason = null;

    protected $hidden = ['receipt_path'];

    protected $appends = ['has_receipt'];

    protected $fillable = [
        'branch_id', 'created_by_user_id', 'category',
        'description', 'vendor', 'amount', 'payment_method', 'reference',
        'expense_date', 'is_recurring', 'is_void', 'voided_at', 'voided_by_user_id', 'notes',
        'expense_schedule_id', 'scheduled_for', 'receipt_path', 'void_reason', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expense_date' => 'date',
            'scheduled_for' => 'date:Y-m-d',
            'is_recurring' => 'boolean',
            'is_void' => 'boolean',
            'voided_at' => 'datetime',
        ];
    }

    public function getHasReceiptAttribute(): bool
    {
        return (bool) $this->receipt_path;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }
}
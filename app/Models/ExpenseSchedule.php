<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// An expense that comes back every week, month or year, such as rent.
class ExpenseSchedule extends Model
{
    use Audited;
    public const AUDITED = ['branch_id', 'category', 'description', 'vendor', 'amount', 'payment_method', 'frequency', 'starts_on', 'is_active'];

    protected $fillable = [
        'branch_id', 'created_by_user_id', 'category', 'description', 'vendor',
        'amount', 'payment_method', 'notes', 'frequency', 'starts_on', 'next_on', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'starts_on' => 'date:Y-m-d',
            'next_on' => 'date:Y-m-d',
            'is_active' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One person's time at a cash drawer, from opening to counting it.
 *
 * @property int $user_id
 * @property \Illuminate\Support\Carbon|null $closed_at
 */
class Shift extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id', 'opened_at', 'opening_cash', 'closed_at', 'closed_by_user_id',
        'expected_cash', 'counted_cash', 'difference', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'opening_cash' => 'decimal:2',
            'expected_cash' => 'decimal:2',
            'counted_cash' => 'decimal:2',
            'difference' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        // A block, not an arrow function: returning false here would silently cancel the save.
        static::updating(function (self $shift) {
            if ($shift->getOriginal('closed_at')) {
                throw new LogicException('A closed shift cannot be changed.');
            }
        });
        static::deleting(fn () => throw new LogicException('Shifts cannot be deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class)->orderBy('id');
    }

    // What should be in the drawer now. Lock when deciding on it: a transaction's normal
    // reads can miss rows another till saved while this one was waiting.
    public function cashInDrawer(bool $lock = false): float
    {
        $sum = fn ($rows) => (float) $rows->when($lock, fn ($q) => $q->lockForUpdate())->sum('amount');

        return round((float) $this->opening_cash + $sum($this->payments()->where('method', 'cash')) + $sum($this->movements()), 2);
    }
}

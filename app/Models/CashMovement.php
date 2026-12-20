<?php

namespace App\Models;

use App\Models\Concerns\Immutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cash put into or taken out of a drawer that is not a payment. */
class CashMovement extends Model
{
    use Immutable;

    public const UPDATED_AT = null;

    // in: added change. out: paid from the drawer. drop: moved to the safe or bank.
    public const TYPES = ['in', 'out', 'drop'];

    protected $fillable = ['shift_id', 'user_id', 'type', 'amount', 'reason', 'idempotency_key'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

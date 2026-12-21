<?php

namespace App\Models;

use App\Models\Concerns\StaysInItsLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class DiningTable extends Model
{
    use StaysInItsLocation;

    protected $table = 'tables';

    protected $fillable = [
        'branch_id', 'table_number', 'capacity', 'status',
        'reserved_for', 'area', 'pos_x', 'pos_y', 'joined_to_id',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (DiningTable $table) {
            if (! $table->qr_token) {
                $table->qr_token = static::generateUniqueToken();
            }
        });
    }

    public static function generateUniqueToken(): string
    {
        do {
            $token = bin2hex(random_bytes(16));
        } while (static::withoutGlobalScopes()->where('qr_token', $token)->exists());

        return $token;
    }

    /** The table whose orders and bill this one shares. */
    public function joinedTo(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'joined_to_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
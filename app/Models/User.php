<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Notifications\CustomResetPasswordNotification;

/**
 * @property int $id
 */
class User extends Authenticatable
{
    use Audited;
    use HasApiTokens, HasRoles, Notifiable;

    protected $guard_name = 'sanctum';

    public const AUDITED = ['name', 'email', 'branch_id', 'is_active'];

    protected $fillable = [
        'branch_id', 'name', 'email', 'password', 'is_active', 'last_login_at'
    ];

    protected $hidden = [
        'password', 'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed', // Laravel auto-hashes on assignment — no manual bcrypt call needed anywhere
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    // The location this person works in. The owner, and anyone not assigned, works in all of them.
    public function locationLimit(): ?int
    {
        return $this->hasRole('owner') ? null : $this->branch_id;
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new CustomResetPasswordNotification($token));
    }
}
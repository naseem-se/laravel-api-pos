<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

// Staff assigned to a location see and change only its rows. Rows without a location belong to all.
trait StaysInItsLocation
{
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        $query->when($user?->locationLimit(), fn ($query, $id) => $query->where(fn ($query) => $query
            ->where($this->qualifyColumn('branch_id'), $id)
            ->orWhereNull($this->qualifyColumn('branch_id'))));
    }

    // Every {order} or {table} address: another location's row is "not found".
    public function resolveRouteBinding($value, $field = null)
    {
        return $this->resolveRouteBindingQuery($this, $value, $field)->visibleTo(Auth::user())->first();
    }
}

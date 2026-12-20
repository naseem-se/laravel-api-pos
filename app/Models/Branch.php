<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    protected $fillable = [
        'name', 'address', 'phone', 'is_main_branch', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_main_branch' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    // The default location. Created on first need so a single restaurant
    // never has to set one up.
    public static function main(): self
    {
        return static::query()->orderByDesc('is_main_branch')->orderBy('id')->first()
            ?? static::create(['name' => 'Main location', 'is_main_branch' => true]);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
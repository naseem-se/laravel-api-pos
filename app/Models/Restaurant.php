<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;

class Restaurant extends Model
{
    use Audited;

    public const AUDITED = ['name', 'logo_url', 'contact_phone', 'contact_email', 'address', 'settings'];

    public const DEFAULT_CASHIER_DISCOUNT_LIMIT = 10;

    protected $fillable = [
        'name', 'logo_url', 'contact_phone', 'contact_email', 'address', 'settings',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    // Sensible defaults so `settings` is never null when read, even
    // for a freshly-created restaurant that hasn't touched Settings yet.
    protected $attributes = [
        'settings' => '{"currency":"PKR","taxRatePercent":0,"taxAfterDiscount":false,"receiptPaperWidth":"80mm"}',
    ];

    // This installation serves one restaurant.
    public static function current(): ?self
    {
        return static::first();
    }
}

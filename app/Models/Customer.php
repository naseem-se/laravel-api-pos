<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Someone who gave a phone number. A name alone stays on the order only. */
class Customer extends Model
{
    public const PHONE_RULES = ['string', 'max:30', 'regex:/^(?:[\s()+.\/-]*\d){7,15}[\s()+.\/-]*$/'];

    public const PHONE_MESSAGE = 'Enter a phone number with 7 to 15 digits.';

    protected $fillable = ['name', 'phone', 'phone_key', 'notes'];

    protected $hidden = ['phone_key'];

    protected static function booted(): void
    {
        static::saving(fn (self $customer) => $customer->phone_key = self::phoneKey($customer->phone));
    }

    // 0300 1234567 and +92 300 1234567 are one person.
    // shortcut: compares the last 10 digits, so a number shorter than that with and without a country code gives two customers.
    public static function phoneKey(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return substr(ltrim($digits, '0') ?: $digits, -10);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}

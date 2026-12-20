<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseDeliveryItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['purchase_delivery_id', 'purchase_item_id', 'quantity', 'expires_on'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'expires_on' => 'date:Y-m-d'];
    }
}

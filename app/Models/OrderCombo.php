<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A combo as it was sold. What it costs is the sum of its order lines. */
class OrderCombo extends Model
{
    protected $fillable = ['order_id', 'menu_item_id', 'name', 'quantity'];
}

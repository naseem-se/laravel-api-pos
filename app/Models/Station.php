<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A place in the kitchen with its own screen, such as Grill or Drinks.
 *
 * @property int $id
 * @property string $name
 */
class Station extends Model
{
    protected $fillable = ['name'];

    protected $visible = ['id', 'name'];
}

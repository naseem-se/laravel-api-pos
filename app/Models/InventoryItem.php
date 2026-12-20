<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Support\Units;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string|null $sku
 * @property string $unit
 * @property string|null $purchase_unit
 * @property string|null $units_per_purchase_unit
 * @property string $current_stock
 * @property string $low_stock_threshold
 * @property string $cost_per_unit
 * @property bool $is_active
 */
class InventoryItem extends Model
{
    use Audited;
    use SoftDeletes;

    public const AUDITED = ['name', 'unit', 'units_per_purchase_unit', 'cost_per_unit', 'low_stock_threshold', 'is_active'];

    protected $fillable = [
        'sku', 'name', 'category', 'unit', 'purchase_unit', 'units_per_purchase_unit',
        'current_stock', 'low_stock_threshold', 'cost_per_unit', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'units_per_purchase_unit' => 'decimal:4',
            'current_stock' => 'decimal:4',
            'low_stock_threshold' => 'decimal:4',
            'cost_per_unit' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(InventoryTransaction::class);
    }

    // What an amount of this item may be typed in. Only added where a form needs it.
    protected function units(): Attribute
    {
        return Attribute::get(fn () => Units::for($this));
    }

    public function modifierOptions(): BelongsToMany
    {
        return $this->belongsToMany(MenuItemModifierOption::class, 'modifier_option_inventory', 'inventory_item_id', 'modifier_option_id');
    }

    public function menuItems(): BelongsToMany
    {
        return $this->belongsToMany(MenuItem::class, 'menu_item_inventory')
            ->withPivot('quantity_per_item')
            ->withTimestamps();
    }
}
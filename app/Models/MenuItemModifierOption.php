<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class MenuItemModifierOption extends Model
{
    use Audited;

    public const AUDITED = ['name', 'price_delta'];

    public ?string $auditReason = null;

    protected $fillable = ['modifier_group_id', 'name', 'price_delta', 'display_order'];

    protected function casts(): array
    {
        return ['price_delta' => 'decimal:2'];
    }

    public function inventoryItems(): BelongsToMany
    {
        return $this->belongsToMany(InventoryItem::class, 'modifier_option_inventory', 'modifier_option_id', 'inventory_item_id')
            ->withPivot('quantity_per_item')
            ->withTimestamps();
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(MenuItemModifierGroup::class, 'modifier_group_id');
    }
}
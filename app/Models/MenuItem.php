<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Support\BusinessTime;
use App\Support\ServingTimes;

/**
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property string $price
 * @property string|null $image_url
 * @property bool $is_available
 * @property int|null $station_id empty when the dish goes where its category goes
 */
class MenuItem extends Model
{
    use Audited;
    public const AUDITED = ['name', 'price', 'is_available'];

    public ?string $auditReason = null;

    protected $fillable = [
        'menu_category_id', 'name', 'description',
        'price', 'image_url', 'is_available', 'preparation_time_minutes', 'station_id',
        'serve_days', 'serve_from', 'serve_to',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_available' => 'boolean',
            'serve_days' => 'array',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'menu_category_id');
    }

    public function modifierGroups(): HasMany
    {
        return $this->hasMany(MenuItemModifierGroup::class)->orderBy('display_order');
    }

    /** The dishes inside, if this is a combo. */
    public function comboItems(): HasMany
    {
        return $this->hasMany(ComboItem::class, 'combo_id')->orderBy('display_order');
    }

    public function isCombo(): bool
    {
        return $this->comboItems->isNotEmpty();
    }

    /** Its own times, else those of its category. Empty means always. */
    public function servingTimes(): ?ServingTimes
    {
        return ServingTimes::of($this) ?? ServingTimes::of($this->category);
    }

    public function isServedNow(): bool
    {
        return $this->servingTimes()?->includes(BusinessTime::now()) ?? true;
    }

    /** Switched on, and for a combo every dish inside too. */
    public function isInStock(): bool
    {
        return $this->is_available && $this->comboItems->every(fn ($part) => $part->menuItem->is_available);
    }

    /** The least this dish can cost once its required choices are made. */
    public function startingPrice(): float
    {
        $price = (float) $this->price;
        $extra = 0;
        foreach ($this->modifierGroups->where('is_required', true) as $group) {
            $cheapest = (float) $group->options->min('price_delta');
            $group->pricing_mode === 'override' ? $price = $cheapest : $extra += $cheapest;
        }

        return $price + $extra;
    }

    public function inventoryItems(): BelongsToMany
    {
        return $this->belongsToMany(InventoryItem::class, 'menu_item_inventory')
            ->withPivot('quantity_per_item')
            ->withTimestamps();
    }
}
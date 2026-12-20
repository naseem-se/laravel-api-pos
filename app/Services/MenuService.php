<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ComboItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifierOption;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class MenuService
{
    protected const ITEM_RELATIONS = [
        'category:id,name,serve_days,serve_from,serve_to', 'modifierGroups.options', 'comboItems.menuItem.modifierGroups.options',
    ];

    // --- Categories ---

    public function listCategories()
    {
        return MenuCategory::orderBy('display_order')->orderBy('created_at')->get();
    }

    public function createCategory(array $data): MenuCategory
    {
        $this->assertNoDuplicateCategoryName($data['name']);

        return MenuCategory::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? '',
            'display_order' => $data['display_order'] ?? 0,
            'station_id' => $data['station_id'] ?? null,
            ...Arr::only($data, ['serve_days', 'serve_from', 'serve_to']),
        ]);
    }

    public function updateCategory(MenuCategory $category, array $data): MenuCategory
    {
        if (! empty($data['name'])) {
            $this->assertNoDuplicateCategoryName($data['name'], excludeId: $category->id);
        }

        $category->update($data);

        return $category;
    }

    public function deleteCategory(MenuCategory $category): void
    {
        $itemCount = $category->items()->count();

        if ($itemCount > 0) {
            throw ApiException::badRequest(
                "This category has {$itemCount} menu items. Move or delete them before deleting the category."
            );
        }

        $category->delete();
    }

    protected function assertNoDuplicateCategoryName(string $name, ?int $excludeId = null): void
    {
        $query = MenuCategory::whereRaw('LOWER(name) = ?', [strtolower($name)]);

        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        if ($query->exists()) {
            throw ApiException::conflict("Category '{$name}' already exists");
        }
    }

    // --- Items ---

    public function listItems(?int $categoryId = null, ?bool $isAvailable = null)
    {
        return MenuItem::with(self::ITEM_RELATIONS)
            ->when($categoryId, fn ($q) => $q->where('menu_category_id', $categoryId))
            ->when(! is_null($isAvailable), fn ($q) => $q->where('is_available', $isAvailable))
            ->orderByDesc('created_at')
            ->get();
    }

    public function createItem(array $data): MenuItem
    {
        return DB::transaction(function () use ($data) {
            $item = MenuItem::create([
                'menu_category_id' => $data['menu_category_id'],
                'name' => $data['name'],
                'description' => $data['description'] ?? '',
                'price' => $data['price'],
                'image_url' => $data['image_url'] ?? null,
                'station_id' => $data['station_id'] ?? null,
                'preparation_time_minutes' => $data['preparation_time_minutes'] ?? 10,
                ...Arr::only($data, ['serve_days', 'serve_from', 'serve_to']),
            ]);

            $this->syncModifierGroups($item, $data['modifier_groups'] ?? []);
            $this->syncComboItems($item, $data['combo_items'] ?? []);

            return $item->load(self::ITEM_RELATIONS);
        });
    }

    public function updateItem(MenuItem $item, array $data): MenuItem
    {
        return DB::transaction(function () use ($item, $data) {
            // A blank description, image, station or serving time clears it; the other columns cannot be empty.
            $item->update([
                ...Arr::only($data, ['description', 'image_url', 'station_id', 'serve_days', 'serve_from', 'serve_to']),
                ...array_filter(
                    Arr::only($data, ['menu_category_id', 'name', 'price', 'preparation_time_minutes', 'is_available']),
                    fn ($v) => $v !== null
                ),
            ]);

            if (array_key_exists('modifier_groups', $data)) {
                $this->syncModifierGroups($item, $data['modifier_groups'] ?? []);
            }
            $this->syncComboItems($item, $data['combo_items'] ?? []);

            return $item->fresh(self::ITEM_RELATIONS);
        });
    }

    public function toggleAvailability(MenuItem $item, bool $isAvailable): MenuItem
    {
        $item->update(['is_available' => $isAvailable]);

        return $item->load(self::ITEM_RELATIONS);
    }

    public function deleteItem(MenuItem $item): void
    {
        $combo = ComboItem::where('menu_item_id', $item->id)->value('combo_id');
        if ($combo) {
            throw ApiException::conflict("'{$item->name}' is part of '".MenuItem::find($combo)->name."'. Take it out of that combo first.");
        }

        $item->delete(); // modifier groups/options cascade via FK
    }

    // --- Several at once ---

    public function bulkAvailability(array $itemIds, bool $isAvailable): int
    {
        return DB::transaction(function () use ($itemIds, $isAvailable) {
            // One by one, so each change is in the audit log.
            return $this->lockItems($itemIds)->each(function (MenuItem $item) use ($isAvailable) {
                $item->auditReason = 'Changed together with other dishes';
                $item->update(['is_available' => $isAvailable]);
            })->count();
        }, attempts: 3);
    }

    /**
     * Works out the new prices, and saves them when given the confirmation of exactly this result.
     * So what is saved is what was shown, and a double tap cannot raise prices twice.
     */
    public function bulkPrices(array $itemIds, string $type, float $value, ?int $roundTo, ?string $confirmation): array
    {
        return DB::transaction(function () use ($itemIds, $type, $value, $roundTo, $confirmation) {
            $reason = 'Bulk change '.($value > 0 ? '+' : '').$value.($type === 'percent' ? '%' : '');
            $changes = $this->lockItems($itemIds)->load('modifierGroups.options')->map(fn (MenuItem $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'old_price' => (float) $item->price,
                'new_price' => $this->changedPrice($item->name, (float) $item->price, $type, $value, $roundTo),
                // Sizes with a full price of their own replace the dish's price, so they change with it.
                'options' => $item->modifierGroups->where('pricing_mode', 'override')->flatMap->options->map(fn ($option) => [
                    'id' => $option->id,
                    'name' => $option->name,
                    'old_price' => (float) $option->price_delta,
                    'new_price' => $this->changedPrice("{$item->name}, {$option->name}", (float) $option->price_delta, $type, $value, $roundTo),
                ])->values()->all(),
            ])->values()->all();
            $expected = hash('sha256', json_encode($changes));

            if ($confirmation !== null) {
                if (! hash_equals($expected, $confirmation)) {
                    throw ApiException::conflict('Prices changed since this list was made. Look at the new list before you save.');
                }
                foreach ($changes as $change) {
                    $this->savePrice(MenuItem::find($change['id']), 'price', $change['new_price'], $reason);
                    foreach ($change['options'] as $option) {
                        $this->savePrice(MenuItemModifierOption::find($option['id']), 'price_delta', $option['new_price'], $reason);
                    }
                }
            }

            return ['changes' => $changes, 'confirmation' => $expected];
        }, attempts: 3);
    }

    protected function savePrice(Model $model, string $column, float $price, string $reason): void
    {
        $model->auditReason = $reason;
        $model->update([$column => $price]);
    }

    protected function changedPrice(string $name, float $price, string $type, float $value, ?int $roundTo): float
    {
        $new = $type === 'percent' ? $price * (1 + $value / 100) : $price + $value;
        $new = $roundTo ? round($new / $roundTo) * $roundTo : round($new, 2);

        if ($new < 0 || ($new == 0 && $price > 0)) {
            throw ApiException::badRequest("'{$name}' would cost nothing. Choose a smaller change, or leave it out.");
        }

        return $new;
    }

    protected function lockItems(array $itemIds): Collection
    {
        $items = MenuItem::query()->whereKey($itemIds)->orderBy('id')->lockForUpdate()->get();
        if ($items->count() !== count($itemIds)) {
            throw ApiException::badRequest('One of the dishes no longer exists. Refresh the menu and try again.');
        }

        return $items;
    }

    // Rows keep their ids, as open carts and held orders refer to them. Only a combo sends any.
    protected function syncComboItems(MenuItem $combo, array $rows): void
    {
        $old = $combo->comboItems()->get();
        if (($rows || $old->isNotEmpty()) && $combo->modifierGroups()->exists()) {
            throw ApiException::badRequest('A combo has no choices of its own. Give them to the dishes inside.');
        }
        if (! $rows) {
            return;
        }

        $dishes = MenuItem::with('comboItems')->whereIn('id', array_column($rows, 'menu_item_id'))->get()->keyBy('id');
        if (array_sum(array_column($rows, 'quantity')) < 2) {
            throw ApiException::badRequest('A combo needs at least two dishes.');
        }
        if ($combo->inventoryItems()->exists() || ComboItem::where('menu_item_id', $combo->id)->exists()) {
            throw ApiException::badRequest("'{$combo->name}' is a dish with a recipe or part of a combo, so it cannot become one.");
        }

        foreach ($rows as $index => $row) {
            $dish = $dishes->get($row['menu_item_id']) ?? throw ApiException::badRequest('One of the dishes no longer exists.');
            if ($dish->is($combo) || $dish->isCombo()) {
                throw ApiException::badRequest('A combo cannot be inside another combo.');
            }
            $at = isset($row['id']) ? $old->search(fn ($part) => $part->id === (int) $row['id']) : false;
            $part = $at === false ? $combo->comboItems()->make() : $old->pull($at);
            $part->fill(['menu_item_id' => $dish->id, 'quantity' => $row['quantity'], 'display_order' => $index])->save();
        }
        $old->each->delete();
    }

    // The form always sends the full list. Groups and options are matched by ID, else by
    // name, so their IDs survive a save: open carts, orders and recipes refer to them.
    protected function syncModifierGroups(MenuItem $item, array $groups): void
    {
        $oldGroups = $item->modifierGroups()->get();

        foreach ($groups as $groupIndex => $groupData) {
            $group = $this->take($oldGroups, $groupData) ?? $item->modifierGroups()->make();
            $group->fill([
                'name' => $groupData['name'],
                'selection_type' => $groupData['selection_type'],
                'pricing_mode' => $groupData['pricing_mode'],
                'is_required' => $groupData['is_required'] ?? false,
                'display_order' => $groupIndex,
            ])->save();

            $oldOptions = $group->options()->get();
            foreach ($groupData['options'] as $optionIndex => $optionData) {
                $option = $this->take($oldOptions, $optionData) ?? $group->options()->make();
                $option->fill([
                    'name' => $optionData['name'],
                    'price_delta' => $optionData['price_delta'],
                    'display_order' => $optionIndex,
                ])->save();
            }
            $oldOptions->each->delete();
        }

        $oldGroups->each->delete();
    }

    // Removes the match from the list, so what is left over is what to delete.
    protected function take(Collection $models, array $sent): ?Model
    {
        $index = isset($sent['id'])
            ? $models->search(fn ($model) => $model->id === (int) $sent['id'])
            : $models->search(fn ($model) => $model->name === $sent['name']);

        return $index === false ? null : $models->pull($index);
    }
}

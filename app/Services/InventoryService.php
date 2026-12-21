<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\MenuItem;
use App\Models\MenuItemModifierOption;
use App\Models\Order;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Support\BusinessTime;
use App\Support\Units;
use Illuminate\Support\Facades\DB;

class InventoryService
{
    public const WASTE_REASONS = ['expired', 'spoiled', 'damaged', 'mistake', 'other'];

    private const EXPIRY_WARNING_DAYS = 7;

    private const DELIVERIES = ['opening', 'adjustment_in', 'purchase'];

    public function summary(): array
    {
        $items = InventoryItem::query()->where('is_active', true)->get(['current_stock', 'low_stock_threshold', 'cost_per_unit']);

        return [
            'item_count' => $items->count(),
            'low_stock_count' => $items->filter(fn ($item) => (float) $item->current_stock <= (float) $item->low_stock_threshold)->count(),
            'stock_value' => round($items->sum(fn ($item) => (float) $item->current_stock * (float) $item->cost_per_unit), 2),
        ];
    }

    /** Stock on hand that has expired or soon will, soonest first. */
    public function expiring(): array
    {
        $today = BusinessTime::now()->toDateString();

        return InventoryTransaction::query()
            ->with('inventoryItem:id,name,unit')
            // Item by item the index finds the few open deliveries. Without the items it reads all stock history.
            ->whereIn('inventory_item_id', InventoryItem::pluck('id'))
            ->where('quantity_left', '>', 0)
            ->whereDate('expires_on', '<=', BusinessTime::now()->addDays(self::EXPIRY_WARNING_DAYS)->toDateString())
            ->orderBy('expires_on')
            ->orderBy('id')
            ->get()
            ->map(fn (InventoryTransaction $delivery) => [
                'id' => $delivery->id,
                'name' => $delivery->inventoryItem->name,
                'unit' => $delivery->inventoryItem->unit,
                'quantity' => (float) $delivery->quantity_left,
                'expires_on' => $delivery->expires_on->toDateString(),
                'is_expired' => $delivery->expires_on->toDateString() < $today,
            ])
            ->all();
    }

    public function list(array $filters = [])
    {
        $items = InventoryItem::query()
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(function ($query) use ($search) {
                $query->where('name', 'like', '%'.$search.'%')->orWhere('sku', 'like', '%'.$search.'%');
            }))
            ->when(($filters['low_stock'] ?? false), fn ($query) => $query->whereColumn('current_stock', '<=', 'low_stock_threshold'))
            ->when(isset($filters['is_active']), fn ($query) => $query->where('is_active', $filters['is_active']))
            ->withCount('menuItems')
            ->orderBy('name')
            ->when(isset($filters['per_page']), fn ($query) => $query->paginate(min(100, max(1, (int) $filters['per_page']))), fn ($query) => $query->get());
        $items->each(fn (InventoryItem $item) => $item->append('units'));

        return $items;
    }

    public function create(array $data, ?int $userId): InventoryItem
    {
        return DB::transaction(function () use ($data, $userId) {
            $this->assertSkuAvailable($data['sku'] ?? null);
            $startingStock = (float) ($data['current_stock'] ?? 0);
            unset($data['current_stock']);

            $item = InventoryItem::create([
                ...$data,
                'current_stock' => 0,
                'is_active' => true,
            ]);

            if ($startingStock > 0) {
                $this->applyMovement(
                    $item,
                    $startingStock,
                    'opening',
                    (float) ($data['cost_per_unit'] ?? 0),
                    'opening_stock',
                    $item->id,
                    'Starting stock',
                    $userId,
                );
            }

            return $item->fresh()->loadCount('menuItems');
        });
    }

    public function update(InventoryItem $item, array $data, ?int $userId): InventoryItem
    {
        $this->assertSkuAvailable($data['sku'] ?? null, $item->id);
        $reason = trim($data['cost_reason'] ?? '');
        unset($data['cost_reason']);

        return DB::transaction(function () use ($item, $data, $reason, $userId) {
            $item = InventoryItem::query()->lockForUpdate()->findOrFail($item->id);
            if (isset($data['unit']) && $data['unit'] !== $item->unit && ((float) $item->current_stock > 0 || $this->isUsedInRecipe($item))) {
                throw ApiException::badRequest("The unit of '{$item->name}' cannot change while it has stock or is used in a recipe, because the amounts would become wrong.");
            }

            if (isset($data['unit']) && $data['unit'] !== $item->unit && $this->isOnPurchase($item, [...Purchase::OPEN_STATUSES, 'received'])) {
                throw ApiException::badRequest("The unit of '{$item->name}' cannot change because it is on a purchase. Returns and past prices would become wrong. Add a new item instead.");
            }

            $oldCost = (float) $item->cost_per_unit;
            $newCost = round((float) ($data['cost_per_unit'] ?? $oldCost), 4);

            if ($newCost !== $oldCost) {
                if ($reason === '') {
                    throw ApiException::badRequest('Give a reason for changing the cost.');
                }
                // Shown in the item's stock history, next to the purchases that set the average.
                InventoryTransaction::create([
                    'inventory_item_id' => $item->id,
                    'type' => 'cost_change',
                    'quantity_change' => 0,
                    'unit_cost' => $newCost,
                    'balance_after' => $item->current_stock,
                    'notes' => "Cost per {$item->unit} from {$oldCost} to {$newCost}. {$reason}",
                    'created_by_user_id' => $userId,
                ]);
            }
            $item->update($data);

            return $item->fresh()->loadCount('menuItems');
        });
    }

    public function delete(InventoryItem $item): void
    {
        if ((float) $item->current_stock > 0) {
            throw ApiException::conflict('This item still has stock. Use an adjustment to clear it before archiving.');
        }

        if ($this->isUsedInRecipe($item)) {
            throw ApiException::conflict('This item is used in a menu recipe. Remove it from the recipe before archiving.');
        }

        if ($this->isOnPurchase($item, Purchase::OPEN_STATUSES)) {
            throw ApiException::conflict('This item is on an open purchase. Receive or cancel that purchase before archiving.');
        }

        $item->delete();
    }

    public function adjust(InventoryItem $item, array $data, ?int $userId): InventoryItem
    {
        // The same key again changes nothing (BUG-010); the stock row lock makes a parallel repeat wait.
        return DB::transaction(function () use ($item, $data, $userId) {
            InventoryItem::query()->lockForUpdate()->find($item->id);
            if (isset($data['idempotency_key']) && InventoryTransaction::where('idempotency_key', $data['idempotency_key'])->exists()) {
                return $item->fresh()->loadCount('menuItems');
            }
            $isAdding = $data['direction'] === 'add';
            $unit = $data['unit'] ?? null;
            $quantity = Units::toStock($item, (float) $data['quantity'], $unit) * ($isAdding ? 1 : -1);
            $type = ['add' => 'adjustment_in', 'remove' => 'adjustment_out', 'waste' => 'wastage'][$data['direction']];
            $unitCost = $isAdding && isset($data['unit_cost'])
                ? (float) $data['unit_cost'] / Units::factor($item, $unit)
                : (float) $item->cost_per_unit;
            $branchId = $data['branch_id'] ?? null;
            if ($branchId) {
                Branch::findOrFail($branchId);
            }

            $this->applyMovement(
                $item,
                $quantity,
                $type,
                $unitCost,
                'manual_adjustment',
                null,
                $data['notes'] ?? null,
                $userId,
                $branchId,
                [...($isAdding ? ['expires_on' => $data['expires_on'] ?? null] : ['reason' => $type === 'wastage' ? $data['reason'] : null]), 'idempotency_key' => $data['idempotency_key'] ?? null],
            );

            return $item->fresh()->loadCount('menuItems');
        });
    }

    /** Sets each item to what was counted. Every line is recorded, also those that matched. */
    public function count(array $lines, ?string $notes, ?int $userId): array
    {
        return DB::transaction(function () use ($lines, $notes, $userId) {
            $items = InventoryItem::query()
                ->whereIn('id', array_column($lines, 'inventory_item_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $moved = [];
            $changed = 0;

            foreach ($lines as $line) {
                $item = $items->get($line['inventory_item_id']) ?? throw ApiException::badRequest('One of the items was archived. Open the count again.');
                if (round((float) $line['expected'], 4) !== round((float) $item->current_stock, 4)) {
                    $moved[] = $item->name;
                }
            }
            // A sale during the count would otherwise be taken off twice, or not at all.
            if ($moved) {
                throw ApiException::conflict('Stock changed while you were counting: '.implode(', ', $moved).'. Count these again. Nothing was saved.');
            }

            foreach ($lines as $line) {
                $item = $items->get($line['inventory_item_id']);
                $difference = round((float) $line['counted'] - (float) $item->current_stock, 4);
                $this->applyMovement($item, $difference, 'count', (float) $item->cost_per_unit, 'stock_count', null, $notes, $userId);
                $changed += $difference != 0 ? 1 : 0;
            }

            return ['counted' => count($lines), 'changed' => $changed];
        }, attempts: 3);
    }

    public function transactions(InventoryItem $item)
    {
        return $item->transactions()
            ->with('createdBy:id,name')
            ->orderByDesc('created_at')
            ->limit(200)
            ->get();
    }

    public function recipe(MenuItem $menuItem): array
    {
        $menuItem->load(['inventoryItems', 'modifierGroups.options.inventoryItems']);

        return [
            'items' => $this->presentRecipeLines($menuItem->inventoryItems),
            'options' => $menuItem->modifierGroups->flatMap(fn ($group) => $group->options->map(fn ($option) => [
                'option_id' => $option->id,
                'group_name' => $group->name,
                'option_name' => $option->name,
                'items' => $this->presentRecipeLines($option->inventoryItems),
            ]))->values()->all(),
        ];
    }

    protected function presentRecipeLines($inventoryItems): array
    {
        return $inventoryItems
            ->sortBy('name')
            ->values()
            ->map(fn ($item) => [
                'inventory_item_id' => $item->id,
                'name' => $item->name,
                'unit' => $item->unit,
                'quantity_per_item' => (float) $item->pivot->quantity_per_item,
            ])
            ->all();
    }

    /** @param array|null $options what each option uses on top; options left out keep what they had */
    public function updateRecipe(MenuItem $menuItem, array $lines, ?array $options = null): array
    {
        if ($menuItem->isCombo()) {
            throw ApiException::badRequest('A combo uses the recipes of the dishes inside it.');
        }

        return DB::transaction(function () use ($menuItem, $lines, $options) {
            $menuItem->inventoryItems()->sync($this->recipeSync($lines));
            $known = $menuItem->modifierGroups()->with('options')->get()->flatMap->options->keyBy('id');

            foreach ($options ?? [] as $option) {
                $model = $known->get($option['option_id']) ?? throw ApiException::badRequest('One of the options no longer exists. Open the recipe again.');
                $model->inventoryItems()->sync($this->recipeSync($option['items']));
            }

            return $this->recipe($menuItem);
        });
    }

    protected function recipeSync(array $lines): array
    {
        $items = InventoryItem::whereIn('id', array_column($lines, 'inventory_item_id'))->where('is_active', true)->get()->keyBy('id');
        $sync = [];

        foreach ($lines as $line) {
            $item = $items->get($line['inventory_item_id']) ?? throw ApiException::badRequest('One or more stock items could not be found or are inactive.');
            if (isset($sync[$item->id])) {
                throw ApiException::badRequest("'{$item->name}' is listed twice.");
            }
            $sync[$item->id] = [
                'quantity_per_item' => Units::toStock($item, (float) $line['quantity_per_item'], $line['unit'] ?? null),
            ];
        }

        return $sync;
    }

    /** @return array<int, float> how much of each stock item these recipe lines use together */
    protected function amountsUsed($recipeLines): array
    {
        $amounts = [];
        foreach ($recipeLines as $line) {
            $amounts[$line->id] = round(($amounts[$line->id] ?? 0) + (float) $line->pivot->quantity_per_item, 4);
        }

        return array_filter($amounts, fn ($amount) => $amount > 0); // an option such as "no cheese" can take one off
    }

    /** What each dish costs to make at today's average stock costs. What past sales cost is in the stock history. */
    public function foodCosts(): array
    {
        return MenuItem::with(['category:id,name', 'inventoryItems', 'modifierGroups.options.inventoryItems', 'comboItems.menuItem.inventoryItems'])
            ->orderBy('name')
            ->get()
            ->map(fn (MenuItem $dish) => [
                'id' => $dish->id,
                'name' => $dish->name,
                'category' => $dish->category?->name,
                'is_combo' => $dish->isCombo(),
                ...$this->costOf($this->recipeLinesOf($dish), (float) $dish->price),
                // Each option on its own, on top of the plain dish.
                'options' => $dish->modifierGroups->flatMap(fn ($group) => $group->options
                    ->filter(fn ($option) => $group->pricing_mode === 'override' || (float) $option->price_delta != 0 || $option->inventoryItems->isNotEmpty())
                    ->map(fn ($option) => [
                        'id' => $option->id,
                        'group_name' => $group->name,
                        'name' => $option->name,
                        ...$this->costOf(
                            $dish->inventoryItems->concat($option->inventoryItems),
                            (float) $option->price_delta + ($group->pricing_mode === 'override' ? 0 : (float) $dish->price),
                        ),
                    ]))->values()->all(),
            ])
            ->all();
    }

    // A combo uses what its dishes use, without their options. Not known if one of them has no recipe.
    protected function recipeLinesOf(MenuItem $dish)
    {
        if (! $dish->isCombo()) {
            return $dish->inventoryItems;
        }
        if ($dish->comboItems->contains(fn ($part) => $part->menuItem->inventoryItems->isEmpty())) {
            return collect();
        }

        return $dish->comboItems->flatMap(fn ($part) => collect()->pad($part->quantity, $part->menuItem->inventoryItems)->flatten(1));
    }

    protected function costOf($recipeLines, float $price): array
    {
        $items = $recipeLines->keyBy('id');
        $amounts = $this->amountsUsed($recipeLines);
        $cost = $items->isEmpty() ? null : round(collect($amounts)->map(fn ($amount, $id) => $amount * (float) $items[$id]->cost_per_unit)->sum(), 2);

        return [
            'price' => $price,
            'cost' => $cost, // empty without a recipe: not known is not the same as free
            'profit' => $cost === null ? null : round($price - $cost, 2),
            'cost_percent' => $cost === null || $price <= 0 ? null : round($cost / $price * 100, 1),
            'items_without_cost' => $items->only(array_keys($amounts))->filter(fn ($item) => (float) $item->cost_per_unit <= 0)->pluck('name')->values()->all(),
        ];
    }

    protected function isOnPurchase(InventoryItem $item, array $statuses): bool
    {
        return PurchaseItem::where('inventory_item_id', $item->id)
            ->whereHas('purchase', fn ($query) => $query->whereIn('status', $statuses))
            ->exists();
    }

    protected function isUsedInRecipe(InventoryItem $item): bool
    {
        return $item->menuItems()->exists() || $item->modifierOptions()->exists();
    }

    public function deductForOrder(Order $order): void
    {
        $order->loadMissing(['items.menuItem.inventoryItems', 'items.modifiers']);
        $options = MenuItemModifierOption::with('inventoryItems')
            ->whereIn('id', $order->items->flatMap->modifiers->pluck('option_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        foreach ($order->items as $orderItem) {
            $menuItem = $orderItem->menuItem;
            if (! $menuItem) {
                continue;
            }

            $recipeLines = $menuItem->inventoryItems->concat(
                $orderItem->modifiers->flatMap(fn ($chosen) => $options->get($chosen->option_id)?->inventoryItems ?? [])
            );

            $cost = 0;
            foreach ($this->amountsUsed($recipeLines) as $inventoryItemId => $amount) {
                $inventoryItem = InventoryItem::query()->lockForUpdate()->findOrFail($inventoryItemId);
                $quantity = $amount * $orderItem->quantity;

                if ((float) $inventoryItem->current_stock < $quantity) {
                    throw ApiException::badRequest("Not enough '{$inventoryItem->name}' in stock for this order.");
                }

                $movement = $this->applyMovement(
                    $inventoryItem,
                    -$quantity,
                    'order_use',
                    (float) $inventoryItem->cost_per_unit,
                    'order_item',
                    $orderItem->id,
                    "Used for order #{$order->order_number}",
                    $order->placed_by_user_id,
                    $order->branch_id,
                );
                $cost -= (float) $movement->quantity_change * (float) $movement->unit_cost;
            }
            // Kept with the sale, so later cost changes do not alter it. Nothing means: not known.
            $orderItem->update(['cost' => $cost > 0 ? $cost : null]);
        }
    }

    public function restoreOrderStock(Order $order, string $movementType = 'order_return'): void
    {
        $orderItemIds = $order->items()->pluck('id');
        if ($orderItemIds->isEmpty()) {
            return;
        }

        $uses = InventoryTransaction::query()
            ->where('type', 'order_use')
            ->where('reference_type', 'order_item')
            ->whereIn('reference_id', $orderItemIds)
            ->get();

        foreach ($uses as $use) {
            $item = InventoryItem::withTrashed()->find($use->inventory_item_id);
            if (! $item) {
                continue;
            }

            $this->applyMovement(
                $item,
                abs((float) $use->quantity_change),
                $movementType,
                (float) $use->unit_cost,
                $movementType,
                $order->id,
                ucfirst(str_replace('_', ' ', $movementType))." for order #{$order->order_number}",
                $order->placed_by_user_id,
                $order->branch_id,
            );
        }
    }

    // The ingredients are gone either way, so the stock stays as it is; only the reason changes.
    public function markOrderStockWasted(Order $order): void
    {
        InventoryTransaction::query()
            ->where('type', 'order_use')
            ->where('reference_type', 'order_item')
            ->whereIn('reference_id', $order->items()->pluck('id'))
            ->update(['type' => 'wastage', 'reason' => 'cancelled_order', 'notes' => "Wasted: order #{$order->order_number} was cancelled after the kitchen started it"]);
    }

    public function addPurchaseStock(int $inventoryItemId, float $quantity, float $unitCost, int $purchaseId, string $purchaseNumber, ?int $userId, ?int $branchId, ?string $expiresOn = null): void
    {
        $item = InventoryItem::query()->lockForUpdate()->findOrFail($inventoryItemId);
        $this->applyMovement(
            $item,
            $quantity,
            'purchase',
            $unitCost,
            'purchase',
            $purchaseId,
            "Received purchase {$purchaseNumber}",
            $userId,
            $branchId,
            ['expires_on' => $expiresOn],
        );
    }

    /** Goes out at the price it was bought for, so the average becomes what it would be without it. */
    public function returnPurchaseStock(int $inventoryItemId, float $quantity, float $unitCost, int $purchaseId, string $notes, ?int $userId, ?int $branchId): void
    {
        $this->applyMovement(
            InventoryItem::withTrashed()->findOrFail($inventoryItemId),
            -$quantity,
            'purchase_return',
            $unitCost,
            'purchase',
            $purchaseId,
            $notes,
            $userId,
            $branchId,
        );
    }

    protected function applyMovement(
        InventoryItem $item,
        float $quantityChange,
        string $type,
        float $unitCost,
        ?string $referenceType,
        ?int $referenceId,
        ?string $notes,
        ?int $userId,
        ?int $branchId = null,
        array $details = [],
    ): InventoryTransaction {
        $quantityChange = round($quantityChange, 4); // as it is stored, so the balance is always the sum
        $itemQuery = $item->trashed() ? InventoryItem::withTrashed() : InventoryItem::query();
        $item = $itemQuery->lockForUpdate()->findOrFail($item->id);
        $oldStock = (float) $item->current_stock;
        $newStock = round($oldStock + $quantityChange, 4);

        if ($newStock < 0) {
            throw ApiException::badRequest("Not enough '{$item->name}' in stock.");
        }

        $oldCost = (float) $item->cost_per_unit;
        if ($quantityChange > 0 && $newStock > 0) {
            $unitCost = max(0, $unitCost);
            $item->cost_per_unit = round((($oldStock * $oldCost) + ($quantityChange * $unitCost)) / $newStock, 4);
        }

        if ($type === 'purchase_return' && $newStock > 0) {
            // Nothing sensible is left when most of the delivery was already used: keep the average then.
            $valueLeft = ($oldStock * $oldCost) + ($quantityChange * $unitCost);
            $item->cost_per_unit = $valueLeft > 0 ? round($valueLeft / $newStock, 4) : $oldCost;
        }

        $item->current_stock = $newStock;
        $item->saveQuietly(); // the stock movement below is the record, no audit entry needed

        if ($quantityChange < 0) {
            $this->useUpDeliveries($item, -$quantityChange, $oldStock, $details['reason'] ?? null, $type === 'purchase_return' ? $referenceId : null);
        }

        return InventoryTransaction::create([
            'inventory_item_id' => $item->id,
            'branch_id' => $branchId,
            'type' => $type,
            'quantity_change' => $quantityChange,
            'unit_cost' => $unitCost,
            'balance_after' => $newStock,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'notes' => $notes,
            'created_by_user_id' => $userId,
            'quantity_left' => $quantityChange > 0 && in_array($type, self::DELIVERIES, true) ? $quantityChange : null,
            ...$details,
        ]);
    }

    /**
     * Keeps track of what is left of each delivery, for the use-by dates. The item is locked by the caller.
     * shortcut: assumes what expires first is used first, and what has no date on the day it came.
     * Upgrade to batches chosen by staff if food law requires exact tracing.
     */
    protected function useUpDeliveries(InventoryItem $item, float $used, float $stockBefore, ?string $reason, ?int $returnedPurchaseId = null): void
    {
        $open = InventoryTransaction::query()->where('inventory_item_id', $item->id)->where('quantity_left', '>', 0)->get();
        $isExpired = $reason === 'expired';

        if (! $isExpired && ! $returnedPurchaseId) {
            // Stock from no known delivery goes first: returned, found in a count, or older than this tracking.
            $used -= min($used, max(0, $stockBefore - $open->sum(fn ($delivery) => (float) $delivery->quantity_left)));
        }

        $open = $open->sortBy(fn ($delivery) => [
            $returnedPurchaseId && ! ($delivery->reference_type === 'purchase' && (int) $delivery->reference_id === $returnedPurchaseId),
            $isExpired && ! $delivery->expires_on,
            ($delivery->expires_on ?? BusinessTime::local($delivery->created_at))->toDateString(),
            $delivery->id,
        ]);
        foreach ($open as $delivery) {
            $used = round($used, 4);
            if ($used <= 0) {
                break;
            }
            $taken = min($used, (float) $delivery->quantity_left);
            $delivery->update(['quantity_left' => round((float) $delivery->quantity_left - $taken, 4)]);
            $used -= $taken;
        }
    }

    protected function assertSkuAvailable(?string $sku, ?int $ignoreId = null): void
    {
        if (! $sku) {
            return;
        }

        $exists = InventoryItem::withTrashed()
            ->where('sku', $sku)
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw ApiException::badRequest('This item code is already in use.');
        }
    }
}

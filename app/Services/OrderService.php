<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Counter;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderCombo;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class OrderService
{
    private const MAX_SUBTOTAL = 9_999_999;

    protected const DETAIL_RELATIONS = [
        'items.modifiers', 'items.combo', 'customer', 'table:id,table_number', 'branch:id,name',
        'placedBy:id,name', 'statusHistory', 'payments', 'splitFrom:id,order_number', 'mergedInto:id,order_number',
    ];

    public function __construct(
        protected InventoryService $inventoryService,
        protected HeldOrderService $heldOrderService,
        protected TableService $tableService,
        protected CustomerService $customerService,
    ) {}

    // Counting every match would read years of orders at each refresh. It stops this many past the page shown.
    public const COUNT_AHEAD = 1000;

    public function list(array $filters = [])
    {
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 50)));
        $countTo = Paginator::resolveCurrentPage() * $perPage - $perPage + self::COUNT_AHEAD + 1;
        $direction = in_array($filters['sort'] ?? null, ['oldest', 'kitchen'], true) ? 'asc' : 'desc';

        $orders = Order::with([
            'table:id,table_number',
            'items.modifiers',
            'items.combo',
            // The kitchen screen asks every few seconds and shows none of these.
            ...(($filters['sort'] ?? null) === 'kitchen' ? [] : ['branch:id,name', 'placedBy:id,name', 'payments']),
        ])
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->inStatus(explode(',', $v)))
            ->when($filters['order_type'] ?? null, fn ($q, $v) => $q->where('order_type', $v))
            ->when($filters['table_id'] ?? null, fn ($q, $v) => $q->where('table_id', $v))
            ->when($filters['branch_id'] ?? null, fn ($q, $v) => $q->where('branch_id', $v))
            ->when($filters['customer_id'] ?? null, fn ($q, $v) => $q->where('customer_id', $v))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->whereIn('id', $this->matches($q, $search, $countTo, $direction)));
        $total = DB::query()->fromSub($orders->clone()->select('orders.id')->limit($countTo)->toBase(), 'matches')->count();

        return $orders
            // Far back in the list MySQL would otherwise sort every order there is.
            ->when(empty($orders->getQuery()->wheres), fn ($q) => $q->forceIndex('orders_created_at_index'))
            ->when(($filters['sort'] ?? null) === 'kitchen', fn ($q) => $q->orderByDesc('is_priority'))
            ->orderBy('created_at', $direction)
            ->orderBy('id', $direction)
            ->paginate($perPage, total: $total);
    }

    /**
     * The first orders found by number, name, phone or table. One search over all four reads every order ever made.
     * shortcut: goes by id, which is the order they were placed in. Orders imported later with older dates would need created_at.
     */
    protected function matches(Builder $orders, string $search, int $limit, string $direction): array
    {
        $find = fn ($filter, string $sort = 'id') => $filter($orders->clone()->withoutEagerLoads())
            ->orderBy($sort, $direction)->limit($limit)->pluck('id');
        $number = ltrim(trim($search), '#');
        $customers = Customer::where('phone_key', Customer::phoneKey($search))->pluck('id');
        $tables = DiningTable::where('table_number', 'like', "%{$search}%")->pluck('id');

        return collect()
            ->merge(ctype_digit($number) ? $find(fn ($q) => $q->where('order_number', 'like', "%{$number}%"), 'order_number') : [])
            ->merge($find(fn ($q) => $q->where('customer_name', 'like', "%{$search}%")->forceIndex('orders_customer_name_index')))
            ->merge($customers->isEmpty() ? [] : $find(fn ($q) => $q->whereIn('customer_id', $customers)))
            ->merge($tables->isEmpty() ? [] : $find(fn ($q) => $q->whereIn('table_id', $tables)))
            ->unique()->all();
    }

    public function statusCounts(?int $branchId = null): array
    {
        return Order::query()
            ->when($branchId, fn ($query, $id) => $query->where('branch_id', $id))
            ->whereIn('status', Order::OPEN_STATUSES)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->all();
    }

    public function find(int $id): Order
    {
        return Order::with(self::DETAIL_RELATIONS)->findOrFail($id);
    }

    // Sending the same idempotency key again returns the first order, so a
    // double tap or a retry on a bad connection cannot order the food twice.
    public function create(array $data, User $user): Order
    {
        $key = $data['idempotency_key'] ?? null;
        $existing = fn () => $key ? Order::with(self::DETAIL_RELATIONS)->where('idempotency_key', $key)->first() : null;

        if ($order = $existing()) {
            return $this->sameOrder($order, $data['items']);
        }

        $customer = $this->customerService->forPhone($data['customer_phone'] ?? null, $data['customer_name'] ?? null);
        try {
            return $this->place([...$data, 'customer_id' => $customer?->id, 'customer_name' => $data['customer_name'] ?? $customer?->name], $user);
        } catch (\Throwable $e) {
            // A refused order leaves no new customer behind (BUG-008).
            if ($customer?->wasRecentlyCreated && ! Order::where('customer_id', $customer->id)->exists()) {
                $customer->delete();
            }
            if ($e instanceof UniqueConstraintViolationException && $order = $existing()) {
                return $this->sameOrder($order, $data['items']);
            }
            throw $e;
        }
    }

    // The same key with other dishes or amounts is a different order, not a retry (BUG-012).
    protected function sameOrder(Order $order, array $items): Order
    {
        $sent = collect($items)->groupBy('menu_item_id')->map->sum('quantity')->sortKeys()->all();
        $kept = $order->items->whereNull('order_combo_id')->map->only('menu_item_id', 'quantity')
            ->concat($order->combos->map->only('menu_item_id', 'quantity'))
            ->groupBy('menu_item_id')->map->sum('quantity')->sortKeys()->all();
        if ($sent != $kept) {
            throw ApiException::conflict('This order key was already used for another order. Refresh and try again.');
        }

        return $order;
    }

    protected function place(array $data, User $user): Order
    {
        // Retried on deadlock: two orders can lock the same ingredients in a different order.
        return DB::transaction(function () use ($data, $user) {
            // Locked: a customer being deleted right now finishes first (BUG-027).
            if ($data['customer_id'] && ! Customer::query()->lockForUpdate()->find($data['customer_id'])) {
                throw ApiException::conflict('This customer was just removed. Place the order again.');
            }
            if (isset($data['held_order_id'])) {
                $this->heldOrderService->take($data['held_order_id']);
            }

            $table = null;

            if ($data['order_type'] === 'dine-in') {
                // Locked, so an order closing on this table right now cannot free it again afterwards.
                $table = DiningTable::query()->lockForUpdate()->findOrFail($data['table_id']);
                if ($table->joined_to_id) {
                    $table = DiningTable::query()->lockForUpdate()->findOrFail($table->joined_to_id);
                }
            }

            $location = $user->locationLimit();
            $branchId = $this->resolveBranchId($data['branch_id'] ?? $location, $table);
            if ($location && $branchId !== $location) {
                throw ApiException::forbidden('That table or location belongs to another location.');
            }

            [$orderItems, $subtotalAmount] = $this->buildOrderItems($data['items']);

            $restaurant = Restaurant::current();
            $taxRatePercent = $restaurant->settings['taxRatePercent'] ?? 0;
            $taxAmount = round($subtotalAmount * $taxRatePercent / 100, 2);
            $isDelivery = $data['order_type'] === 'delivery';
            $deliveryFee = $isDelivery ? (float) ($data['delivery_fee'] ?? 0) : 0;
            $totalAmount = round($subtotalAmount + $taxAmount + $deliveryFee, 2);

            $order = Order::create([
                'branch_id' => $branchId,
                'order_number' => $this->nextOrderNumber(),
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'order_type' => $data['order_type'],
                'table_id' => $table?->id,
                'customer_name' => $data['customer_name'],
                'customer_id' => $data['customer_id'],
                'placed_by_user_id' => $user->id,
                'status' => 'pending',
                'subtotal_amount' => $subtotalAmount,
                'tax_rate_percent' => $taxRatePercent,
                'tax_amount' => $taxAmount,
                'delivery_address' => $isDelivery ? $data['delivery_address'] : null,
                'delivery_fee' => $deliveryFee,
                'total_amount' => $totalAmount,
                'notes' => $data['notes'] ?? '',
            ]);

            $this->persistItems($order, $orderItems);
            $this->inventoryService->deductForOrder($order);
            $order->statusHistory()->create(['status' => 'pending']);

            $table?->update(['status' => 'occupied', 'reserved_for' => null]);

            $order->load(self::DETAIL_RELATIONS);

            return $order;
        }, attempts: 3);
    }

    /** @return array{customer_id: ?int, customer_name: ?string} */
    protected function customerOf(array $data): array
    {
        $name = $data['customer_name'] ?? null;
        $customer = $this->customerService->forPhone($data['customer_phone'] ?? null, $name);

        return ['customer_id' => $customer?->id, 'customer_name' => $name ?? $customer?->name];
    }

    public function setCustomer(Order $order, array $data): Order
    {
        $customer = $this->customerOf($data);

        DB::transaction(function () use ($order, $customer) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->closed_at || ! in_array($order->status, Order::OPEN_STATUSES)) {
                throw ApiException::badRequest('This order is finished, so its customer can no longer change.');
            }
            $order->update($customer);
        });

        return $this->find($order->id);
    }

    public function setDelivery(Order $order, array $data): Order
    {
        DB::transaction(function () use ($order, $data) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id)->load('payments');
            if ($order->order_type !== 'delivery') {
                throw ApiException::badRequest('This order is not a delivery.');
            }
            if ($order->closed_at || ! in_array($order->status, Order::OPEN_STATUSES)) {
                throw ApiException::badRequest('This order is finished, so its delivery can no longer change.');
            }

            $before = $order->only(['delivery_fee', 'total_amount']);
            $change = round((float) $data['delivery_fee'] - (float) $order->delivery_fee, 2);
            if ($change != 0) {
                $this->assertNotPaid($order, 'changing the delivery fee');
            }
            $order->update([...$data, 'rider_name' => $data['rider_name'] ?? null, 'total_amount' => round((float) $order->total_amount + $change, 2)]);
            if ($change != 0) {
                AuditLog::record('delivery_fee_changed', $order, $before, $order->only(['delivery_fee', 'total_amount']));
            }
        }, attempts: 3);

        return $this->find($order->id);
    }

    public function transitionStatus(Order $order, string $nextStatus, User $user): Order
    {
        Gate::forUser($user)->authorize(match ($nextStatus) {
            'served' => 'serve_orders',
            'cancelled' => 'cancel_new_orders',
            'completed' => 'take_payments',
            default => 'progress_orders',
        });

        DB::transaction(function () use ($order, $nextStatus, $user) {
            // Lock first, then check: the order passed in may already be out of date.
            $order = Order::query()->lockForUpdate()->findOrFail($order->id)->load('payments');
            $allowed = Order::STATUS_FLOW[$order->status] ?? [];

            if (! in_array($nextStatus, $allowed, true)) {
                $allowedText = $allowed ? implode(', ', $allowed) : 'no further changes';
                throw ApiException::badRequest(
                    "This order cannot be changed from '{$order->status}' to '{$nextStatus}'. Next steps: {$allowedText}."
                );
            }

            if ($nextStatus === 'completed' && $order->balanceDue() > 0) {
                throw ApiException::badRequest('Take the payment first. A served order completes by itself once it is paid.');
            }
            if ($nextStatus === 'cancelled') {
                if ($order->status !== 'pending' && ! $user->can('cancel_started_orders')) {
                    throw ApiException::forbidden('The kitchen has started this order. Ask a manager or the owner to cancel it.');
                }
                $this->assertNotPaid($order, 'cancelling');
                // Cooked food cannot go back on the shelf.
                $order->status === 'pending'
                    ? $this->inventoryService->restoreOrderStock($order)
                    : $this->inventoryService->markOrderStockWasted($order);
                AuditLog::record('order_cancelled', $order, ['status' => $order->status, 'total_amount' => $order->total_amount]);
            }

            // Moving the whole order on moves every dish on.
            if (in_array($nextStatus, ['preparing', 'ready'], true)) {
                $this->progress($order->items()->get(), $nextStatus);
            }

            $this->applyStatus($order, $nextStatus);
            $this->closeIfSettled($order);
        }, attempts: 3);

        $order->refresh()->load(self::DETAIL_RELATIONS);

        return $order;
    }

    // One station starts or finishes its dishes; the order follows the dishes.
    public function progressItems(Order $order, array $itemIds, string $status): Order
    {
        return $this->changeInKitchen($order, function (Order $order) use ($itemIds, $status) {
            $this->assertInKitchen($order);
            $this->progress($this->chosenItems($order, $itemIds), $status);
            $this->followItems($order);
        });
    }

    // Takes back a wrong "ready" for some dishes or, without dishes, a wrong "served".
    public function recall(Order $order, array $itemIds): Order
    {
        return $this->changeInKitchen($order, function (Order $order) use ($itemIds) {
            if ($itemIds) {
                $this->assertInKitchen($order);
                $this->chosenItems($order, $itemIds)->whereNotNull('ready_at')->each->update(['ready_at' => null]);
                $this->followItems($order);
            } elseif ($order->status === 'served') {
                if ($order->split_from_order_id || Order::where('split_from_order_id', $order->id)->exists()) {
                    throw ApiException::badRequest('The bill of this order was split, so it cannot come back to the kitchen. Place a new order instead.');
                }
                $this->applyStatus($order, 'ready');
            } elseif (in_array($order->status, ['completed', 'cancelled'], true)) {
                throw ApiException::badRequest("This order is {$order->status}, so it cannot come back to the kitchen. Place a new order instead.");
            }
        });
    }

    public function setPriority(Order $order, bool $isPriority): Order
    {
        return $this->changeInKitchen($order, function (Order $order) use ($isPriority) {
            $this->assertInKitchen($order);
            $order->update(['is_priority' => $isPriority]);
        });
    }

    protected function changeInKitchen(Order $order, callable $change): Order
    {
        DB::transaction(fn () => $change(Order::query()->lockForUpdate()->findOrFail($order->id)), attempts: 3);

        return $order->refresh()->load(self::DETAIL_RELATIONS);
    }

    protected function assertInKitchen(Order $order): void
    {
        if (! in_array($order->status, ['pending', 'preparing', 'ready'], true)) {
            throw ApiException::badRequest("The kitchen is done with this order. It is already {$order->status}.");
        }
    }

    protected function chosenItems(Order $order, array $itemIds): Collection
    {
        $items = $order->items()->whereKey($itemIds)->get();
        if ($items->count() !== count(array_unique($itemIds))) {
            throw ApiException::badRequest('This order was changed. Look at it again before you go on.');
        }

        return $items;
    }

    // Only forwards: a second tap, or a tap on a screen that is behind, changes nothing.
    protected function progress(Collection $items, string $status): void
    {
        foreach ($items->whereNull('ready_at') as $item) {
            $item->update([
                'started_at' => $item->started_at ?? now(),
                'ready_at' => $status === 'ready' ? now() : null,
            ]);
        }
    }

    protected function followItems(Order $order): void
    {
        $items = $order->items()->get();
        $status = match (true) {
            $items->every(fn ($item) => $item->ready_at !== null) => 'ready',
            $items->contains(fn ($item) => $item->started_at !== null) => 'preparing',
            default => 'pending',
        };

        if ($order->status === 'pending' && $status === 'ready') {
            $this->applyStatus($order, 'preparing');
        }
        if ($order->status !== $status) {
            $this->applyStatus($order, $status);
        }
    }

    protected function applyStatus(Order $order, string $status): void
    {
        $order->update(['status' => $status]);
        $order->statusHistory()->create(['status' => $status]);

        if ($order->table_id && in_array($status, ['completed', 'cancelled'], true)) {
            $this->tableService->release($order->table_id, wasUsed: $status === 'completed');
        }
    }

    // An order becomes a sale once it is both served and fully paid, in either order.
    // Call with the order locked and its payments loaded.
    public function closeIfSettled(Order $order): void
    {
        if ($order->closed_at || $order->balanceDue() > 0) {
            return;
        }
        if ($order->status === 'served') {
            $this->applyStatus($order, 'completed');
        }
        if ($order->status === 'completed') {
            $order->update(['closed_at' => now()]);
        }
    }

    protected function assertNotPaid(Order $order, string $action): void
    {
        if ($order->paidAmount() > 0) {
            throw ApiException::badRequest("This order has a payment. Refund it before {$action}.");
        }
    }

    public function cancel(Order $order, User $user): Order
    {
        return $this->transitionStatus($order, 'cancelled', $user);
    }

    public function reallocateTable(Order $order, int $tableId): Order
    {
        if ($order->order_type !== 'dine-in' || in_array($order->status, ['completed', 'cancelled'], true)) {
            throw ApiException::badRequest('Only open dine-in orders can be moved to another table.');
        }

        DB::transaction(function () use ($order, $tableId) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $table = DiningTable::query()->lockForUpdate()->findOrFail($tableId);

            if ($order->order_type !== 'dine-in' || in_array($order->status, ['completed', 'cancelled'], true)) {
                throw ApiException::badRequest('Only open dine-in orders can be moved to another table.');
            }

            if ((int) $table->branch_id !== (int) $order->branch_id) {
                throw ApiException::badRequest('The new table must be in the same location as the order.');
            }

            if ($table->id !== $order->table_id && $table->status !== 'available') {
                throw ApiException::badRequest('The selected table is not available.');
            }

            $occupiedByAnotherOrder = Order::query()
                ->where('table_id', $table->id)
                ->where('id', '!=', $order->id)
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->exists();
            if ($occupiedByAnotherOrder) {
                throw ApiException::badRequest('The selected table already has an open order.');
            }

            $previousTableId = $order->table_id;
            $order->update(['table_id' => $table->id]);
            $table->update(['status' => 'occupied']);

            if ($previousTableId && $previousTableId !== $table->id) {
                $this->tableService->release($previousTableId);
            }
        }, attempts: 3);

        $order->refresh()->load(self::DETAIL_RELATIONS);

        return $order;
    }

    /**
     * Moves the given dishes to a new bill. Tax and discount go along in proportion and the
     * first bill keeps the rest, so the two always add up to what it was.
     *
     * @param  list<array{id: int, quantity: int}>  $lines
     */
    public function split(Order $order, array $lines, string $key): Order
    {
        $existing = fn () => Order::with(self::DETAIL_RELATIONS)->where('idempotency_key', $key)->first();

        if ($bill = $existing()) {
            return $bill;
        }

        try {
            return DB::transaction(function () use ($order, $lines, $key) {
                $order = Order::query()->lockForUpdate()->findOrFail($order->id)->load('payments');
                $this->assertBillCanChange($order);

                $items = $order->items()->with('modifiers')->get()->keyBy('id');
                $before = ['total_amount' => $order->total_amount];
                $subtotal = 0;
                foreach ($lines as ['id' => $id, 'quantity' => $quantity]) {
                    $item = $items->get($id);
                    if (! $item || $quantity > $item->quantity) {
                        throw ApiException::badRequest('This order was changed. Look at it again before you go on.');
                    }
                    // Rounded per line, as moveItem does, so the lines of both bills add up.
                    $subtotal += round((float) $item->subtotal * $quantity / $item->quantity, 2);
                }
                if (array_sum(array_column($lines, 'quantity')) === (int) $items->sum('quantity')) {
                    throw ApiException::badRequest('Leave at least one dish on the first bill.');
                }

                $comboShares = $this->comboShares($order, $items, array_column($lines, 'quantity', 'id'));

                $subtotal = round($subtotal, 2);
                $share = (float) $order->subtotal_amount > 0 ? $subtotal / (float) $order->subtotal_amount : 0;
                $tax = round((float) $order->tax_amount * $share, 2);
                $discount = round((float) $order->discount_amount * $share, 2);

                $bill = new Order([
                    ...$order->only(['branch_id', 'order_type', 'table_id', 'customer_name', 'customer_id', 'placed_by_user_id', 'status', 'tax_rate_percent', 'discount_reason', 'discounted_by_user_id', 'notes', 'delivery_address', 'rider_name']), // the fee stays on the first bill
                    'order_number' => $this->nextOrderNumber(),
                    'idempotency_key' => $key,
                    'split_from_order_id' => $order->id,
                    'subtotal_amount' => $subtotal,
                    'tax_amount' => $tax,
                    'discount_amount' => $discount,
                    'total_amount' => round($subtotal + $tax - $discount, 2),
                ]);
                $bill->created_at = $order->created_at;
                $bill->save();
                $bill->statusHistory()->create(['status' => $bill->status]);

                $comboIds = [];
                foreach ($comboShares as [$combo, $count]) {
                    $comboIds[$combo->id] = $this->moveCombo($combo, $count, $bill)->id;
                }
                foreach ($lines as ['id' => $id, 'quantity' => $quantity]) {
                    $this->moveItem($items[$id], $quantity, $bill, $comboIds[$items[$id]->order_combo_id] ?? null);
                }

                $order->update([
                    'subtotal_amount' => round((float) $order->subtotal_amount - $subtotal, 2),
                    'tax_amount' => round((float) $order->tax_amount - $tax, 2),
                    'discount_amount' => round((float) $order->discount_amount - $discount, 2),
                    'total_amount' => round((float) $order->total_amount - (float) $bill->total_amount, 2),
                ]);
                AuditLog::record('order_split', $order, $before, [
                    'total_amount' => $order->total_amount, 'new_order' => $bill->order_number, 'new_total_amount' => $bill->total_amount,
                ]);

                return $bill->load(self::DETAIL_RELATIONS);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $e) {
            return $existing() ?? throw $e;
        }
    }

    /** How many of each combo move. A combo is one price, so its dishes stay together. */
    protected function comboShares(Order $order, Collection $items, array $moving): array
    {
        $shares = [];
        foreach ($order->combos()->get() as $combo) {
            $counts = $items->where('order_combo_id', $combo->id)
                ->map(fn ($item) => ($moving[$item->id] ?? 0) * $combo->quantity / $item->quantity)->unique();
            if ($counts->count() !== 1 || $counts->first() != (int) $counts->first()) {
                throw ApiException::badRequest("The dishes of '{$combo->name}' have to stay together.");
            }
            if ($counts->first() > 0) {
                $shares[] = [$combo, (int) $counts->first()];
            }
        }

        return $shares;
    }

    protected function moveCombo(OrderCombo $combo, int $count, Order $bill): OrderCombo
    {
        if ($count === $combo->quantity) {
            $combo->update(['order_id' => $bill->id]);

            return $combo;
        }
        $combo->update(['quantity' => $combo->quantity - $count]);
        $copy = $combo->replicate()->fill(['order_id' => $bill->id, 'quantity' => $count]);
        $copy->save();

        return $copy;
    }

    protected function moveItem(OrderItem $item, int $quantity, Order $bill, ?int $comboId): void
    {
        if ($quantity === $item->quantity) {
            $item->update(['order_id' => $bill->id]);

            return;
        }

        $share = $quantity / $item->quantity;
        $part = [
            'quantity' => $quantity,
            'subtotal' => round((float) $item->subtotal * $share, 2),
            'cost' => $item->cost === null ? null : round((float) $item->cost * $share, 4),
        ];
        $copy = $item->replicate()->fill(['order_id' => $bill->id, 'order_combo_id' => $comboId, ...$part]);
        $copy->save();
        foreach ($item->modifiers as $modifier) {
            $modifier->replicate()->fill(['order_item_id' => $copy->id])->save();
        }

        $item->update([
            'quantity' => $item->quantity - $quantity,
            'subtotal' => round((float) $item->subtotal - $part['subtotal'], 2),
            'cost' => $item->cost === null ? null : round((float) $item->cost - $part['cost'], 4),
        ]);
    }

    /** Puts the dishes of the other orders at this table on one bill. The emptied orders stay, pointing to it. */
    public function merge(Order $order, array $otherIds): Order
    {
        DB::transaction(function () use ($order, $otherIds) {
            $orders = Order::query()->whereKey([$order->id, ...$otherIds])->orderBy('id')->lockForUpdate()->get()->load('payments')->keyBy('id');
            $order = $orders->pull($order->id);
            if ($orders->count() !== count($otherIds)) {
                throw ApiException::badRequest('These orders were changed. Look at them again before you go on.');
            }
            $this->assertBillCanChange($order);
            $before = ['total_amount' => $order->total_amount];

            foreach ($orders as $other) {
                $this->assertBillCanChange($other);
                if (! $order->table_id || $other->table_id !== $order->table_id) {
                    throw ApiException::badRequest('Only orders at the same table can share a bill. Join the tables first.');
                }
                if ((float) $other->discount_amount > 0) {
                    throw ApiException::badRequest("Order #{$other->order_number} has a discount. Take it off first, then give one on the shared bill.");
                }
                if ($other->tax_rate_percent !== $order->tax_rate_percent) {
                    throw ApiException::badRequest('The tax rate changed between these orders, so they need their own bills.');
                }

                $other->items()->update(['order_id' => $order->id]);
                $other->combos()->update(['order_id' => $order->id]);
                foreach (['subtotal_amount', 'tax_amount', 'total_amount'] as $column) {
                    $order->$column = round((float) $order->$column + (float) $other->$column, 2);
                }
                if (! $order->customer_id && $other->customer_id) {
                    $order->fill(['customer_id' => $other->customer_id, 'customer_name' => $order->customer_name ?? $other->customer_name]);
                }
                $order->save();
                $other->update(['subtotal_amount' => 0, 'tax_amount' => 0, 'total_amount' => 0, 'merged_into_order_id' => $order->id]);
                $this->applyStatus($other, 'cancelled');
            }
            AuditLog::record('orders_merged', $order, $before, ['total_amount' => $order->total_amount, 'orders' => $orders->pluck('order_number')->all()]);
        }, attempts: 3);

        return $this->find($order->id);
    }

    // Once served the kitchen is done, so it never sees one ticket become two.
    protected function assertBillCanChange(Order $order): void
    {
        if ($order->status !== 'served') {
            throw ApiException::badRequest($order->status === 'completed' || $order->status === 'cancelled'
                ? "Order #{$order->order_number} is already {$order->status}."
                : "Mark order #{$order->order_number} as served first. Then its bill can be changed.");
        }
        $this->assertNotPaid($order, 'changing its bill');
    }

    public function updateItems(Order $order, array $items): Order
    {
        return DB::transaction(function () use ($order, $items) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->status !== 'pending') {
                throw ApiException::badRequest("Only new orders can be edited. This order is '{$order->status}'.");
            }
            $this->assertNotPaid($order->load('payments'), 'editing');

            $describe = fn ($lines) => $lines->map(fn ($line) => "{$line->quantity}x {$line->name}")->all();
            $before = ['total_amount' => $order->total_amount, 'items' => $describe($order->items()->get())];

            // What was ordered in time can stay on the order after serving ends.
            $ordered = [...$order->items()->pluck('menu_item_id'), ...$order->combos()->pluck('menu_item_id')];
            [$orderItems, $subtotalAmount] = $this->buildOrderItems($items, $ordered);

            $restaurant = Restaurant::current();
            $taxRatePercent = $restaurant->settings['taxRatePercent'] ?? 0;
            $taxAmount = round($subtotalAmount * $taxRatePercent / 100, 2);

            $this->inventoryService->restoreOrderStock($order, 'order_edit_return');
            $order->items()->delete(); // cascades to modifiers via FK
            $order->combos()->delete();
            $this->persistItems($order, $orderItems);
            $this->inventoryService->deductForOrder($order->fresh());

            $order->update([
                'subtotal_amount' => $subtotalAmount,
                'tax_rate_percent' => $taxRatePercent,
                'tax_amount' => $taxAmount,
                // A discount was agreed for the old items, so it has to be given again.
                'discount_amount' => 0,
                'discount_reason' => null,
                'discounted_by_user_id' => null,
                'total_amount' => round($subtotalAmount + $taxAmount + (float) $order->delivery_fee, 2),
            ]);

            $order->load(self::DETAIL_RELATIONS);
            AuditLog::record('order_edited', $order, $before, ['total_amount' => $order->total_amount, 'items' => $describe($order->items)]);

            return $order;
        }, attempts: 3);
    }

    protected function persistItems(Order $order, array $orderItems): void
    {
        $combos = [];
        foreach ($orderItems as $itemData) {
            if ($combo = $itemData['combo'] ?? null) {
                $combos[$combo['key']] ??= $order->combos()->create(Arr::except($combo, 'key'));
            }
            $orderItem = $order->items()->create([
                'menu_item_id' => $itemData['menu_item_id'],
                'name' => $itemData['name'],
                'price' => $itemData['price'],
                'quantity' => $itemData['quantity'],
                'subtotal' => $itemData['subtotal'],
                'notes' => $itemData['notes'],
                'station_id' => $itemData['station_id'],
                'order_combo_id' => $combo ? $combos[$combo['key']]->id : null,
                'combo_item_id' => $itemData['combo_item_id'] ?? null,
            ]);

            foreach ($itemData['selected_modifiers'] as $mod) {
                $orderItem->modifiers()->create($mod);
            }
        }
    }

    /** @param array $ordered dishes already on the order being edited, which may be past their serving time */
    protected function buildOrderItems(array $requestedItems, array $ordered = []): array
    {
        $menuItemIds = collect($requestedItems)->pluck('menu_item_id')->unique();

        $menuItems = MenuItem::with(['modifierGroups.options', 'category', 'comboItems.menuItem' => ['modifierGroups.options', 'category']])
            ->whereIn('id', $menuItemIds)
            ->get()
            ->keyBy('id');

        if ($menuItems->count() !== $menuItemIds->count()) {
            throw ApiException::badRequest('One or more items could not be found. Refresh the menu and try again.');
        }

        $orderItems = [];
        $subtotalAmount = 0;

        foreach ($requestedItems as $index => $requested) {
            $menuItem = $menuItems->get($requested['menu_item_id']);

            if (! $menuItem->isInStock()) {
                throw ApiException::badRequest("'{$menuItem->name}' is currently unavailable");
            }
            if (! $menuItem->isServedNow() && ! in_array($menuItem->id, $ordered)) {
                throw ApiException::badRequest("'{$menuItem->name}' is not served now. It is served: {$menuItem->servingTimes()->text()}.");
            }

            if ($menuItem->isCombo()) {
                $lines = $this->buildComboLines($menuItem, $requested, $index);
                $orderItems = [...$orderItems, ...$lines];
                $subtotalAmount += array_sum(array_column($lines, 'subtotal'));

                continue;
            }

            $selectedModifiers = $this->buildSelectedModifiers($menuItem, $requested['selected_modifiers'] ?? []);
            $unitPrice = $this->computeUnitPrice((float) $menuItem->price, $selectedModifiers);
            $subtotal = $unitPrice * $requested['quantity'];

            $orderItems[] = [
                'menu_item_id' => $menuItem->id,
                'name' => $menuItem->name,
                'price' => $menuItem->price,
                'quantity' => $requested['quantity'],
                'subtotal' => $subtotal,
                'notes' => $requested['notes'] ?? '',
                'station_id' => $menuItem->station_id ?? $menuItem->category->station_id,
                'selected_modifiers' => $selectedModifiers,
            ];

            $subtotalAmount += $subtotal;
        }

        // Orders store totals up to 99,999,999.99; keep room for tax and the delivery fee (BUG-003).
        if ($subtotalAmount > self::MAX_SUBTOTAL) {
            throw ApiException::badRequest('This order is too large. Split it into smaller orders.');
        }

        return [$orderItems, round($subtotalAmount, 2)];
    }

    /**
     * What these items cost now, as a guest reads it, with the checks of a real order.
     *
     * @return array{lines: list<array>, total_amount: float}
     */
    public function quote(array $items): array
    {
        $lines = [];
        foreach ($items as $item) {
            [$dishes, $subtotal] = $this->buildOrderItems([$item]);
            $combo = $dishes[0]['combo'] ?? null;
            $lines[] = [
                'name' => $combo['name'] ?? $dishes[0]['name'],
                'quantity' => (int) $item['quantity'],
                'details' => array_values(array_filter(array_map(function ($dish) use ($combo) {
                    $options = implode(', ', array_column($dish['selected_modifiers'], 'option_name'));

                    return $combo ? "{$dish['quantity']}× {$dish['name']}".($options ? ": $options" : '') : $options;
                }, $dishes))),
                'subtotal' => $subtotal,
            ];
        }
        $subtotal = round(array_sum(array_column($lines, 'subtotal')), 2);
        $tax = round($subtotal * (Restaurant::current()->settings['taxRatePercent'] ?? 0) / 100, 2);

        return ['lines' => $lines, 'total_amount' => round($subtotal + $tax, 2)];
    }

    /**
     * The dishes of a combo as order lines of their own, so stations, stock, cost and reports work as
     * for any dish. They share the combo price in proportion to their own prices, to the cent.
     * Larger sizes and paid extras come on top.
     */
    protected function buildComboLines(MenuItem $combo, array $requested, int $key): array
    {
        $count = $requested['quantity'];
        $weights = $combo->comboItems->map(fn ($part) => $part->menuItem->startingPrice() * $part->quantity);
        if ($weights->sum() <= 0) {
            $weights = $weights->map(fn () => 1);
        }
        $price = round((float) $combo->price * $count, 2);
        $shares = $weights->map(fn ($weight) => round($price * $weight / $weights->sum(), 2))->all();
        // The cents lost in rounding go to the dearest dish.
        $shares[$weights->search($weights->max())] += $price - array_sum($shares);

        $lines = [];
        foreach ($combo->comboItems as $i => $part) {
            $dish = $part->menuItem;
            $choices = collect($requested['selected_modifiers'] ?? [])->where('combo_item_id', $part->id)->all();
            $selected = $this->buildSelectedModifiers($dish, $choices);
            $extra = max(0, $this->computeUnitPrice((float) $dish->price, $selected) - $dish->startingPrice());
            $quantity = $part->quantity * $count;
            $subtotal = round($shares[$i] + $extra * $quantity, 2);

            $lines[] = [
                'menu_item_id' => $dish->id,
                'name' => $dish->name,
                'price' => round($subtotal / $quantity, 2),
                'quantity' => $quantity,
                'subtotal' => $subtotal,
                'notes' => $requested['notes'] ?? '',
                'station_id' => $dish->station_id ?? $dish->category->station_id,
                'selected_modifiers' => $selected,
                'combo_item_id' => $part->id,
                'combo' => ['key' => $key, 'menu_item_id' => $combo->id, 'name' => $combo->name, 'quantity' => $count],
            ];
        }

        return $lines;
    }

    protected function buildSelectedModifiers(MenuItem $menuItem, array $requestedModifiers): array
    {
        $requestedByGroup = collect($requestedModifiers)->groupBy('group_id');
        $selected = [];

        foreach ($menuItem->modifierGroups as $group) {
            $chosen = $requestedByGroup->get($group->id, collect());

            if ($group->is_required && $chosen->isEmpty()) {
                throw ApiException::badRequest("Choose an option for '{$group->name}' on '{$menuItem->name}'.");
            }
            if ($group->selection_type === 'single' && $chosen->count() > 1) {
                throw ApiException::badRequest("Choose only one option for '{$group->name}'.");
            }

            foreach ($chosen as $req) {
                $option = $group->options->firstWhere('id', $req['option_id']);

                if (! $option) {
                    throw ApiException::badRequest("That choice is no longer available for '{$menuItem->name}'. Refresh the menu and try again.");
                }

                $selected[] = [
                    'group_id' => $group->id,
                    'option_id' => $option->id,
                    'group_name' => $group->name,
                    'option_name' => $option->name,
                    'price_delta' => $option->price_delta,
                    'pricing_mode' => $group->pricing_mode,
                ];
            }
        }

        return $selected;
    }

    // 'override' replaces the running base price; 'additive' adds to
    // it. Identical rule to the Node version's fix for the
    // "Small = 100, not 299+100" pricing bug.
    protected function computeUnitPrice(float $basePrice, array $selectedModifiers): float
    {
        $effectiveBase = $basePrice;
        $additiveTotal = 0;

        foreach ($selectedModifiers as $mod) {
            if ($mod['pricing_mode'] === 'override') {
                $effectiveBase = (float) $mod['price_delta'];
            } else {
                $additiveTotal += (float) $mod['price_delta'];
            }
        }

        // Options may lower the price, never below nothing.
        return max(0, $effectiveBase + $additiveTotal);
    }

    protected function resolveBranchId(?int $requestedId, ?DiningTable $table): int
    {
        $branchId = $table ? $table->branch_id : $requestedId;

        if ($branchId) {
            return Branch::find($branchId)?->id
                ?? throw ApiException::badRequest('That location is not part of this restaurant.');
        }
        if (Branch::count() > 1) {
            throw ApiException::badRequest($table
                ? 'Choose a location for this table before taking orders.'
                : 'Choose a location before placing this order.');
        }

        return Branch::main()->id;
    }

    protected function nextOrderNumber(): int
    {
        $key = 'order_number';

        // Update before anything else: it locks the row outright. Reading or
        // inserting first lets two simultaneous orders deadlock.
        $counter = Counter::where('key', $key);
        if (! $counter->increment('seq')) {
            Counter::query()->insertOrIgnore(['key' => $key, 'seq' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $counter->increment('seq');
        }

        return (int) $counter->value('seq');
    }
}
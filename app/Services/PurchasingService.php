<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\PurchaseDelivery;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\Supplier;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Units;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class PurchasingService
{
    private const DETAIL_RELATIONS = [
        'supplier:id,name', 'branch:id,name', 'items.inventoryItem:id,name,unit',
        'payments.createdBy:id,name', 'deliveries.items', 'deliveries.createdBy:id,name',
    ];

    public function __construct(protected InventoryService $inventoryService, protected ExpenseService $expenseService) {}

    /** `balance` is what we owe, below zero when they owe us. `credit` can pay another purchase. */
    public function suppliers()
    {
        $balances = $this->supplierBalances();

        return Supplier::withCount('purchases')->orderBy('name')->get()->each(function (Supplier $supplier) use ($balances) {
            $supplier->setAttribute('balance', round((float) ($balances[$supplier->id]->balance ?? 0), 2));
            $supplier->setAttribute('credit', round((float) ($balances[$supplier->id]->credit ?? 0), 2));
        });
    }

    /** Deliveries less returns and payments: the only definition of what is owed. */
    protected function purchaseBalances()
    {
        $entries = DB::table('purchase_deliveries')->select('purchase_id', 'amount')
            ->unionAll(DB::table('purchase_payments')->selectRaw('purchase_id, -amount'));

        return DB::query()->fromSub($entries, 'entries')
            ->join('purchases', 'purchases.id', '=', 'entries.purchase_id')
            ->selectRaw('purchases.id as purchase_id, purchases.supplier_id, SUM(entries.amount) as balance')
            ->groupBy('purchases.id', 'purchases.supplier_id');
    }

    protected function supplierBalances()
    {
        return DB::query()->fromSub($this->purchaseBalances(), 'purchase_balances')
            ->selectRaw('supplier_id, SUM(balance) as balance, SUM(CASE WHEN balance < 0 THEN -balance ELSE 0 END) as credit')
            ->groupBy('supplier_id')
            ->get()
            ->keyBy('supplier_id');
    }

    /** Everything that changed what we owe this supplier, oldest first, with the balance after each line. */
    public function statement(Supplier $supplier, string $from, string $to): array
    {
        $entries = DB::table('purchase_deliveries')
            ->join('purchases', 'purchases.id', '=', 'purchase_deliveries.purchase_id')
            ->where('purchases.supplier_id', $supplier->id)
            ->selectRaw('purchase_deliveries.happened_on as happened_on, purchase_deliveries.created_at as created_at, purchase_deliveries.type as type, NULL as method,
                purchases.purchase_number as purchase_number, purchase_deliveries.reference as reference, purchase_deliveries.notes as notes, purchase_deliveries.amount as amount')
            ->unionAll(DB::table('purchase_payments')
                ->join('purchases', 'purchases.id', '=', 'purchase_payments.purchase_id')
                ->where('purchases.supplier_id', $supplier->id)
                ->where('purchase_payments.method', '!=', 'supplier_credit') // moves between two purchases: nothing changes here
                ->selectRaw("purchase_payments.paid_at, purchase_payments.created_at, CASE WHEN purchase_payments.amount < 0 THEN 'refund' ELSE 'payment' END, purchase_payments.method,
                    purchases.purchase_number, purchase_payments.reference, purchase_payments.notes, -purchase_payments.amount"));
        $all = fn () => DB::query()->fromSub($entries, 'entries');

        $balance = $opening = round((float) $all()->whereDate('happened_on', '<', $from)->sum('amount'), 2);
        $lines = $all()
            ->whereDate('happened_on', '>=', $from)->whereDate('happened_on', '<=', $to)
            ->orderBy('happened_on')->orderBy('created_at')
            ->get()
            ->map(function ($line) use (&$balance) {
                $balance = round($balance + $line->amount, 2);

                return [...(array) $line, 'happened_on' => substr($line->happened_on, 0, 10), 'amount' => (float) $line->amount, 'balance' => $balance];
            })
            ->all();

        return [
            'supplier' => ['id' => $supplier->id, 'name' => $supplier->name],
            'opening_balance' => $opening,
            'lines' => $lines,
            'closing_balance' => $balance,
        ];
    }

    /** What this item cost each time it was bought, newest first, per stock unit, before tax and discount. */
    public function prices(InventoryItem $item): array
    {
        return PurchaseItem::query()
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')
            ->where('purchase_items.inventory_item_id', $item->id)
            ->whereHas('deliveryItems')
            ->orderByDesc('purchases.purchase_date')->orderByDesc('purchases.id')
            ->limit(50)
            ->get(['purchase_items.*', 'purchases.purchase_date', 'purchases.purchase_number', 'suppliers.name as supplier_name'])
            ->map(fn (PurchaseItem $line) => [
                'id' => $line->id,
                'purchased_on' => substr($line->purchase_date, 0, 10),
                'purchase_number' => $line->purchase_number,
                'supplier_name' => $line->supplier_name,
                'quantity' => (float) $line->quantity,
                'unit' => $line->unit,
                'unit_cost' => (float) $line->unit_cost,
                'cost_per_stock_unit' => round((float) $line->unit_cost * (float) $line->quantity / $this->stockQuantity($line), 6),
            ])
            ->all();
    }

    public function createSupplier(array $data): Supplier
    {
        return Supplier::create([...$data, 'is_active' => true]);
    }

    public function updateSupplier(Supplier $supplier, array $data): Supplier
    {
        $supplier->update($data);

        return $supplier->fresh()->loadCount('purchases');
    }

    public function purchases(array $filters = [])
    {
        return Purchase::query()
            ->with(self::DETAIL_RELATIONS)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['supplier_id'] ?? null, fn ($query, $supplierId) => $query->where('supplier_id', $supplierId))
            ->when($filters['from'] ?? null, fn ($query, $date) => $query->whereDate('purchase_date', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, $date) => $query->whereDate('purchase_date', '<=', $date))
            ->orderByDesc('purchase_date')
            ->orderByDesc('id')
            ->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 50))))
            ->through(fn (Purchase $purchase) => $this->presentPurchase($purchase));
    }

    public function findPurchase(Purchase $purchase): array
    {
        return $this->presentPurchase($purchase->load(self::DETAIL_RELATIONS));
    }

    public function createPurchase(array $data, User $user): array
    {
        return DB::transaction(function () use ($data, $user) {
            $supplier = $this->findSupplier($data['supplier_id'] ?? null);
            $branch = $this->findBranch($data['branch_id'] ?? null);
            [$lines, $subtotal] = $this->prepareLines($data['items']);
            $tax = (float) ($data['tax_amount'] ?? 0);
            $discount = (float) ($data['discount_amount'] ?? 0);
            $total = round($subtotal + $tax - $discount, 2);

            if ($discount > $subtotal + $tax) {
                throw ApiException::badRequest('The discount cannot be greater than the purchase total.');
            }

            $purchase = Purchase::create([
                'branch_id' => $branch?->id,
                'supplier_id' => $supplier?->id,
                'created_by_user_id' => $user->id,
                'status' => 'draft',
                'purchase_date' => $data['purchase_date'],
                'supplier_invoice_number' => $data['supplier_invoice_number'] ?? null,
                'subtotal_amount' => $subtotal,
                'tax_amount' => $tax,
                'discount_amount' => $discount,
                'total_amount' => $total,
                'notes' => $data['notes'] ?? null,
            ]);
            $purchase->update(['purchase_number' => 'PO-'.str_pad((string) $purchase->id, 6, '0', STR_PAD_LEFT)]);
            $purchase->items()->createMany($lines);

            return $this->findPurchase($purchase->fresh());
        });
    }

    public function updateDraft(Purchase $purchase, array $data): array
    {
        return DB::transaction(function () use ($purchase, $data) {
            $purchase = Purchase::query()->lockForUpdate()->findOrFail($purchase->id);
            if ($purchase->status !== 'draft') {
                throw ApiException::badRequest('Only draft purchases can be changed.');
            }

            if (array_key_exists('supplier_id', $data)) {
                $data['supplier_id'] = $this->findSupplier($data['supplier_id'])?->id;
            }
            if (array_key_exists('branch_id', $data)) {
                $data['branch_id'] = $this->findBranch($data['branch_id'])?->id;
            }

            if (array_key_exists('items', $data)) {
                [$lines, $subtotal] = $this->prepareLines($data['items']);
                $tax = (float) ($data['tax_amount'] ?? $purchase->tax_amount);
                $discount = (float) ($data['discount_amount'] ?? $purchase->discount_amount);
                if ($discount > $subtotal + $tax) {
                    throw ApiException::badRequest('The discount cannot be greater than the purchase total.');
                }
                $data['subtotal_amount'] = $subtotal;
                $data['total_amount'] = round($subtotal + $tax - $discount, 2);
                $purchase->items()->delete();
                $purchase->items()->createMany($lines);
            } elseif (array_key_exists('tax_amount', $data) || array_key_exists('discount_amount', $data)) {
                $tax = (float) ($data['tax_amount'] ?? $purchase->tax_amount);
                $discount = (float) ($data['discount_amount'] ?? $purchase->discount_amount);
                if ($discount > (float) $purchase->subtotal_amount + $tax) {
                    throw ApiException::badRequest('The discount cannot be greater than the purchase total.');
                }
                $data['total_amount'] = round((float) $purchase->subtotal_amount + $tax - $discount, 2);
            }

            $purchase->update(Arr::except($data, 'items'));

            return $this->findPurchase($purchase->fresh());
        });
    }

    /** Goods came in: the lines given, or everything still to come. */
    public function receive(Purchase $purchase, User $user, array $data = []): array
    {
        return DB::transaction(function () use ($purchase, $user, $data) {
            $purchase = $this->lock($purchase);
            if ($this->isRepeat($purchase, $data)) {
                return $this->findPurchase($purchase);
            }
            if (! in_array($purchase->status, Purchase::OPEN_STATUSES, true)) {
                throw ApiException::badRequest('This purchase has already been received or cancelled.');
            }
            if ($purchase->items->isEmpty()) {
                throw ApiException::badRequest('Add at least one item before receiving this purchase.');
            }

            $received = $this->quantities($purchase, 'delivery');
            $toCome = $purchase->items->mapWithKeys(fn ($line) => [$line->id => round((float) $line->quantity - $received[$line->id], 4)])->all();
            $lines = $data['items'] ?? $purchase->items
                ->filter(fn ($line) => $toCome[$line->id] > 0)
                ->map(fn ($line) => ['purchase_item_id' => $line->id, 'quantity' => $toCome[$line->id], 'expires_on' => $line->expires_on?->toDateString()])
                ->all();
            $this->recordDelivery($purchase, 'delivery', $lines, $toCome, $received, $data, $user);

            $after = $this->quantities($purchase->load('deliveries.items'), 'delivery');
            $isComplete = $purchase->items->every(fn ($line) => $after[$line->id] >= round((float) $line->quantity, 4));
            $purchase->update(['status' => $isComplete ? 'received' : 'part_received', 'received_at' => now()]);

            return $this->findPurchase($purchase->fresh());
        }, attempts: 3);
    }

    /** Goods went back to the supplier: off the stock, and off what we owe. */
    public function returnGoods(Purchase $purchase, User $user, array $data): array
    {
        return DB::transaction(function () use ($purchase, $user, $data) {
            $purchase = $this->lock($purchase);
            if (! $this->isRepeat($purchase, $data)) {
                $received = $this->quantities($purchase, 'delivery');
                $returned = $this->quantities($purchase, 'return');
                $canGoBack = $purchase->items->mapWithKeys(fn ($line) => [$line->id => round($received[$line->id] - $returned[$line->id], 4)])->all();
                $this->recordDelivery($purchase, 'return', $data['items'], $canGoBack, $returned, $data, $user);
            }

            return $this->findPurchase($purchase->fresh());
        }, attempts: 3);
    }

    /** The rest is not coming. Only what came is owed. */
    public function close(Purchase $purchase): array
    {
        return DB::transaction(function () use ($purchase) {
            $purchase = $this->lock($purchase);
            if ($purchase->status !== 'part_received') {
                throw ApiException::badRequest('Only a purchase that was partly received can be closed.');
            }
            $purchase->update(['status' => 'received']);

            return $this->findPurchase($purchase->fresh());
        });
    }

    protected function lock(Purchase $purchase): Purchase
    {
        return Purchase::query()->lockForUpdate()->findOrFail($purchase->id)->load(['items', 'deliveries.items']);
    }

    // A double tap or a retry on a bad connection must not count the same goods or money twice.
    protected function isRepeat(Purchase $purchase, array $data, string $relation = 'deliveries'): bool
    {
        return isset($data['idempotency_key']) && $purchase->$relation()->where('idempotency_key', $data['idempotency_key'])->exists();
    }

    /** @return array<int, float> per purchase line, how much came in or went back so far */
    protected function quantities(Purchase $purchase, string $type): array
    {
        $moved = $purchase->deliveries->where('type', $type)->flatMap->items->groupBy('purchase_item_id');

        return $purchase->items->mapWithKeys(fn ($line) => [
            $line->id => round((float) ($moved->get($line->id)?->sum(fn ($item) => (float) $item->quantity) ?? 0), 4),
        ])->all();
    }

    /**
     * @param  array<int, float>  $limits  the most that can move now, per purchase line
     * @param  array<int, float>  $before  what moved earlier, per purchase line
     */
    protected function recordDelivery(Purchase $purchase, string $type, array $requested, array $limits, array $before, array $data, User $user): void
    {
        $isReturn = $type === 'return';
        $lines = $purchase->items->keyBy('id');
        $after = $before;

        foreach ($requested as $request) {
            $line = $lines->get($request['purchase_item_id']) ?? throw ApiException::badRequest('One of the items is not on this purchase. Open it again.');
            if (! $line->inventory_item_id) {
                throw ApiException::badRequest("'{$line->item_name}' is not linked to a stock item.");
            }
            $quantity = round((float) $request['quantity'], 4);
            if ($quantity > $limits[$line->id]) {
                throw ApiException::badRequest($isReturn
                    ? "At most {$limits[$line->id]} {$line->unit} of '{$line->item_name}' can go back."
                    : "Only {$limits[$line->id]} {$line->unit} of '{$line->item_name}' is still to come.");
            }
            $after[$line->id] = round($before[$line->id] + $quantity, 4);
        }

        // As a difference of totals, so that parts always add up to the whole, to the cent.
        $amount = round($this->valueOf($purchase, $after) - $this->valueOf($purchase, $before), 2);
        $delivery = PurchaseDelivery::create([
            'purchase_id' => $purchase->id,
            'created_by_user_id' => $user->id,
            'type' => $type,
            'happened_on' => $data['happened_on'] ?? BusinessTime::now()->toDateString(),
            'amount' => $isReturn ? -$amount : $amount,
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
            'idempotency_key' => $data['idempotency_key'] ?? null,
        ]);

        foreach ($requested as $request) {
            $line = $lines->get($request['purchase_item_id']);
            $expiresOn = $request['expires_on'] ?? null;
            $delivery->items()->create(['purchase_item_id' => $line->id, 'quantity' => $request['quantity'], 'expires_on' => $expiresOn]);

            $inStock = fn (float $quantity) => round($this->stockQuantity($line) * $quantity / (float) $line->quantity, 4);
            $stock = round($inStock($after[$line->id]) - $inStock($before[$line->id]), 4);
            if ($stock <= 0) {
                throw ApiException::badRequest("That amount of '{$line->item_name}' is too small to record.");
            }

            $cost = $this->costPerStockUnit($purchase, $line);
            $isReturn
                ? $this->inventoryService->returnPurchaseStock($line->inventory_item_id, $stock, $cost, $purchase->id, "Returned from purchase {$purchase->purchase_number}. {$data['notes']}", $user->id, $purchase->branch_id)
                : $this->inventoryService->addPurchaseStock($line->inventory_item_id, $stock, $cost, $purchase->id, $purchase->purchase_number, $user->id, $purchase->branch_id, $expiresOn);
        }
    }

    /** What these quantities cost, with their share of the tax and discount on the whole purchase. */
    protected function valueOf(Purchase $purchase, array $quantities): float
    {
        if ($purchase->items->every(fn ($line) => $quantities[$line->id] >= round((float) $line->quantity, 4))) {
            return (float) $purchase->total_amount;
        }
        if ((float) $purchase->subtotal_amount <= 0) {
            return 0;
        }
        $value = $purchase->items->sum(fn ($line) => (float) $line->line_total * $quantities[$line->id] / (float) $line->quantity);

        return round($value * (float) $purchase->total_amount / (float) $purchase->subtotal_amount, 2);
    }

    protected function costPerStockUnit(Purchase $purchase, PurchaseItem $line): float
    {
        $cost = (float) $line->unit_cost * (float) $line->quantity / $this->stockQuantity($line);

        return (float) $purchase->subtotal_amount > 0 ? $cost * (float) $purchase->total_amount / (float) $purchase->subtotal_amount : $cost;
    }

    // Purchases from before buying units existed were typed in the stock unit.
    protected function stockQuantity(PurchaseItem $line): float
    {
        return (float) ($line->stock_quantity ?? $line->quantity);
    }

    public function cancelDraft(Purchase $purchase): array
    {
        return DB::transaction(function () use ($purchase) {
            $purchase = Purchase::query()->lockForUpdate()->findOrFail($purchase->id);
            if ($purchase->status !== 'draft') {
                throw ApiException::badRequest('Only draft purchases can be cancelled.');
            }

            $purchase->update(['status' => 'cancelled']);

            return $this->findPurchase($purchase->fresh());
        });
    }

    public function deleteDraft(Purchase $purchase): void
    {
        DB::transaction(function () use ($purchase) {
            $purchase = Purchase::query()->lockForUpdate()->findOrFail($purchase->id);
            if ($purchase->status !== 'draft' || $purchase->payments()->exists()) {
                throw ApiException::badRequest('Only unpaid draft purchases can be deleted.');
            }

            $purchase->delete();
        });
    }

    public function addPayment(Purchase $purchase, array $data, User $user): array
    {
        return DB::transaction(function () use ($purchase, $data, $user) {
            $isCredit = $data['method'] === 'supplier_credit';
            $isRefund = (bool) ($data['is_refund'] ?? false);
            // First, so payments to one supplier take turns and nobody can spend the same credit twice.
            Supplier::query()->lockForUpdate()->find($purchase->supplier_id);
            $purchase = $this->lock($purchase);
            if ($this->isRepeat($purchase, $data, 'payments')) {
                return $this->findPurchase($purchase);
            }
            if ($purchase->deliveries->isEmpty()) {
                throw ApiException::badRequest('Receive this purchase before recording a payment.');
            }

            $amount = round((float) $data['amount'], 2);
            if ($amount <= 0) {
                throw ApiException::badRequest('Enter an amount above zero.');
            }
            if ($isRefund && $isCredit) {
                throw ApiException::badRequest('Choose how the money came back.');
            }
            if ($isRefund && $amount > round((float) $purchase->payments()->sum('amount'), 2)) {
                throw ApiException::badRequest('This is more than was paid for this purchase.');
            }
            if (! $isRefund && $amount > $this->balance($purchase)) {
                throw ApiException::badRequest('The payment is greater than the amount still owed.');
            }

            $record = fn (Purchase $on, float $amount, array $extra) => PurchasePayment::create([
                'purchase_id' => $on->id,
                'created_by_user_id' => $user->id,
                'amount' => $amount,
                'method' => $data['method'],
                'paid_at' => $data['paid_at'],
                ...$extra,
            ]);

            if ($isCredit) {
                $this->takeCredit($purchase, $amount, fn (Purchase $from, float $part) => $record($from, -$part, ['notes' => "Credit used for {$purchase->purchase_number}"]));
            }
            $record($purchase, $isRefund ? -$amount : $amount, [
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);

            return $this->findPurchase($purchase->fresh());
        }, attempts: 3);
    }

    /** Takes the amount from this supplier's purchases that were paid for more than was kept, oldest first. */
    protected function takeCredit(Purchase $purchase, float $amount, callable $take): void
    {
        $ids = $purchase->supplier_id
            ? DB::query()->fromSub($this->purchaseBalances(), 'purchase_balances')
                ->where('supplier_id', $purchase->supplier_id)->where('balance', '<', 0)
                ->orderBy('purchase_id')->pluck('purchase_id')
            : [];

        foreach ($ids as $id) {
            $from = Purchase::query()->lockForUpdate()->findOrFail($id);
            $part = min($amount, max(0, -$this->balance($from)));
            if ($part > 0) {
                $take($from, $part);
                $amount = round($amount - $part, 2);
            }
            if ($amount <= 0) {
                return;
            }
        }

        throw ApiException::badRequest('This supplier does not have that much credit.');
    }

    /** What is owed on one purchase; below zero when the supplier owes us. */
    protected function balance(Purchase $purchase): float
    {
        return round((float) $purchase->deliveries()->sum('amount') - (float) $purchase->payments()->sum('amount'), 2);
    }

    public function summary(): array
    {
        $monthStart = BusinessTime::now()->startOfMonth()->toDateString();
        // What came in less what went back, on the day it happened.
        $purchasesThisMonth = (float) PurchaseDelivery::query()
            ->whereDate('happened_on', '>=', $monthStart)
            ->whereDate('happened_on', '<=', BusinessTime::now()->toDateString())
            ->sum('amount');
        // A credit with one supplier does not pay another.
        $owed = $this->supplierBalances()->sum(fn ($row) => max(0, round((float) $row->balance, 2)));

        $expenses = $this->expenseService->summary(['from' => $monthStart, 'to' => BusinessTime::now()->toDateString()]);
        $stockSummary = $this->inventoryService->summary();

        return [
            ...$stockSummary,
            'purchases_this_month' => round($purchasesThisMonth, 2),
            'amount_owed_to_suppliers' => round($owed, 2),
            'expenses_this_month' => $expenses['total_amount'],
        ];
    }

    protected function prepareLines(array $requestedLines): array
    {
        $lines = [];
        $subtotal = 0;

        foreach ($requestedLines as $line) {
            $item = InventoryItem::where('is_active', true)->findOrFail($line['inventory_item_id']);
            $quantity = (float) $line['quantity'];
            $unitCost = (float) $line['unit_cost'];
            $lineTotal = round($quantity * $unitCost, 2);
            $subtotal += $lineTotal;
            $lines[] = [
                'inventory_item_id' => $item->id,
                'item_name' => $item->name,
                'unit' => $line['unit'] ?? $item->unit,
                'quantity' => $quantity,
                'stock_quantity' => Units::toStock($item, $quantity, $line['unit'] ?? null),
                'expires_on' => $line['expires_on'] ?? null,
                'unit_cost' => $unitCost,
                'line_total' => $lineTotal,
            ];
        }
        // Purchase totals are stored up to 9,999,999,999.99 (BUG-005).
        if ($subtotal > 999_999_999) {
            throw ApiException::badRequest('This purchase is too large. Split it into smaller purchases.');
        }

        return [$lines, round($subtotal, 2)];
    }

    protected function findSupplier(?int $id): ?Supplier
    {
        return $id ? Supplier::where('is_active', true)->findOrFail($id) : null;
    }

    protected function findBranch(?int $id): ?Branch
    {
        return $id ? Branch::findOrFail($id) : null;
    }

    protected function presentPurchase(Purchase $purchase): array
    {
        $purchase->loadMissing(self::DETAIL_RELATIONS);
        $received = $this->quantities($purchase, 'delivery');
        $returned = $this->quantities($purchase, 'return');
        $purchase->items->each(function ($line) use ($received, $returned) {
            $line->setAttribute('received_quantity', $received[$line->id]);
            $line->setAttribute('returned_quantity', $returned[$line->id]);
        });
        $sum = fn ($rows) => round($rows->sum(fn ($row) => (float) $row->amount), 2);
        $paid = $sum($purchase->payments);
        $balance = round($sum($purchase->deliveries) - $paid, 2);

        return [
            ...$purchase->toArray(),
            'received_amount' => $sum($purchase->deliveries->where('type', 'delivery')),
            'returned_amount' => abs($sum($purchase->deliveries->where('type', 'return'))),
            'paid_amount' => $paid,
            'due_amount' => max(0, $balance),
            'credit_amount' => max(0, -$balance),
            'payment_status' => match (true) {
                $balance < 0 => 'credit',
                $balance > 0 => $paid > 0 ? 'part_paid' : 'unpaid',
                default => $purchase->deliveries->isEmpty() ? 'unpaid' : 'paid',
            },
        ];
    }
}

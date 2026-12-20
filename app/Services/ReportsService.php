<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The only place that defines a sale. Every figure here and on the dashboard uses it:
 * an order is a sale once it is served and fully paid (closed_at). Net sales are before
 * tax, after discounts, less refunds, and include delivery fees. A refund counts on the day it is given.
 * Periods run from $start up to, but not including, $end.
 */
class ReportsService
{
    public function __construct(protected ExpenseService $expenseService) {}

    // Left to itself the database sometimes starts from all dishes or order types ever sold: 45 s for a year.
    private const BY_CLOSING_DATE = 'orders_closed_at_status_index';

    protected function sales(Carbon $start, Carbon $end): Builder
    {
        return Order::query()->forceIndex(self::BY_CLOSING_DATE)
            ->where('orders.closed_at', '>=', $start)->where('orders.closed_at', '<', $end);
    }

    protected function payments(Carbon $start, Carbon $end): Builder
    {
        return Payment::query()
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('payments.created_at', '>=', $start)->where('payments.created_at', '<', $end);
    }

    public function totals(Carbon $start, Carbon $end): array
    {
        $sales = $this->sales($start, $end)
            ->selectRaw('COUNT(*) as orders, SUM(subtotal_amount) as gross, SUM(discount_amount) as discounts, SUM(delivery_fee) as delivery_fees, SUM(tax_amount) as tax')
            ->toBase()->first();
        $refunds = $this->payments($start, $end)->where('payments.amount', '<', 0)
            ->selectRaw('SUM(refunded_sales) as sales, SUM(refunded_tax) as tax')
            ->toBase()->first();

        $net = round($sales->gross + $sales->delivery_fees - $sales->discounts - $refunds->sales, 2);

        return [
            'total_orders' => (int) $sales->orders,
            'gross_sales' => (float) $sales->gross,
            'delivery_fees' => (float) $sales->delivery_fees,
            'discounts' => (float) $sales->discounts,
            'refunds' => (float) $refunds->sales,
            'total_revenue' => $net,
            'tax' => round($sales->tax - $refunds->tax, 2),
            'average_order' => $sales->orders ? round($net / $sales->orders, 2) : 0,
        ];
    }

    /** Net sales, order count and tax per group, keyed by the group. They add up to totals(). */
    protected function netBy(string $salesGroup, string $refundGroup, Carbon $start, Carbon $end): array
    {
        $rows = [];
        foreach ($this->sales($start, $end)
            ->selectRaw("$salesGroup as label, COUNT(*) as orders, SUM(subtotal_amount + delivery_fee - discount_amount) as net, SUM(tax_amount) as tax")
            ->groupBy('label')->toBase()->get() as $row) {
            $rows[$row->label] = ['revenue' => (float) $row->net, 'count' => (int) $row->orders, 'tax' => (float) $row->tax];
        }

        foreach ($this->payments($start, $end)->where('payments.amount', '<', 0)
            ->selectRaw("$refundGroup as label, SUM(refunded_sales) as refunds, SUM(refunded_tax) as tax")
            ->groupBy('label')->toBase()->get() as $row) {
            $sale = $rows[$row->label] ?? ['revenue' => 0, 'count' => 0, 'tax' => 0];
            $rows[$row->label] = [
                ...$sale,
                'revenue' => round($sale['revenue'] - $row->refunds, 2),
                'tax' => round($sale['tax'] - $row->tax, 2),
            ];
        }

        return $rows;
    }

    public function revenueTrend(Carbon $start, Carbon $end): array
    {
        $rows = $this->netBy(
            'DATE('.BusinessTime::sql('orders.closed_at').')',
            'DATE('.BusinessTime::sql('payments.created_at').')',
            $start, $end,
        );

        $trend = [];
        for ($day = BusinessTime::local($start); $day->lt($end); $day = $day->copy()->addDay()) {
            $date = $day->format('Y-m-d');
            $trend[] = [
                'date' => $date,
                'revenue' => $rows[$date]['revenue'] ?? 0,
                'order_count' => $rows[$date]['count'] ?? 0,
            ];
        }

        return $trend;
    }

    public function orderTypeBreakdown(Carbon $start, Carbon $end): array
    {
        $rows = $this->netBy('orders.order_type', 'orders.order_type', $start, $end);

        return array_map(
            fn ($type, $row) => ['order_type' => $type, 'count' => $row['count'], 'revenue' => $row['revenue']],
            array_keys($rows), $rows,
        );
    }

    /**
     * Every dish sold, most sold first. Item prices before order discounts and refunds, so these add up
     * to gross sales. Costs are from the moment of each order; lines sold without a recipe have none.
     */
    public function dishSales(Carbon $start, Carbon $end): array
    {
        return $this->sales($start, $end)
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->selectRaw('order_items.menu_item_id, MAX(order_items.name) as name')
            ->selectRaw('SUM(order_items.quantity) as quantity_sold, SUM(order_items.subtotal) as revenue, SUM(order_items.cost) as cost')
            ->selectRaw('SUM(CASE WHEN order_items.cost IS NULL THEN 0 ELSE order_items.quantity END) as costed_quantity')
            ->selectRaw('SUM(CASE WHEN order_items.cost IS NULL THEN 0 ELSE order_items.subtotal END) as costed_sales')
            // Dishes deleted from the menu have no id left, so those are told apart by name.
            ->groupByRaw('order_items.menu_item_id, CASE WHEN order_items.menu_item_id IS NULL THEN order_items.name END')
            ->orderByDesc('quantity_sold')
            ->orderBy('name')
            ->toBase()
            ->get()
            ->map(fn ($row) => [
                'menu_item_id' => $row->menu_item_id,
                'name' => $row->name,
                'quantity_sold' => (int) $row->quantity_sold,
                'revenue' => (float) $row->revenue,
                'costed_quantity' => (int) $row->costed_quantity,
                'costed_sales' => (float) $row->costed_sales,
                'cost' => $row->cost === null ? null : round($row->cost, 2),
                'profit' => $row->cost === null ? null : round($row->costed_sales - $row->cost, 2),
                'cost_percent' => $row->cost === null || $row->costed_sales <= 0 ? null : round($row->cost / $row->costed_sales * 100, 1),
            ])
            ->all();
    }

    /** Combos sold, paid extras included. Their dishes are also in dishSales, so do not add the two up. */
    protected function comboSales(Carbon $start, Carbon $end): array
    {
        return $this->sales($start, $end)
            ->join('order_combos', 'order_combos.order_id', '=', 'orders.id')
            ->selectRaw('MAX(order_combos.name) as name, SUM(order_combos.quantity) as quantity_sold')
            ->selectRaw('SUM((SELECT SUM(subtotal) FROM order_items WHERE order_items.order_combo_id = order_combos.id)) as revenue')
            ->groupByRaw('order_combos.menu_item_id, CASE WHEN order_combos.menu_item_id IS NULL THEN order_combos.name END')
            ->orderByDesc('quantity_sold')->orderBy('name')
            ->toBase()->get()
            ->map(fn ($row) => ['name' => $row->name, 'quantity_sold' => (int) $row->quantity_sold, 'revenue' => (float) $row->revenue])
            ->all();
    }

    protected function foodCost(array $dishes, float $netSales): array
    {
        $sum = fn ($key) => round(array_sum(array_column($dishes, $key)), 2);
        $cost = $sum('cost');
        $costedSales = $sum('costed_sales');

        return [
            'cost' => $cost,
            'gross_profit' => round($netSales - $cost, 2),
            // Only dishes with a known cost, or the others would make it look too low.
            'cost_percent' => $costedSales > 0 ? round($cost / $costedSales * 100, 1) : null,
            'sales_without_cost' => round($sum('revenue') - $costedSales, 2),
        ];
    }

    // The same orders as the sales figures, by the hour they were placed.
    public function peakHours(Carbon $start, Carbon $end): array
    {
        $local = BusinessTime::sql('orders.created_at');
        $hour = DB::connection()->getDriverName() === 'sqlite' ? "CAST(strftime('%H', $local) AS INTEGER)" : "HOUR($local)";
        $counts = $this->sales($start, $end)
            ->selectRaw("$hour as hour, COUNT(*) as order_count")
            ->groupBy('hour')
            ->toBase()->pluck('order_count', 'hour');

        return array_map(fn ($hour) => ['hour' => $hour, 'order_count' => (int) ($counts[$hour] ?? 0)], range(0, 23));
    }

    public function collected(Carbon $start, Carbon $end): array
    {
        return $this->payments($start, $end)
            ->selectRaw('payments.method as method, SUM(payments.amount) as amount')
            ->groupBy('payments.method')->orderBy('payments.method')
            ->toBase()->get()
            ->map(fn ($row) => ['method' => $row->method, 'amount' => (float) $row->amount])
            ->all();
    }

    /** Sales, costs, expenses and money received. Reports and the home page both use this. */
    protected function profit(Carbon $start, Carbon $end): array
    {
        $collected = $this->collected($start, $end);
        $totals = $this->totals($start, $end);
        $dishes = $this->dishSales($start, $end);
        $foodCost = $this->foodCost($dishes, $totals['total_revenue']);
        $stockLoss = $this->stockLoss($start, $end);
        $expenses = $this->expenseService->summary([
            'from' => BusinessTime::local($start)->toDateString(),
            'to' => BusinessTime::local($end)->subDay()->toDateString(),
        ]);
        return [
            ...$totals,
            'food_cost' => $foodCost,
            'expenses' => [
                'total' => $expenses['total_amount'],
                'by_category' => $expenses['by_category'],
            ],
            'waste' => $stockLoss['wastage'],
            'count_difference' => $stockLoss['count'],
            'net_profit' => round($foodCost['gross_profit'] - $stockLoss['wastage'] - $expenses['total_amount'], 2),
            'dishes' => $dishes,
            'collected' => $collected,
            'total_collected' => round(array_sum(array_column($collected, 'amount')), 2),
        ];
    }

    public function summary(Carbon $start, Carbon $end): array
    {
        $profit = $this->profit($start, $end);
        // Orders completed before payments were tracked. Not sales until someone records the payment.
        $unpaid = Order::where('status', 'completed')->whereNull('closed_at')
            ->forceIndex(self::BY_CLOSING_DATE) // by status it reads every completed order
            ->selectRaw('COUNT(*) as orders, SUM(total_amount) as amount')->toBase()->first();

        return [
            ...$profit,
            'combos' => $this->comboSales($start, $end),
            'best_sellers' => array_slice($profit['dishes'], 0, 10),
            'peak_hours' => $this->peakHours($start, $end),
            'revenue_trend' => $this->revenueTrend($start, $end),
            'order_type_breakdown' => $this->orderTypeBreakdown($start, $end),
            'unpaid_orders' => (int) $unpaid->orders,
            'unpaid_amount' => (float) $unpaid->amount,
        ];
    }

    /** The money on the home page: today, the month so far, and what earlier days had sold by this time. */
    public function today(): array
    {
        $tomorrow = BusinessTime::startOfDay(-1);
        $figures = fn (Carbon $start) => Arr::except($this->profit($start, $tomorrow), 'dishes');
        $byNow = fn (int $daysAgo) => $this->totals(BusinessTime::startOfDay($daysAgo), BusinessTime::now()->subDays($daysAgo)->utc())['total_revenue'];

        return [
            'today' => $figures(BusinessTime::startOfDay()),
            'month' => $figures(BusinessTime::now()->startOfMonth()->utc()),
            'yesterday_by_now' => $byNow(1),
            'last_week_by_now' => $byNow(7),
            'week' => $this->revenueTrend(BusinessTime::startOfDay(6), $tomorrow),
        ];
    }

    /** What was thrown away, and what counts found missing (or, below zero, extra), at the cost of the moment. */
    protected function stockLoss(Carbon $start, Carbon $end): array
    {
        $values = InventoryTransaction::query()
            ->whereIn('type', ['wastage', 'count'])
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->selectRaw('type, SUM(-quantity_change * unit_cost) as value')
            ->groupBy('type')->toBase()->pluck('value', 'type');

        return ['wastage' => round($values['wastage'] ?? 0, 2), 'count' => round($values['count'] ?? 0, 2)];
    }

    /** Net sales and tax per rate and over time. Refunds lower both on the day they are given. */
    public function tax(Carbon $start, Carbon $end): array
    {
        $rows = fn (array $groups, string $name) => array_map(fn ($label, $row) => [
            $name => (string) $label, 'orders' => $row['count'], 'net_sales' => $row['revenue'], 'tax' => $row['tax'],
        ], array_keys($groups), $groups);
        $byRate = $this->netBy('orders.tax_rate_percent', 'orders.tax_rate_percent', $start, $end);
        $byPeriod = $this->netBy($this->step('orders.closed_at', $start, $end), $this->step('payments.created_at', $start, $end), $start, $end);
        krsort($byRate);
        ksort($byPeriod);
        $totals = $this->totals($start, $end);

        return [
            'by_rate' => $rows($byRate, 'rate'),
            'by_period' => $rows($byPeriod, 'period'),
            'delivery_fees' => $totals['delivery_fees'],
            'total' => ['orders' => $totals['total_orders'], 'net_sales' => $totals['total_revenue'], 'tax' => $totals['tax']],
        ];
    }

    /** Local day, or the month when the period is longer than about two months. */
    protected function step(string $column, Carbon $start, Carbon $end): string
    {
        return 'SUBSTR(DATE('.BusinessTime::sql($column).'), 1, '.($start->diffInDays($end) > 62 ? 7 : 10).')';
    }

    /** Who sold, who handled the money, and how each drawer closed. */
    public function cashiers(Carbon $start, Carbon $end): array
    {
        $empty = ['orders' => 0, 'net_sales' => 0, 'cash' => 0, 'card' => 0, 'online' => 0, 'refunds' => 0, 'received' => 0, 'discounts' => 0];
        $people = [];
        $add = function ($userId, array $values) use (&$people, $empty) {
            $people[$userId] ??= $empty;
            foreach ($values as $key => $value) {
                $people[$userId][$key] = round($people[$userId][$key] + $value, 2);
            }
        };

        foreach ($this->netBy('orders.placed_by_user_id', 'orders.placed_by_user_id', $start, $end) as $userId => $row) {
            $add($userId, ['orders' => $row['count'], 'net_sales' => $row['revenue']]);
        }
        foreach ($this->payments($start, $end)
            ->selectRaw('payments.user_id as user_id, payments.method as method')
            ->selectRaw('SUM(CASE WHEN payments.amount > 0 THEN payments.amount ELSE 0 END) as taken, SUM(CASE WHEN payments.amount < 0 THEN payments.amount ELSE 0 END) as refunded')
            ->groupBy('payments.user_id', 'payments.method')->toBase()->get() as $row) {
            $add($row->user_id, [$row->method => $row->taken, 'refunds' => $row->refunded, 'received' => $row->taken + $row->refunded]);
        }
        foreach ($this->sales($start, $end)->where('discount_amount', '>', 0)
            ->selectRaw('discounted_by_user_id as user_id, SUM(discount_amount) as discounts')
            ->groupBy('discounted_by_user_id')->toBase()->get() as $row) {
            $add($row->user_id, ['discounts' => $row->discounts]);
        }

        $names = User::whereIn('id', array_filter(array_keys($people)))->pluck('name', 'id');
        $people = collect($people)->map(fn ($row, $userId) => ['name' => $names[$userId] ?? 'Not recorded', ...$row])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        $received = $this->payments($start, $end)
            ->selectRaw($this->step('payments.created_at', $start, $end).' as period, payments.method as method, SUM(payments.amount) as amount')
            ->groupBy('period', 'payments.method')->orderBy('period')->toBase()->get()
            ->groupBy('period')
            ->map(fn ($rows, $period) => [
                'period' => (string) $period, 'cash' => 0, 'card' => 0, 'online' => 0,
                ...$rows->mapWithKeys(fn ($row) => [$row->method => (float) $row->amount]),
                'total' => round($rows->sum('amount'), 2),
            ])->values();
        $sum = fn ($rows, array $keys) => collect($keys)->mapWithKeys(fn ($key) => [$key => round($rows->sum($key), 2)]);

        $riders = $this->sales($start, $end)->where('order_type', 'delivery')
            ->selectRaw('rider_name as name, SUM(CASE WHEN split_from_order_id IS NULL THEN 1 ELSE 0 END) as deliveries')
            ->selectRaw('SUM(delivery_fee) as fees, SUM(total_amount) as total')
            ->groupBy('rider_name')->orderBy('rider_name')->toBase()->get()
            ->map(fn ($row) => [
                'name' => $row->name ?? 'Not recorded', 'deliveries' => (int) $row->deliveries,
                'fees' => (float) $row->fees, 'total' => (float) $row->total,
            ]);

        $shifts = Shift::with('user:id,name')
            ->where('closed_at', '>=', $start)->where('closed_at', '<', $end)
            ->orderByDesc('closed_at')->orderByDesc('id')->get()
            ->map(fn (Shift $shift) => [
                'id' => $shift->id,
                'name' => $shift->user?->name ?? 'Not recorded',
                'opened_at' => $shift->opened_at,
                'closed_at' => $shift->closed_at,
                'opening_cash' => (float) $shift->opening_cash,
                'expected_cash' => (float) $shift->expected_cash,
                'counted_cash' => (float) $shift->counted_cash,
                'difference' => (float) $shift->difference,
                'notes' => $shift->notes,
            ]);

        return [
            'people' => $people,
            'people_total' => $sum($people, array_keys($empty)),
            'received' => $received,
            'received_total' => $sum($received, ['cash', 'card', 'online', 'total']),
            'riders' => $riders,
            'riders_total' => $sum($riders, ['deliveries', 'fees', 'total']),
            'shifts' => $shifts,
            'shifts_total' => $sum($shifts, ['expected_cash', 'counted_cash', 'difference']),
            'open_drawers' => Shift::whereNull('closed_at')->count(),
        ];
    }

    private const STOCK_COLUMNS = [
        'purchase' => 'bought', 'purchase_return' => 'bought',
        'order_use' => 'used', 'order_return' => 'used', 'order_edit_return' => 'used',
        'wastage' => 'wasted', 'count' => 'count_difference',
    ];

    /** What each stock item started with, what went in and out, and what was left. Values at the cost of each movement. */
    public function stock(Carbon $start, Carbon $end): array
    {
        $movements = InventoryTransaction::query()
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->selectRaw('inventory_item_id, type, reason, SUM(quantity_change) as quantity, SUM(quantity_change * unit_cost) as value')
            ->groupBy('inventory_item_id', 'type', 'reason')->toBase()->get()->groupBy('inventory_item_id');

        // What the next movement after the period started from. Adding up everything since would read years of rows.
        // One small query per item: inside the query for all items the index only finds the item, not the date.
        $stockAtEnd = fn (InventoryItem $item) => InventoryTransaction::query()
            ->where('inventory_item_id', $item->id)->where('created_at', '>=', $end)
            ->forceIndex('stock_item_date_idx')
            ->selectRaw('balance_after - quantity_change as stock')->orderBy('created_at')->orderBy('id')->toBase()->value('stock');

        $stock = InventoryItem::withTrashed()->orderBy('name')
            ->get(['id', 'name', 'unit', 'current_stock'])->keyBy('id');
        $items = $stock
            ->map(function (InventoryItem $item) use ($movements, $stockAtEnd) {
                $rows = $movements->get($item->id, collect());
                $row = ['name' => $item->name, 'unit' => $item->unit, 'opening' => 0, 'bought' => 0, 'used' => 0, 'wasted' => 0, 'count_difference' => 0, 'other' => 0,
                    'bought_value' => 0, 'used_value' => 0, 'wasted_value' => 0, 'count_difference_value' => 0];
                foreach ($rows as $movement) {
                    $column = self::STOCK_COLUMNS[$movement->type] ?? 'other';
                    $row[$column] = round($row[$column] + $movement->quantity, 4);
                    if ($column !== 'other') {
                        $row["{$column}_value"] = round($row["{$column}_value"] + $movement->value, 4);
                    }
                }
                $row['closing'] = round((float) ($stockAtEnd($item) ?? $item->current_stock), 4);
                $row['opening'] = round($row['closing'] - $rows->sum('quantity'), 4);

                return [...$row, 'is_empty' => $row['opening'] == 0 && $row['closing'] == 0 && $rows->every(fn ($movement) => $movement->quantity == 0)];
            })
            ->reject(fn ($row) => $row['is_empty'])->values();

        $wasted = $movements->flatten(1)->where('type', 'wastage');
        $waste = $wasted->sortBy('value')->values() // what left the stock is below zero
            ->map(fn ($row) => [
                'name' => $stock[$row->inventory_item_id]->name, 'unit' => $stock[$row->inventory_item_id]->unit, 'reason' => $row->reason,
                'quantity' => -(float) $row->quantity, 'value' => -round($row->value, 2),
            ]);

        $value = fn ($key) => round($items->sum($key), 2);

        return [
            'items' => $items->map(fn ($row) => array_diff_key($row, ['is_empty' => 0])),
            'total' => ['bought_value' => $value('bought_value'), 'used_value' => $value('used_value'), 'wasted_value' => $value('wasted_value'), 'count_difference_value' => $value('count_difference_value')],
            'waste' => $waste,
            'waste_total' => round(-$wasted->sum('value'), 2),
        ];
    }

    // Every order placed or closed in the period. Rows with a closed date are the sales.
    // One small group at a time, so a busy year does not fill the server's memory.
    public function exportRows(Carbon $start, Carbon $end): \Generator
    {
        $localDate = fn ($time) => $time ? BusinessTime::local($time)->format('Y-m-d') : '';

        $ids = Order::query()
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('created_at', '>=', $start)->where('created_at', '<', $end))
                ->orWhere(fn ($q) => $q->where('closed_at', '>=', $start)->where('closed_at', '<', $end)))
            ->orderByDesc('id')->toBase()->pluck('id');

        foreach ($ids->chunk(500) as $chunk) {
            $orders = Order::with(['table:id,table_number', 'branch:id,name', 'placedBy:id,name', 'items', 'payments'])
                ->whereIn('id', $chunk)->orderByDesc('id')->get();
            yield from $orders->map(fn ($order) => [
                'order_number' => $order->order_number,
                'date' => $localDate($order->created_at),
                'time' => BusinessTime::local($order->created_at)->format('H:i'),
                'order_type' => $order->order_type,
                'branch' => $order->branch?->name ?? '',
                'table' => $order->table?->table_number ?? '',
                'placed_by' => $order->placedBy?->name ?? $order->customer_name ?? '',
                'item_count' => $order->items->sum('quantity'),
                'items' => $order->items->map(fn ($i) => "{$i->quantity}x {$i->name}")->join('; '),
                'subtotal' => (float) $order->subtotal_amount,
                'tax' => (float) $order->tax_amount,
                'discount' => (float) $order->discount_amount,
                'total' => (float) $order->total_amount,
                'refunded' => round(-$order->payments->where('amount', '<', 0)->sum('amount'), 2),
                'payment_method' => $order->paymentMethods(),
                'payment_status' => $order->paymentStatus(),
                'closed_date' => $localDate($order->closed_at),
                'status' => $order->status,
                'delivery_fee' => (float) $order->delivery_fee,
                'rider' => $order->rider_name ?? '',
            ])->all();
        }
    }
}

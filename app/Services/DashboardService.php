<?php

namespace App\Services;

use App\Models\DiningTable;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class DashboardService
{
    private function branchLimit(User $user): ?int
    {
        return $user->hasRole('owner') ? null : $user->branch_id;
    }

    /**
     * Get dashboard statistics for the authenticated user.
     *
     * Owner:
     * - Can see all branches belonging to the restaurant.
     *
     * Everyone else:
     * - Can only see their assigned branch, or everything if none is assigned.
     */
    public function stats(): array
    {
        $user = Auth::user();
        $startOfDay = BusinessTime::startOfDay();

        /*
        |--------------------------------------------------------------------------
        | Base Queries
        |--------------------------------------------------------------------------
        */

        $ordersQuery = $this->scopedOrders($user);

        $tablesQuery = $this->scopedTables($user);

        /*
        |--------------------------------------------------------------------------
        | Today's Statistics
        |--------------------------------------------------------------------------
        */

        $todaysOrdersQuery = (clone $ordersQuery)
            ->where('created_at', '>=', $startOfDay);

        $todaysOrderCount = (clone $todaysOrdersQuery)
            ->count();

        $pipeline = [
            'pending' => 0, 'preparing' => 0, 'ready' => 0, 'served' => 0,
            ...(clone $ordersQuery)->inStatus(['pending', 'preparing', 'ready', 'served'])
                ->selectRaw('status, COUNT(*) as orders')->groupBy('status')
                ->toBase()->pluck('orders', 'status')->map(fn ($count) => (int) $count),
        ];

        $openOrdersCount = array_sum($pipeline);

        /*
        |--------------------------------------------------------------------------
        | Active Tables
        |--------------------------------------------------------------------------
        */

        $activeTablesCount = $tablesQuery
            ->where('status', 'occupied')
            ->count();

        /*
        |--------------------------------------------------------------------------
        | Recent Orders
        |--------------------------------------------------------------------------
        */

        // The kitchen does not need what each order cost.
        $recentOrders = ! $user->can('take_orders') ? [] : (clone $ordersQuery)
            ->with([
                'table:id,table_number',
                'items:id,order_id,name,quantity,notes',
            ])
            ->select([
                'id',
                'order_number',
                'order_type',
                'status',
                'total_amount',
                'table_id',
                'notes',
                'created_at',
            ])
            ->latest('created_at')
            ->limit(8)
            ->get();

        $kitchenQueue = (clone $ordersQuery)
            ->with([
                'table:id,table_number',
                'items:id,order_id,name,quantity,notes',
            ])
            // Who serves but does not cook needs the orders to carry out, not the ones still cooking.
            ->inStatus($user->can('use_kitchen_display') ? ['pending', 'preparing', 'ready'] : ['ready'])
            ->orderBy('created_at')
            ->limit(8)
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return [
            'todays_order_count' => (int) $todaysOrderCount,

            'open_orders_count' => (int) $openOrdersCount,

            'pipeline' => $pipeline,

            'active_tables_count' => (int) $activeTablesCount,

            'low_stock_items' => $user->can('manage_stock')
                ? InventoryItem::where('is_active', true)->whereColumn('current_stock', '<=', 'low_stock_threshold')->orderBy('name')->get(['id', 'name'])
                : [],

            'recent_orders' => $recentOrders,

            'kitchen_queue' => $kitchenQueue,
        ];
    }

    /**
     * Base Order query scoped to this user.
     */
    private function scopedOrders(User $user): Builder
    {
        $query = Order::query();

        /*
        |--------------------------------------------------------------------------
        | Branch-level staff
        |--------------------------------------------------------------------------
        */

        if ($this->branchLimit($user)) {
            $query->where('branch_id', $user->branch_id);
        }

        return $query;
    }

    /**
     * Base DiningTable query scoped to this user.
     */
    private function scopedTables(User $user): Builder
    {
        $query = DiningTable::query();

        /*
        |--------------------------------------------------------------------------
        | Branch-level staff
        |--------------------------------------------------------------------------
        */

        if ($this->branchLimit($user)) {
            $query->where('branch_id', $user->branch_id);
        }

        return $query;
    }
}
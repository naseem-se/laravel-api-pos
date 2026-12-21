<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\Order;
use App\Models\Shift;
use App\Models\Station;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class RoleGridTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private const EVERYONE = ['owner', 'manager', 'cashier', 'waiter', 'kitchen'];

    private const SELLERS = ['owner', 'manager', 'cashier', 'waiter'];

    private const TILL = ['owner', 'manager', 'cashier'];

    private const BOSSES = ['owner', 'manager'];

    /**
     * The role table, written out again on purpose: a slip in App\Support\Permissions
     * or in a route file has to disagree with this. The first matching line wins.
     */
    private const GRID = [
        '#^GET (auth/me|branches|dashboard/stats|menu-categories|menu-items|orders|orders/\{order\}|restaurants/me|stations|tables)$#' => self::EVERYONE,
        '#^(POST auth/logout|PUT auth/change-password)$#' => self::EVERYONE,
        '#^PATCH orders/\{order\}/status$#' => self::EVERYONE,
        '#^PATCH orders/\{order\}/(items/status|recall)$#' => ['owner', 'manager', 'cashier', 'kitchen'],
        '#^POST orders/\{order\}/refunds$#' => self::BOSSES,
        '#^(POST orders/\{order\}/payments|PATCH orders/\{order\}/cancel)$#' => self::TILL,
        '#^(POST orders(/\{order\}/(split|merge))?|PATCH orders/\{order\}/(table|priority|customer|delivery)|PUT orders/\{order\}/items|\w+ held-orders.*|\w+ guest-orders.*|PATCH tables/\{table\}/(status|join))$#' => self::SELLERS,
        '#^GET customers/lookup$#' => self::SELLERS,
        '#^PATCH menu-items/\{menu_item\}/availability$#' => self::BOSSES,
        '#^\w+ shifts#' => self::TILL,
        '#^\w+ (menu-|stations|uploads/|tables|inventory/|suppliers|purchases|expenses|reports/|customers)#' => self::BOSSES,
        '#^\w+ (staff|branches|restaurants/me|system/health)#' => ['owner'],
    ];

    public function test_every_route_lets_in_exactly_the_roles_in_the_table(): void
    {
        $shop = $this->makeRestaurant();
        $ids = $this->records($shop);
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            if (! in_array('auth:sanctum', $route->gatherMiddleware(), true) || ! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }
            $name = $route->methods()[0].' '.substr($route->uri(), 7);
            $allowed = $this->rolesFor($name);

            foreach ($shop['users'] as $role => $user) {
                $uri = preg_replace_callback('#\{(\w+)\}#', fn ($m) => $ids[$m[1]] ?? 1, substr($route->uri(), 7));
                // Undone each time, so a delete does not turn the next answer into "not found".
                DB::beginTransaction();
                $status = $this->as($user, $route->methods()[0], $uri)->getStatusCode();
                DB::rollBack();

                $this->assertSame(in_array($role, $allowed, true), $status !== 403, "$name as $role answered $status");
                $this->assertLessThan(500, $status, "$name as $role failed");
                $checked++;
            }
        }

        $this->assertGreaterThan(350, $checked);
    }

    public function test_who_may_take_each_order_step(): void
    {
        $shop = $this->makeRestaurant();
        $steps = [
            ['pending', 'preparing', ['owner', 'manager', 'cashier', 'kitchen']],
            ['preparing', 'ready', ['owner', 'manager', 'cashier', 'kitchen']],
            ['ready', 'served', self::EVERYONE],
            ['pending', 'cancelled', self::TILL],
            ['preparing', 'cancelled', self::BOSSES],
            ['ready', 'cancelled', self::BOSSES],
        ];

        foreach ($steps as [$from, $to, $allowed]) {
            foreach ($shop['users'] as $role => $user) {
                $id = $this->placeOrder($shop)->assertCreated()->json('data.id');
                Order::whereKey($id)->update(['status' => $from]);

                $response = $this->as($user, 'PATCH', "orders/$id/status", ['status' => $to]);

                $may = in_array($role, $allowed, true);
                $this->assertSame($may ? 200 : 403, $response->getStatusCode(), "$role: $from to $to");
                $this->assertSame($may ? $to : $from, Order::find($id)->status);
                Order::whereKey($id)->update(['status' => 'cancelled']);
                $this->resetStock($shop);
            }
        }
    }

    public function test_the_cancel_address_follows_the_same_rule(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');
        $this->as($shop['users']['kitchen'], 'PATCH', "orders/$id/status", ['status' => 'preparing'])->assertOk();

        $this->as($shop['users']['cashier'], 'PATCH', "orders/$id/cancel")->assertForbidden();
        $this->assertEquals(9, $this->stock($shop));
        $this->as($shop['users']['manager'], 'PATCH', "orders/$id/cancel")->assertOk();
        $this->assertEquals(9, $this->stock($shop)); // cooked, so not back in stock
    }

    public function test_a_manager_refunds_and_runs_every_drawer_but_keeps_to_the_discount_limit(): void
    {
        $shop = $this->makeRestaurant();
        $manager = $shop['users']['manager'];
        $this->as($shop['users']['owner'], 'PUT', 'restaurants/me', ['cashier_discount_limit_percent' => 10])->assertOk();
        $discount = fn ($amount, $role) => $this->pay($shop, $this->placeOrder($shop)->json('data.id'), ['discount_amount' => $amount, 'discount_reason' => 'Regular'], $role);

        $discount(11, 'manager')->assertForbidden();
        $discount(10, 'manager')->assertOk();
        $discount(11, 'owner')->assertOk();

        $id = $this->placeOrder($shop)->json('data.id');
        $this->pay($shop, $id)->assertOk();
        $this->refund($shop, $id, 100, role: 'manager')->assertOk();

        $drawer = Shift::where('user_id', $shop['users']['cashier']->id)->firstOrFail();
        $this->as($manager, 'GET', "shifts/{$drawer->id}")->assertOk();
        $this->as($manager, 'POST', "shifts/{$drawer->id}/movements", ['type' => 'in', 'amount' => 5, 'reason' => 'Change', 'idempotency_key' => uniqid()])->assertSuccessful();
    }

    public function test_the_signed_in_user_is_told_what_they_may_do(): void
    {
        $shop = $this->makeRestaurant();
        $may = fn ($role) => $this->as($shop['users'][$role], 'GET', 'auth/me')->assertOk()->json('data.user.permissions');

        $this->assertEqualsCanonicalizing(['take_orders', 'serve_orders'], $may('waiter'));
        $this->assertEqualsCanonicalizing(['serve_orders', 'progress_orders', 'use_kitchen_display'], $may('kitchen'));
        $this->assertNotContains('cancel_started_orders', $may('cashier'));
        $this->assertNotContains('manage_staff', $may('manager'));
        $this->assertContains('manage_staff', $may('owner'));
    }

    public function test_the_owner_hires_managers_and_waiters_and_nobody_becomes_owner(): void
    {
        $shop = $this->makeRestaurant();
        $owner = $shop['users']['owner'];
        $hire = fn ($role) => $this->as($owner, 'POST', 'staff', ['name' => 'New', 'email' => uniqid().'@cafe.test', 'password' => 'secret123', 'role' => $role]);

        $hire('manager')->assertCreated();
        $id = $hire('waiter')->assertCreated()->json('data.id');
        $hire('owner')->assertUnprocessable();
        $hire('superadmin')->assertUnprocessable();

        $this->as($owner, 'PUT', "staff/$id", ['role' => 'owner'])->assertUnprocessable();
        $this->as($owner, 'PUT', "staff/$id", ['role' => 'manager'])->assertOk();
        $this->assertTrue(User::find($id)->hasRole('manager'));
        $this->as($owner, 'PATCH', "staff/{$shop['users']['manager']->id}/status", ['is_active' => false])->assertOk();
        $this->assertCount(6, $this->as($owner, 'GET', 'staff')->json('data'));
    }

    public function test_the_home_page_gives_each_role_only_its_own_part(): void
    {
        $shop = $this->makeRestaurant();
        $this->completeOrder($shop, $this->placeOrder($shop)->json('data.id'));

        foreach (self::EVERYONE as $role) {
            $stats = $this->as($shop['users'][$role], 'GET', 'dashboard/stats')->assertOk()->assertJsonPath('stats.todays_order_count', 1)->json('stats');
            $this->assertCount($role === 'kitchen' ? 0 : 1, $stats['recent_orders'], $role);
        }

        // One order still cooking, one ready to carry out.
        $this->placeOrder($shop)->assertCreated();
        $ready = $this->placeOrder($shop)->json('data.id');
        foreach (['preparing', 'ready'] as $status) {
            $this->as($shop['users']['cashier'], 'PATCH', "orders/$ready/status", ['status' => $status])->assertOk();
        }
        foreach (self::EVERYONE as $role) {
            $stats = $this->as($shop['users'][$role], 'GET', 'dashboard/stats')->assertOk()
                ->assertJsonPath('stats.pipeline', ['pending' => 1, 'preparing' => 0, 'ready' => 1, 'served' => 0])->json('stats');
            $this->assertCount(in_array($role, ['cashier', 'waiter'], true) ? 1 : 2, $stats['kitchen_queue'], $role);
        }
    }

    private function rolesFor(string $route): array
    {
        foreach (self::GRID as $pattern => $roles) {
            if (preg_match($pattern, $route)) {
                return $roles;
            }
        }
        $this->fail("$route is not in the role table. Decide who may use it.");
    }

    private function resetStock(array $shop): void
    {
        DB::table('inventory_items')->where('id', $shop['bun']->id)->update(['current_stock' => 10]);
    }

    /** One real record per address that looks one up before it checks the role. */
    private function records(array $shop): array
    {
        $owner = $shop['users']['owner'];
        $order = $this->placeOrder($shop)->json('data.id');
        $supplier = $this->as($owner, 'POST', 'suppliers', ['name' => 'Mill'])->assertSuccessful()->json('data.id');
        $purchase = $this->as($owner, 'POST', 'purchases', [
            'supplier_id' => $supplier, 'purchase_date' => today()->toDateString(), 'ordered_at' => today()->toDateString(),
            'items' => [['inventory_item_id' => $shop['bun']->id, 'quantity' => 1, 'unit_cost' => 5]],
        ])->assertSuccessful()->json('data.id');
        $expense = $this->as($owner, 'POST', 'expenses', [
            'category' => 'rent', 'description' => 'Rent', 'amount' => 10, 'payment_method' => 'card', 'expense_date' => today()->toDateString(),
        ])->assertSuccessful()->json('data.id');

        $schedule = $this->as($owner, 'POST', 'expenses/schedules', [
            'category' => 'Rent', 'description' => 'Rent', 'amount' => 10, 'payment_method' => 'card', 'frequency' => 'monthly', 'starts_on' => today()->toDateString(),
        ])->assertSuccessful()->json('data.id');

        $table = DiningTable::create(['branch_id' => $shop['branch']->id, 'table_number' => '1', 'capacity' => 2])->id;

        return [
            'order' => $order, 'table' => $table, 'supplier' => $supplier, 'purchase' => $purchase, 'expense' => $expense, 'expenseSchedule' => $schedule,
            'shift' => Shift::first()->id, 'branch' => $shop['branch']->id, 'staff' => $shop['users']['kitchen']->id,
            'menu_item' => $shop['burger']->id, 'menuItem' => $shop['burger']->id, 'menu_category' => $shop['burger']->menu_category_id,
            'inventoryItem' => $shop['bun']->id,
            'customer' => Customer::create(['name' => 'Ali', 'phone' => '0300 1234567'])->id,
            'station' => Station::create(['name' => 'Grill'])->id,
            'guestOrder' => GuestOrder::create([
                'table_id' => $table, 'items' => [['menu_item_id' => $shop['burger']->id, 'quantity' => 1]], 'lines' => [], 'total_amount' => 100, 'idempotency_key' => 'guest',
            ])->id,
        ];
    }
}

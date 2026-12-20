<?php

namespace Tests\Concerns;

use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Testing\TestResponse;

trait UsesRestaurant
{
    /** @return array{restaurant: Restaurant, branch: ?Branch, users: array<string, User>, burger: MenuItem, bun: InventoryItem} */
    protected function makeRestaurant(bool $withBranch = true, bool $openDrawer = true): array
    {
        $restaurant = Restaurant::create(['name' => 'cafe']);

        $users = [];
        foreach (['owner', 'manager', 'cashier', 'waiter', 'kitchen'] as $role) {
            $users[$role] = User::create([
                'name' => $role, 'email' => "$role@cafe.test",
                'password' => 'secret123', 'is_active' => true,
            ]);
            $users[$role]->assignRole($role);
        }

        $branch = $withBranch ? Branch::main() : null;
        $category = MenuCategory::create(['name' => 'Main']);
        $burger = MenuItem::create(['menu_category_id' => $category->id, 'name' => 'Burger', 'price' => 100]);
        $bun = InventoryItem::create(['name' => 'Bun', 'unit' => 'pc', 'current_stock' => 10, 'cost_per_unit' => 5]);
        $burger->inventoryItems()->attach($bun->id, ['quantity_per_item' => 1]);
        if ($openDrawer) {
            Shift::create(['user_id' => $users['cashier']->id, 'opened_at' => now(), 'opening_cash' => 1000]);
        }

        return compact('restaurant', 'branch', 'users', 'burger', 'bun');
    }

    // Each call starts with no signed-in user, as a real request does.
    protected function as(User $user, string $method, string $uri, array $data = [], ?string $token = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token ??= $user->createToken('test')->plainTextToken;
        $response = $this->withHeader('Authorization', "Bearer $token")->json($method, "/api/v1/$uri", $data);

        return $response;
    }

    protected function placeOrder(array $shop, array $overrides = [], int $quantity = 1): TestResponse
    {
        return $this->as($shop['users']['cashier'], 'POST', 'orders', [
            'order_type' => 'takeaway',
            'items' => [['menu_item_id' => $shop['burger']->id, 'quantity' => $quantity]],
            ...$overrides,
        ]);
    }

    protected function serveOrder(array $shop, int $orderId, string $role = 'cashier'): void
    {
        foreach (['preparing', 'ready', 'served'] as $status) {
            $this->as($shop['users'][$role], 'PATCH', "orders/$orderId/status", ['status' => $status])->assertOk();
        }
    }

    protected function completeOrder(array $shop, int $orderId): void
    {
        $this->serveOrder($shop, $orderId);
        $this->pay($shop, $orderId)->assertOk()->assertJsonPath('data.status', 'completed');
    }

    protected function pay(array $shop, int $orderId, array $data = [], string $role = 'cashier'): TestResponse
    {
        return $this->as($shop['users'][$role], 'POST', "orders/$orderId/payments", ['method' => 'cash', 'idempotency_key' => uniqid(), ...$data]);
    }

    protected function refund(array $shop, int $orderId, float $amount, array $data = [], string $role = 'owner'): TestResponse
    {
        return $this->as($shop['users'][$role], 'POST', "orders/$orderId/refunds", [
            'amount' => $amount, 'method' => 'cash', 'reason' => 'Cold food', 'idempotency_key' => uniqid(), ...$data,
        ]);
    }

    protected function stock(array $shop): float
    {
        return (float) InventoryItem::find($shop['bun']->id)->current_stock;
    }
}

<?php

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class HeldOrderTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private function hold(array $shop, array $data = [], ?int $id = null): TestResponse
    {
        return $this->as($shop['users']['cashier'], $id ? 'PUT' : 'POST', 'held-orders'.($id ? "/$id" : ''), [
            'idempotency_key' => uniqid(), 'items' => [['menu_item_id' => $shop['burger']->id, 'quantity' => 2]], ...$data,
        ]);
    }

    public function test_a_held_order_touches_nothing_until_it_is_placed_once(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->hold($shop, ['customer_name' => 'Ali', 'notes' => 'No onion'])->assertCreated()->json('data.id');

        $this->assertSame([0, 10.0], [Order::count(), (float) $shop['bun']->fresh()->current_stock]);
        $this->as($shop['users']['owner'], 'GET', 'held-orders')->assertOk()
            ->assertJsonPath('data.0.customer_name', 'Ali')->assertJsonPath('data.0.items.0.quantity', 2)->assertJsonPath('data.0.user.name', 'cashier');

        $this->hold($shop, ['items' => [['menu_item_id' => $shop['burger']->id, 'quantity' => 3]]], $id)->assertOk()->assertJsonPath('data.items.0.quantity', 3);

        $this->placeOrder($shop, ['held_order_id' => $id, 'idempotency_key' => 'till-1'], 3)->assertCreated()->assertJsonPath('data.order_number', 1);
        $this->placeOrder($shop, ['held_order_id' => $id, 'idempotency_key' => 'till-1'], 3)->assertOk(); // a retry from the same till
        $this->placeOrder($shop, ['held_order_id' => $id, 'idempotency_key' => 'till-2'], 3)->assertConflict();
        $this->hold($shop, [], $id)->assertConflict();

        $this->assertSame([1, 7.0], [Order::count(), (float) $shop['bun']->fresh()->current_stock]);
        $this->assertCount(0, $this->as($shop['users']['owner'], 'GET', 'held-orders')->json('data'));
    }

    public function test_it_stays_held_when_the_order_cannot_be_placed(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->hold($shop)->json('data.id');

        $this->placeOrder($shop, ['held_order_id' => $id], 11)->assertStatus(400); // only 10 buns
        $this->assertCount(1, $this->as($shop['users']['cashier'], 'GET', 'held-orders')->json('data'));

        $this->as($shop['users']['cashier'], 'DELETE', "held-orders/$id")->assertOk();
        $this->assertCount(0, $this->as($shop['users']['cashier'], 'GET', 'held-orders')->json('data'));
    }

    public function test_repeats_bad_input_and_roles(): void
    {
        $shop = $this->makeRestaurant();
        $first = $this->hold($shop, ['idempotency_key' => 'tap'])->assertCreated()->json('data.id');
        $this->assertSame($first, $this->hold($shop, ['idempotency_key' => 'tap'])->assertOk()->json('data.id'));

        $this->hold($shop, ['items' => []])->assertUnprocessable();
        $this->hold($shop, ['table_id' => 999])->assertNotFound();
        $this->as($shop['users']['kitchen'], 'GET', 'held-orders')->assertForbidden();
    }

    public function test_a_held_order_remembers_its_table(): void
    {
        $shop = $this->makeRestaurant();
        $table = DiningTable::create(['branch_id' => $shop['branch']->id, 'table_number' => 'T1', 'capacity' => 2]);

        $this->hold($shop, ['table_id' => $table->id])->assertCreated()->assertJsonPath('data.table.table_number', 'T1');
    }
}

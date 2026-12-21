<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\HeldOrder;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

// Staff assigned to a location work only there; the owner and unassigned staff work everywhere.
class LocationTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    private Branch $two;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->makeRestaurant();
        $this->two = Branch::create(['name' => 'Two', 'is_main_branch' => false]);
    }

    private function mainOrder(): int
    {
        return $this->placeOrder($this->shop, ['branch_id' => $this->shop['branch']->id])->assertCreated()->json('data.id');
    }

    private function moveToTwo(string ...$roles): void
    {
        foreach ($roles as $role) {
            $this->shop['users'][$role]->update(['branch_id' => $this->two->id]);
        }
    }

    public function test_the_main_location_and_a_location_with_orders_cannot_be_deleted(): void
    {
        $owner = $this->shop['users']['owner'];
        $this->mainOrder();
        $this->as($owner, 'DELETE', "branches/{$this->shop['branch']->id}")->assertStatus(409);

        $three = Branch::create(['name' => 'Three', 'is_main_branch' => false]);
        Order::first()->update(['branch_id' => $three->id]);
        $this->as($owner, 'DELETE', "branches/{$three->id}")->assertStatus(409);

        $this->as($owner, 'DELETE', "branches/{$this->two->id}")->assertOk();
        $this->assertSame(2, Branch::count());
        $this->assertNotNull(Order::first()->branch_id);
    }

    public function test_staff_of_another_location_cannot_open_change_or_pay_an_order(): void
    {
        $id = $this->mainOrder();
        $this->moveToTwo('waiter', 'cashier', 'kitchen');
        ['waiter' => $waiter, 'cashier' => $cashier, 'kitchen' => $kitchen] = $this->shop['users'];

        $this->as($waiter, 'GET', "orders/$id")->assertNotFound();
        $this->as($waiter, 'GET', 'orders')->assertOk()->assertJsonCount(0, 'data');
        $this->as($waiter, 'GET', "orders?branch_id={$this->shop['branch']->id}")->assertJsonCount(0, 'data');
        $this->as($kitchen, 'PATCH', "orders/$id/status", ['status' => 'preparing'])->assertNotFound();
        $this->as($cashier, 'POST', "orders/$id/payments", ['method' => 'card', 'idempotency_key' => 'k1'])->assertNotFound();
        $this->as($cashier, 'PATCH', "orders/$id/cancel")->assertNotFound();
        $this->assertSame('pending', Order::find($id)->status);
    }

    public function test_the_owner_and_unassigned_staff_still_see_every_location(): void
    {
        $id = $this->mainOrder();
        $this->moveToTwo('waiter');

        $this->as($this->shop['users']['owner'], 'GET', "orders/$id")->assertOk();
        $this->as($this->shop['users']['manager'], 'GET', "orders/$id")->assertOk();
        $this->as($this->shop['users']['manager'], 'GET', 'orders')->assertJsonCount(1, 'data');
    }

    public function test_tables_and_new_orders_stay_in_the_own_location(): void
    {
        $main = DiningTable::create(['branch_id' => $this->shop['branch']->id, 'table_number' => 'M1', 'capacity' => 2]);
        $mine = DiningTable::create(['branch_id' => $this->two->id, 'table_number' => 'T1', 'capacity' => 2]);
        $this->moveToTwo('waiter');
        $waiter = $this->shop['users']['waiter'];
        $line = [['menu_item_id' => $this->shop['burger']->id, 'quantity' => 1]];

        $this->as($waiter, 'GET', 'tables')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);
        $this->as($waiter, 'PATCH', "tables/{$main->id}/status", ['status' => 'reserved'])->assertNotFound();
        $this->as($waiter, 'POST', 'orders', ['order_type' => 'dine-in', 'table_id' => $main->id, 'items' => $line])->assertForbidden();
        $this->as($waiter, 'POST', 'orders', ['order_type' => 'takeaway', 'branch_id' => $this->shop['branch']->id, 'items' => $line])->assertForbidden();

        $this->as($waiter, 'POST', 'orders', ['order_type' => 'takeaway', 'items' => $line])->assertCreated()
            ->assertJsonPath('data.branch.id', $this->two->id);
        $this->as($waiter, 'POST', 'orders', ['order_type' => 'dine-in', 'table_id' => $mine->id, 'items' => $line])->assertCreated();
    }

    public function test_guest_and_held_orders_of_another_location_are_not_shown(): void
    {
        $main = DiningTable::create(['branch_id' => $this->shop['branch']->id, 'table_number' => 'M1', 'capacity' => 2]);
        $guest = GuestOrder::create(['table_id' => $main->id, 'items' => [], 'lines' => [], 'total_amount' => 0, 'idempotency_key' => 'g1']);
        $this->as($this->shop['users']['owner'], 'POST', 'held-orders', ['branch_id' => $this->shop['branch']->id, 'idempotency_key' => 'h1',
            'items' => [['menu_item_id' => $this->shop['burger']->id, 'quantity' => 1]]])->assertSuccessful();
        $this->assertSame(1, HeldOrder::count());
        $this->moveToTwo('cashier');
        $cashier = $this->shop['users']['cashier'];

        $this->as($cashier, 'GET', 'guest-orders')->assertOk()->assertJsonCount(0, 'data');
        $this->as($cashier, 'POST', "guest-orders/{$guest->id}/decline")->assertNotFound();
        $this->as($cashier, 'GET', 'held-orders')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->shop['users']['owner'], 'GET', 'guest-orders')->assertJsonCount(1, 'data');
    }
}

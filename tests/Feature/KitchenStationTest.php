<?php

namespace Tests\Feature;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Station;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class KitchenStationTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    private Station $grill;

    private Station $drinks;

    private MenuItem $tea;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->makeRestaurant();
        $this->grill = Station::create(['name' => 'Grill']);
        $this->drinks = Station::create(['name' => 'Drinks']);
        $this->shop['burger']->category->update(['station_id' => $this->grill->id]);
        $this->tea = MenuItem::create(['menu_category_id' => MenuCategory::create(['name' => 'Hot', 'station_id' => $this->drinks->id])->id, 'name' => 'Tea', 'price' => 50]);
    }

    private function kitchen(string $method, string $uri, array $data = [], string $role = 'kitchen')
    {
        return $this->as($this->shop['users'][$role], $method, $uri, $data);
    }

    /** @return array{int, int, int} order, burger line, tea line */
    private function burgerAndTea(array $overrides = []): array
    {
        $order = $this->placeOrder($this->shop, ['items' => [
            ['menu_item_id' => $this->shop['burger']->id, 'quantity' => 1],
            ['menu_item_id' => $this->tea->id, 'quantity' => 2],
        ], ...$overrides])->assertCreated()->json('data');

        return [$order['id'], $order['items'][0]['id'], $order['items'][1]['id']];
    }

    private function progress(int $order, array $items, string $status)
    {
        return $this->kitchen('PATCH', "orders/$order/items/status", ['item_ids' => $items, 'status' => $status]);
    }

    public function test_an_order_across_two_stations_is_ready_when_both_are(): void
    {
        [$id, $burger, $tea] = $this->burgerAndTea();
        $items = $this->kitchen('GET', "orders/$id")->json('data.items');
        $this->assertSame([$this->grill->id, $this->drinks->id], array_column($items, 'station_id'));
        $this->assertSame(['pending', 'pending'], array_column($items, 'status'));

        $this->progress($id, [$tea], 'preparing')->assertOk()->assertJsonPath('data.status', 'preparing')->assertJsonPath('data.items.0.status', 'pending');
        $this->progress($id, [$tea], 'ready')->assertOk()->assertJsonPath('data.status', 'preparing')->assertJsonPath('data.items.1.status', 'ready');
        $this->kitchen('PATCH', "orders/$id/status", ['status' => 'served'])->assertBadRequest();
        $this->progress($id, [$burger], 'preparing')->assertOk()->assertJsonPath('data.status', 'preparing');
        $this->progress($id, [$burger], 'ready')->assertOk()->assertJsonPath('data.status', 'ready');
        $this->kitchen('PATCH', "orders/$id/status", ['status' => 'served'])->assertOk();

        $this->assertSame(['pending', 'preparing', 'ready', 'served'], Order::find($id)->statusHistory->pluck('status')->all());
    }

    public function test_late_and_repeated_taps_change_nothing_and_old_lines_are_refused(): void
    {
        [$id, $burger, $tea] = $this->burgerAndTea();
        $this->progress($id, [$burger, $tea], 'ready')->assertOk()->assertJsonPath('data.status', 'ready');
        $readyAt = Order::find($id)->items[0]->ready_at;
        $this->travel(5)->minutes();

        $this->progress($id, [$burger], 'preparing')->assertOk()->assertJsonPath('data.status', 'ready');
        $this->progress($id, [$burger], 'ready')->assertOk();
        $this->assertEquals($readyAt, Order::find($id)->items[0]->ready_at);
        $this->assertSame(['pending', 'preparing', 'ready'], Order::find($id)->statusHistory->pluck('status')->all());

        [$edited, $old] = $this->burgerAndTea();
        $this->kitchen('PUT', "orders/$edited/items", ['items' => [['menu_item_id' => $this->tea->id, 'quantity' => 1]]], 'cashier')->assertOk()->assertJsonPath('data.items.0.station_id', $this->drinks->id);
        $this->progress($edited, [$old], 'preparing')->assertBadRequest();
        $this->progress($edited, [$burger], 'ready')->assertBadRequest(); // a line of another order
        $this->assertSame('pending', Order::find($edited)->status);
        $this->progress($id, [], 'ready')->assertUnprocessable();
        $this->progress($id, [$burger], 'served')->assertUnprocessable();
    }

    public function test_moving_the_whole_order_moves_every_dish(): void
    {
        [$id, $burger, $tea] = $this->burgerAndTea();
        $this->progress($id, [$tea], 'ready')->assertOk();
        $statuses = fn ($response) => array_column($response->assertOk()->json('data.items'), 'status');

        $this->assertSame(['ready', 'ready'], $statuses($this->kitchen('PATCH', "orders/$id/status", ['status' => 'ready'], 'cashier')));
        [$id] = $this->burgerAndTea();
        $this->assertSame(['preparing', 'preparing'], $statuses($this->kitchen('PATCH', "orders/$id/status", ['status' => 'preparing'], 'cashier')));
    }

    public function test_a_started_dish_keeps_the_order_started(): void
    {
        [$id, , $tea] = $this->burgerAndTea();
        $this->progress($id, [$tea], 'preparing')->assertOk();

        $this->kitchen('PATCH', "orders/$id/cancel", [], 'cashier')->assertForbidden();
        $this->kitchen('PUT', "orders/$id/items", ['items' => [['menu_item_id' => $this->tea->id, 'quantity' => 1]]], 'cashier')->assertBadRequest();
        $this->kitchen('PATCH', "orders/$id/cancel", [], 'manager')->assertOk();
        $this->assertEquals(9, $this->stock($this->shop)); // used, not put back
        $this->progress($id, [$tea], 'ready')->assertBadRequest();
    }

    public function test_recall_brings_back_a_dish_or_a_served_order_but_not_a_finished_sale(): void
    {
        [$id, $burger, $tea] = $this->burgerAndTea();
        $this->progress($id, [$burger, $tea], 'ready')->assertOk();
        $this->kitchen('PATCH', "orders/$id/recall", ['item_ids' => [$tea]])->assertOk()
            ->assertJsonPath('data.status', 'preparing')->assertJsonPath('data.items.0.status', 'ready')->assertJsonPath('data.items.1.status', 'preparing');
        $this->progress($id, [$tea], 'ready')->assertOk()->assertJsonPath('data.status', 'ready');

        $this->kitchen('PATCH', "orders/$id/recall")->assertOk()->assertJsonPath('data.status', 'ready');
        $this->kitchen('PATCH', "orders/$id/status", ['status' => 'served'])->assertOk();
        $this->kitchen('PATCH', "orders/$id/recall", ['item_ids' => [$tea]])->assertBadRequest();
        $this->kitchen('PATCH', "orders/$id/recall")->assertOk()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.closed_at', null);

        $this->pay($this->shop, $id)->assertOk();
        $this->kitchen('PATCH', "orders/$id/status", ['status' => 'served'])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->kitchen('PATCH', "orders/$id/recall")->assertBadRequest();
        $this->assertNotNull(Order::find($id)->closed_at);
    }

    public function test_rush_orders_come_first_in_the_kitchen_only(): void
    {
        [$first] = $this->burgerAndTea();
        $this->travel(1)->minutes();
        [$second] = $this->burgerAndTea();
        $this->kitchen('PATCH', "orders/$second/priority", ['is_priority' => true], 'waiter')->assertOk()->assertJsonPath('data.is_priority', true);
        $ids = fn ($sort) => array_column($this->kitchen('GET', "orders?status=pending,preparing,ready&per_page=100&sort=$sort")->json('data'), 'id');

        $this->assertSame([$second, $first], $ids('kitchen'));
        $this->kitchen('PATCH', "orders/$second/priority", ['is_priority' => false], 'waiter')->assertOk();
        $this->assertSame([$first, $second], $ids('kitchen'));
        $this->kitchen('PATCH', "orders/$first/priority", ['is_priority' => true], 'waiter')->assertOk();
        $this->assertSame([$second, $first], $ids('newest'));

        $this->kitchen('PATCH', "orders/$first/cancel", [], 'manager')->assertOk();
        $this->kitchen('PATCH', "orders/$first/priority", ['is_priority' => true], 'waiter')->assertBadRequest();
    }

    public function test_stations_are_managed_with_the_menu(): void
    {
        $this->kitchen('POST', 'stations', ['name' => 'Grill'], 'manager')->assertUnprocessable();
        $bar = $this->kitchen('POST', 'stations', ['name' => 'Bar'], 'manager')->assertCreated()->json('data');
        $this->kitchen('PUT', "stations/{$bar['id']}", ['name' => 'Bar'], 'manager')->assertOk();
        $this->assertSame(['Bar', 'Drinks', 'Grill'], array_column($this->kitchen('GET', 'stations')->json('data'), 'name'));

        // A dish of its own station, then back to the category's.
        $station = fn () => $this->placeOrder($this->shop)->json('data.items.0.station_id');
        $save = fn ($id) => $this->kitchen('PUT', "menu-items/{$this->shop['burger']->id}", ['station_id' => $id], 'manager');
        $save($bar['id'])->assertOk()->assertJsonPath('data.station_id', $bar['id']);
        $this->assertSame($bar['id'], $station());
        $save(null)->assertOk();
        $this->assertSame($this->grill->id, $station());
        $save(999)->assertUnprocessable();

        $category = $this->tea->category;
        $this->kitchen('PUT', "menu-categories/{$category->id}", ['name' => 'Hot', 'station_id' => null], 'manager')->assertOk()->assertJsonPath('data.station_id', null);

        // Deleting a station keeps the dishes and the open order, which then belong to no station.
        [$id] = $this->burgerAndTea();
        $this->kitchen('DELETE', "stations/{$this->grill->id}", [], 'manager')->assertOk();
        $this->assertNull($this->kitchen('GET', "orders/$id")->assertOk()->json('data.items.0.station_id'));
        $this->assertNull($station());
    }
}

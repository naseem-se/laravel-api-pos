<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Station;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class MenuTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    private MenuItem $cola;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->makeRestaurant();
        $drinks = MenuCategory::create(['name' => 'Drinks', 'station_id' => Station::create(['name' => 'Bar'])->id]);
        $this->cola = MenuItem::create(['menu_category_id' => $drinks->id, 'name' => 'Cola', 'price' => 30]);
    }

    public function test_a_combo_is_one_price_and_its_dishes_are_cooked_stocked_and_reported(): void
    {
        $group = $this->cola->modifierGroups()->create(['name' => 'Size', 'selection_type' => 'single', 'pricing_mode' => 'override', 'is_required' => true]);
        [$small, $large] = [$group->options()->create(['name' => 'Small', 'price_delta' => 25]), $group->options()->create(['name' => 'Large', 'price_delta' => 45])];
        $combo = $this->combo(100, [[$this->shop['burger']->id, 1], [$this->cola->id, 1], [$this->cola->id, 1]]);
        [, $firstCola, $secondCola] = array_column($combo['combo_items'], 'id');
        $choose = fn ($part, $option) => ['combo_item_id' => $part, 'group_id' => $group->id, 'option_id' => $option->id];

        $this->order([$combo['id'] => [2, [$choose($firstCola, $small)]]])->assertStatus(400); // the second drink is not chosen
        $order = $this->order([$combo['id'] => [2, [$choose($firstCola, $small), $choose($secondCola, $large)]]])->assertCreated()->json('data');

        // 200 in the ratio 100:25:25, and 2 x 20 for the larger drinks.
        $this->assertEquals([[133.34, 2], [33.33, 2], [73.33, 2]], array_map(fn ($item) => [$item['subtotal'], $item['quantity']], $order['items']));
        $this->assertEquals(240, $order['total_amount']);
        $this->assertSame(['Small', 'Large'], [$order['items'][1]['selected_modifiers'][0]['option_name'], $order['items'][2]['selected_modifiers'][0]['option_name']]);
        $this->assertSame([null, $this->cola->category->station_id], [$order['items'][0]['station_id'], $order['items'][1]['station_id']]);
        $this->assertEquals(['name' => 'Deal', 'quantity' => 2], \Illuminate\Support\Arr::only($order['items'][0]['combo'], ['name', 'quantity']));
        $this->assertEquals(8, $this->stock($this->shop));

        $this->assertSame([], $this->boss('GET', 'reports/summary?days=1')->json('summary.combos'), 'Not a sale until it is paid');
        $this->completeOrder($this->shop, $order['id']);
        $summary = $this->boss('GET', 'reports/summary?days=1')->json('summary');
        $this->assertEquals([240, 10], [$summary['total_revenue'], $summary['food_cost']['cost']]);
        $this->assertEquals(240, array_sum(array_column($summary['dishes'], 'revenue')));
        $this->assertEquals([['name' => 'Deal', 'quantity_sold' => 2, 'revenue' => 240]], $summary['combos']);
    }

    public function test_combo_shares_add_up_to_the_cent(): void
    {
        $tea = MenuItem::create(['menu_category_id' => $this->cola->menu_category_id, 'name' => 'Tea', 'price' => 30]);
        $cake = MenuItem::create(['menu_category_id' => $this->cola->menu_category_id, 'name' => 'Cake', 'price' => 30]);
        $combo = $this->combo(100, [[$this->cola->id, 1], [$tea->id, 1], [$cake->id, 1]]);
        $this->assertEquals([33.34, 33.33, 33.33], array_column($this->order([$combo['id'] => [1, []]])->json('data.items'), 'subtotal'));
        $free = $this->combo(0, [[$this->cola->id, 2]], 'Gift');
        $this->assertEquals(0, $this->order([$free['id'] => [1, []]])->assertCreated()->json('data.total_amount'));
    }

    public function test_what_a_combo_cannot_be(): void
    {
        $burger = $this->shop['burger']->id;
        $combo = $this->combo(100, [[$burger, 1], [$this->cola->id, 1]]);
        $make = fn ($rows, $extra = []) => $this->saveCombo('POST', 'menu-items', 50, $rows, 'Bad', $extra);

        $make([[$burger, 1]])->assertStatus(400);
        $make([[$combo['id'], 1], [$burger, 1]])->assertStatus(400);
        $make([[999, 2]])->assertStatus(400);
        $make([[$burger, 2]], ['modifier_groups' => [['name' => 'Size', 'selection_type' => 'single', 'pricing_mode' => 'additive', 'options' => [['name' => 'Large', 'price_delta' => 5]]]]])->assertStatus(400);
        $this->saveCombo('PUT', "menu-items/$burger", 50, [[$this->cola->id, 2]])->assertStatus(400); // has a recipe
        $this->assertSame(3, MenuItem::count(), 'A refused combo leaves nothing behind');

        $this->boss('DELETE', "menu-items/$burger")->assertConflict();
        $this->boss('PUT', "inventory/menu-items/{$combo['id']}/recipe", ['items' => []])->assertStatus(400);

        $this->cola->update(['is_available' => false]);
        $this->order([$combo['id'] => [1, []]])->assertStatus(400);
        $this->assertFalse($this->menu()[$combo['id']]['is_orderable']);
    }

    public function test_saving_a_combo_keeps_its_rows_so_open_carts_still_work(): void
    {
        $combo = $this->combo(100, [[$this->shop['burger']->id, 1], [$this->cola->id, 1]]);
        $rows = $combo['combo_items'];
        $saved = $this->boss('PUT', "menu-items/{$combo['id']}", ['price' => 110, 'combo_items' => [
            ['id' => $rows[1]['id'], 'menu_item_id' => $this->cola->id, 'quantity' => 3],
        ]])->assertOk()->json('data');
        $this->assertSame([$rows[1]['id'], 3], [$saved['combo_items'][0]['id'], $saved['combo_items'][0]['quantity']]);
        $this->boss('PUT', "menu-items/{$combo['id']}", ['name' => 'New name'])->assertOk()->assertJsonCount(1, 'data.combo_items');
    }

    public function test_a_combo_stays_whole_when_a_bill_is_split_merged_or_edited(): void
    {
        $table = \App\Models\DiningTable::create(['branch_id' => $this->shop['branch']->id, 'table_number' => '1', 'capacity' => 2]);
        $combo = $this->combo(100, [[$this->shop['burger']->id, 1], [$this->cola->id, 2]]);
        $order = $this->order([$combo['id'] => [3, []]], ['order_type' => 'dine-in', 'table_id' => $table->id])->json('data');

        $edited = $this->as($this->shop['users']['waiter'], 'PUT', "orders/{$order['id']}/items", ['items' => [['menu_item_id' => $combo['id'], 'quantity' => 2]]])->assertOk()->json('data');
        $this->assertEquals([200, 2], [$edited['total_amount'], $edited['items'][0]['combo']['quantity']]);
        $this->assertSame(1, Order::find($order['id'])->combos()->count());

        $this->serveOrder($this->shop, $order['id']);
        [$burger, $cola] = array_column($edited['items'], 'id');
        $split = fn ($lines) => $this->as($this->shop['users']['waiter'], 'POST', "orders/{$order['id']}/split", ['idempotency_key' => uniqid(), 'items' => array_map(fn ($line) => ['id' => $line[0], 'quantity' => $line[1]], $lines)]);
        $split([[$burger, 1]])->assertStatus(400);
        $split([[$burger, 1], [$cola, 1]])->assertStatus(400);
        $bill = $split([[$burger, 1], [$cola, 2]])->assertCreated()->json('data');
        $left = $this->boss('GET', "orders/{$order['id']}")->json('data');
        foreach ([$bill, $left] as $half) {
            $this->assertEquals([100, 1, 1], [$half['total_amount'], $half['items'][0]['combo']['quantity'], count(array_unique(array_column(array_column($half['items'], 'combo'), 'id')))]);
        }
        $this->assertNotSame($bill['items'][0]['combo']['id'], $left['items'][0]['combo']['id']);

        $merged = $this->as($this->shop['users']['waiter'], 'POST', "orders/{$order['id']}/merge", ['order_ids' => [$bill['id']]])->assertOk()->json('data');
        $this->assertSame([2, 4], [Order::find($order['id'])->combos()->count(), count($merged['items'])]);
        $this->pay($this->shop, $order['id'])->assertOk();
        $this->assertEquals([['name' => 'Deal', 'quantity_sold' => 2, 'revenue' => 200]], $this->boss('GET', 'reports/summary?days=1')->json('summary.combos'));
    }

    public function test_the_lines_of_split_combo_bills_add_up_to_the_cent(): void
    {
        $combo = $this->combo(99.99, [[$this->shop['burger']->id, 1], [$this->cola->id, 2]]);
        $order = $this->order([$combo['id'] => [4, []]])->json('data');
        $this->serveOrder($this->shop, $order['id']);

        foreach (range(1, 3) as $bill) {
            $items = Order::find($order['id'])->items()->get();
            $this->boss('POST', "orders/{$order['id']}/split", ['idempotency_key' => "bill$bill", 'items' => [
                ['id' => $items[0]->id, 'quantity' => 1], ['id' => $items[1]->id, 'quantity' => 2],
            ]])->assertCreated();
        }
        foreach (Order::with('items')->get() as $bill) {
            $this->assertEqualsWithDelta((float) $bill->subtotal_amount, $bill->items->sum('subtotal'), 0.001);
        }
        $this->assertEqualsWithDelta($order['total_amount'], Order::sum('total_amount'), 0.001);
    }

    public function test_dishes_are_served_only_at_their_times(): void
    {
        config(['app.business_timezone' => 'Asia/Karachi']);
        $at = fn ($local) => $this->travelTo(\Illuminate\Support\Carbon::parse($local, 'Asia/Karachi'));
        $category = "menu-categories/{$this->shop['burger']->menu_category_id}";
        $burger = $this->shop['burger']->id;
        $set = fn ($uri, $days, $from, $to) => $this->boss('PUT', $uri, ['serve_days' => $days, 'serve_from' => $from, 'serve_to' => $to]);
        $served = fn () => $this->menu()[$burger]['is_orderable'];

        $set($category, null, '07:00', '11:00')->assertOk();
        $at('2026-12-14 06:59');
        $this->assertFalse($served()); // a Monday
        $at('2026-12-14 07:00');
        $this->assertTrue($served());
        $order = $this->order([$burger => [1, []]])->assertCreated()->json('data.id');
        $at('2026-12-14 11:00');
        $this->assertFalse($served());
        $this->order([$burger => [1, []]])->assertStatus(400)->assertJsonPath('message', "'Burger' is not served now. It is served: 07:00 to 11:00.");
        $this->as($this->shop['users']['waiter'], 'PUT', "orders/$order/items", ['items' => [['menu_item_id' => $burger, 'quantity' => 2]]])->assertOk();

        // Its own times go before those of the category; Friday's late hours end on Saturday.
        $set("menu-items/$burger", [5], '20:00', '02:00')->assertOk()->assertJsonPath('data.serving_text', 'Fri 20:00 to 02:00');
        foreach (['2026-12-18 01:00' => false, '2026-12-18 19:59' => false, '2026-12-18 20:00' => true, '2026-12-19 01:59' => true, '2026-12-19 02:00' => false, '2026-12-19 21:00' => false] as $time => $expected) {
            $at($time);
            $this->assertSame($expected, $served(), $time);
        }
        $set("menu-items/$burger", range(1, 7), null, null)->assertOk()->assertJsonPath('data.serving_text', 'Always');
        $this->assertTrue($served());

        $set($category, null, '07:00', null)->assertUnprocessable();
        $set($category, null, '07:00', '07:00')->assertUnprocessable();
        $set($category, [8], null, null)->assertUnprocessable();
    }

    public function test_bulk_prices_save_what_was_shown_once_and_log_every_dish(): void
    {
        $burger = $this->shop['burger'];
        $sizes = $burger->modifierGroups()->create(['name' => 'Size', 'selection_type' => 'single', 'pricing_mode' => 'override', 'is_required' => false]);
        $large = $sizes->options()->create(['name' => 'Large', 'price_delta' => 148]);
        $extras = $burger->modifierGroups()->create(['name' => 'Extras', 'selection_type' => 'multiple', 'pricing_mode' => 'additive', 'is_required' => false]);
        $cheese = $extras->options()->create(['name' => 'Cheese', 'price_delta' => 25]);
        $change = ['item_ids' => [$burger->id, $this->cola->id], 'type' => 'percent', 'value' => 10, 'round_to' => 5];
        $send = fn ($data, $role = 'manager') => $this->as($this->shop['users'][$role], 'POST', 'menu-items/bulk-prices', $data);
        AuditLog::query()->delete();

        $preview = $send($change)->assertOk()->json('data');
        $this->assertEquals([[100, 110], [30, 35]], array_map(fn ($row) => [$row['old_price'], $row['new_price']], $preview['changes']));
        $this->assertEquals([148, 165], [$preview['changes'][0]['options'][0]['old_price'], $preview['changes'][0]['options'][0]['new_price']]);
        $this->assertEquals([100, 0], [$burger->fresh()->price, AuditLog::count()]);

        $confirmed = [...$change, 'confirmation' => $preview['confirmation']];
        $send([...$confirmed, 'value' => 50])->assertConflict();
        $send($confirmed)->assertOk();
        $send($confirmed)->assertConflict(); // a double tap
        $this->assertEquals([110, 35, 165, 25], [$burger->fresh()->price, $this->cola->fresh()->price, $large->fresh()->price_delta, $cheese->fresh()->price_delta]);
        $log = AuditLog::orderBy('id')->get();
        $this->assertSame(['MenuItem', 'MenuItemModifierOption', 'MenuItem'], $log->pluck('subject_type')->all());
        $this->assertEquals([100, 110, 'Bulk change +10%', $this->shop['users']['manager']->id], [$log[0]->before['price'], $log[0]->after['price'], $log[0]->after['reason'], $log[0]->user_id]);

        $send([...$change, 'type' => 'amount', 'value' => -35])->assertStatus(400); // the cola would be free
        $send([...$change, 'item_ids' => [$burger->id, 999]])->assertStatus(400);
        $send($change, 'cashier')->assertForbidden();
    }

    public function test_bulk_availability_is_logged_per_dish(): void
    {
        AuditLog::query()->delete();
        $ids = [$this->shop['burger']->id, $this->cola->id];
        $this->boss('PATCH', 'menu-items/bulk-availability', ['item_ids' => $ids, 'is_available' => false])->assertOk()->assertJsonPath('data.changed', 2);
        $this->assertSame([false, false], array_map(fn ($id) => $this->menu()[$id]['is_orderable'], $ids));
        $this->assertSame([[false, 'Changed together with other dishes'], [false, 'Changed together with other dishes']], AuditLog::get()->map(fn ($row) => array_values($row->after))->all());
        $this->boss('PATCH', 'menu-items/bulk-availability', ['item_ids' => $ids, 'is_available' => false])->assertOk();
        $this->assertSame(2, AuditLog::count());
    }

    public function test_food_cost_of_a_combo_is_that_of_its_dishes(): void
    {
        $combo = $this->combo(150, [[$this->shop['burger']->id, 2]], 'Two burgers');
        $mixed = $this->combo(100, [[$this->shop['burger']->id, 1], [$this->cola->id, 1]]);
        $costs = collect($this->boss('GET', 'inventory/food-costs')->json('data'))->keyBy('id');
        $this->assertEquals([10, 140], [$costs[$combo['id']]['cost'], $costs[$combo['id']]['profit']]);
        $this->assertNull($costs[$mixed['id']]['cost'], 'The cola has no recipe');
    }

    public function test_a_held_combo_keeps_its_choices(): void
    {
        $combo = $this->combo(100, [[$this->shop['burger']->id, 1], [$this->cola->id, 1]]);
        $choice = ['group_id' => 1, 'option_id' => 2, 'combo_item_id' => $combo['combo_items'][1]['id']];
        $held = $this->as($this->shop['users']['cashier'], 'POST', 'held-orders', ['idempotency_key' => 'x', 'items' => [['menu_item_id' => $combo['id'], 'quantity' => 1, 'selected_modifiers' => [$choice]]]])->assertSuccessful()->json('data');
        $this->assertEquals($choice, $held['items'][0]['selected_modifiers'][0]);
    }

    private function boss(string $method, string $uri, array $data = [])
    {
        return $this->as($this->shop['users']['owner'], $method, $uri, $data);
    }

    private function menu(): array
    {
        return array_column($this->boss('GET', 'menu-items')->assertOk()->json('data'), null, 'id');
    }

    private function combo(float $price, array $rows, string $name = 'Deal'): array
    {
        return $this->saveCombo('POST', 'menu-items', $price, $rows, $name)->assertCreated()->json('data');
    }

    private function saveCombo(string $method, string $uri, float $price, array $rows, string $name = 'Deal', array $extra = [])
    {
        return $this->boss($method, $uri, [
            'menu_category_id' => $this->shop['burger']->menu_category_id, 'name' => $name, 'price' => $price,
            'combo_items' => array_map(fn ($row) => ['menu_item_id' => $row[0], 'quantity' => $row[1]], $rows), ...$extra,
        ]);
    }

    private function order(array $lines, array $extra = [])
    {
        return $this->placeOrder($this->shop, [
            'items' => array_map(fn ($id, $line) => ['menu_item_id' => $id, 'quantity' => $line[0], 'selected_modifiers' => $line[1]], array_keys($lines), $lines), ...$extra,
        ]);
    }

    public function test_an_option_cannot_make_a_dish_cost_less_than_nothing(): void
    {
        $owner = $this->shop['users']['owner'];
        $dish = fn ($mode, $delta) => $this->as($owner, 'POST', 'menu-items', ['name' => 'Tea', 'category_id' => $this->shop['burger']->menu_category_id, 'price' => 100,
            'modifier_groups' => [['name' => 'Size', 'selection_type' => 'single', 'pricing_mode' => $mode, 'is_required' => false, 'options' => [['name' => 'Odd', 'price_delta' => $delta]]]]]);

        $dish('additive', -250)->assertUnprocessable();
        $dish('override', -1)->assertUnprocessable();
        $made = $dish('additive', -40)->assertCreated();

        // The dish gets cheaper later: the option still cannot take the line below 0.
        MenuItem::find($made->json('data.id'))->update(['price' => 10]);
        $group = $made->json('data.modifier_groups.0');
        $this->placeOrder($this->shop, ['items' => [['menu_item_id' => $made->json('data.id'), 'quantity' => 2,
            'selected_modifiers' => [['group_id' => $group['id'], 'option_id' => $group['options'][0]['id']]]]]])
            ->assertCreated()->assertJsonPath('data.total_amount', 0);
    }
}

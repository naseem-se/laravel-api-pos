<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class StockTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->makeRestaurant();
    }

    public function test_amounts_are_converted_to_the_stock_unit(): void
    {
        $flour = $this->item(['name' => 'Flour', 'unit' => 'kg', 'purchase_unit' => 'sack', 'units_per_purchase_unit' => 25, 'cost_per_unit' => 100]);
        $adjust = fn ($data) => $this->boss('POST', "inventory/items/$flour/adjustments", ['direction' => 'add', 'notes' => 'x', ...$data]);

        $adjust(['quantity' => 2, 'unit' => 'sack', 'unit_cost' => 2500])->assertOk();
        $this->assertOnHand($flour, 50);
        $this->assertEquals(100, InventoryItem::find($flour)->cost_per_unit);

        $adjust(['quantity' => 500, 'unit' => 'g', 'direction' => 'remove'])->assertOk();
        $this->assertOnHand($flour, 49.5);

        $adjust(['quantity' => 1, 'unit' => 'ml'])->assertStatus(400);
        $adjust(['quantity' => 0.01, 'unit' => 'g'])->assertStatus(400); // would be stored as nothing
        $this->assertOnHand($flour, 49.5);

        $units = collect($this->boss('GET', 'inventory/items')->json('data'))->firstWhere('id', $flour)['units'];
        $this->assertEquals([['unit' => 'kg', 'factor' => 1], ['unit' => 'sack', 'factor' => 25], ['unit' => 'g', 'factor' => 0.001]], $units);
    }

    public function test_a_purchase_keeps_the_suppliers_units_and_money_and_adds_the_converted_stock(): void
    {
        $rice = $this->item(['name' => 'Rice', 'unit' => 'g', 'purchase_unit' => 'bag', 'units_per_purchase_unit' => 3000]);
        $purchase = $this->boss('POST', 'purchases', ['purchase_date' => '2026-12-19', 'items' => [
            ['inventory_item_id' => $rice, 'quantity' => 2, 'unit' => 'bag', 'unit_cost' => 1000, 'expires_on' => '2027-06-01'],
        ]])->assertCreated()->json('data');

        $this->assertEquals(2000, $purchase['total_amount']); // not 1,999.80, as rounding the cost per gram would give
        $this->assertSame('bag', $purchase['items'][0]['unit']);
        $this->boss('POST', "purchases/{$purchase['id']}/receive")->assertOk();

        $this->assertOnHand($rice, 6000);
        $this->assertEquals(0.3333, InventoryItem::find($rice)->cost_per_unit);
        $this->assertSame('2027-06-01', InventoryTransaction::where('type', 'purchase')->first()->expires_on->toDateString());
    }

    public function test_the_unit_cannot_change_under_existing_amounts(): void
    {
        $id = $this->shop['bun']->id;
        $this->boss('PUT', "inventory/items/$id", ['unit' => 'kg'])->assertStatus(400);
        $empty = $this->item(['name' => 'Salt', 'unit' => 'g']);
        $this->boss('PUT', "inventory/items/$empty", ['unit' => 'kg'])->assertOk();
    }

    public function test_waste_needs_a_reason_and_cannot_exceed_the_stock(): void
    {
        $uri = "inventory/items/{$this->shop['bun']->id}/adjustments";
        $this->boss('POST', $uri, ['direction' => 'waste', 'quantity' => 3])->assertUnprocessable();
        $this->boss('POST', $uri, ['direction' => 'waste', 'quantity' => 3, 'reason' => 'other'])->assertUnprocessable();
        $this->boss('POST', $uri, ['direction' => 'waste', 'quantity' => 11, 'reason' => 'expired'])->assertStatus(400);
        $this->boss('POST', $uri, ['direction' => 'waste', 'quantity' => 3, 'reason' => 'expired'])->assertOk();

        $this->assertEquals(7, $this->stock($this->shop));
        $this->assertDatabaseHas('inventory_transactions', ['type' => 'wastage', 'reason' => 'expired', 'quantity_change' => -3, 'unit_cost' => 5]);
    }

    public function test_a_count_sets_the_stock_exactly_and_records_every_line(): void
    {
        $sugar = $this->item(['name' => 'Sugar', 'unit' => 'kg', 'current_stock' => 4, 'cost_per_unit' => 20]);
        $salt = $this->item(['name' => 'Salt', 'unit' => 'kg', 'current_stock' => 2]);
        $this->countStock([[$this->shop['bun']->id, 10, 7.5], [$sugar, 4, 6.1234], [$salt, 2, 2]])
            ->assertOk()->assertJsonPath('data', ['counted' => 3, 'changed' => 2]);

        $this->assertOnHand($this->shop['bun']->id, 7.5);
        $this->assertOnHand($sugar, 6.1234);
        $this->assertEquals(20, InventoryItem::find($sugar)->cost_per_unit); // found stock does not change the cost
        $this->assertSame(3, InventoryTransaction::where('type', 'count')->count());
        $this->assertEquals(InventoryItem::find($sugar)->current_stock, InventoryTransaction::where('inventory_item_id', $sugar)->sum('quantity_change'));
    }

    public function test_a_count_is_refused_when_stock_moved_meanwhile(): void
    {
        $sugar = $this->item(['name' => 'Sugar', 'unit' => 'kg', 'current_stock' => 4]);
        $this->placeOrder($this->shop)->assertCreated(); // 10 buns become 9

        $response = $this->countStock([[$sugar, 4, 1], [$this->shop['bun']->id, 10, 8]])->assertConflict();
        $this->assertStringContainsString('Bun', $response->json('message'));
        $this->assertOnHand($sugar, 4);
        $this->assertOnHand($this->shop['bun']->id, 9);
    }

    public function test_options_use_more_or_less_stock_and_a_cancel_returns_exactly_that(): void
    {
        $beef = $this->item(['name' => 'Beef', 'unit' => 'kg', 'current_stock' => 10]);
        $cheese = $this->item(['name' => 'Cheese', 'unit' => 'g', 'current_stock' => 1000]);
        $burger = $this->shop['burger'];
        [$size, $extras] = [$burger->modifierGroups()->create(['name' => 'Size', 'selection_type' => 'single', 'pricing_mode' => 'additive']),
            $burger->modifierGroups()->create(['name' => 'Extras', 'selection_type' => 'multiple', 'pricing_mode' => 'additive'])];
        $large = $size->options()->create(['name' => 'Large', 'price_delta' => 50])->id;
        $noCheese = $extras->options()->create(['name' => 'No cheese', 'price_delta' => 0])->id;

        $saved = $this->boss('PUT', "inventory/menu-items/{$burger->id}/recipe", [
            'items' => [['inventory_item_id' => $beef, 'quantity_per_item' => 150, 'unit' => 'g'], ['inventory_item_id' => $cheese, 'quantity_per_item' => 20]],
            'options' => [
                ['option_id' => $large, 'items' => [['inventory_item_id' => $beef, 'quantity_per_item' => 100, 'unit' => 'g']]],
                ['option_id' => $noCheese, 'items' => [['inventory_item_id' => $cheese, 'quantity_per_item' => -20]]],
            ],
        ])->assertOk()->json('data');
        $this->assertEquals(0.15, $saved['items'][0]['quantity_per_item']);
        $this->assertEquals(0.1, $saved['options'][0]['items'][0]['quantity_per_item']);

        $order = fn ($options, $quantity) => $this->placeOrder($this->shop, ['items' => [[
            'menu_item_id' => $burger->id, 'quantity' => $quantity,
            'selected_modifiers' => array_map(fn ($id) => ['group_id' => $id === $large ? $size->id : $extras->id, 'option_id' => $id], $options),
        ]]])->assertCreated()->json('data.id');

        $order([], 1);
        $this->assertOnHand($beef, 9.85);
        $this->assertOnHand($cheese, 980);

        $id = $order([$large, $noCheese], 2);
        $this->assertOnHand($beef, 9.35);
        $this->assertOnHand($cheese, 980);

        // A later recipe change must not alter what the cancelled order gives back.
        $this->boss('PUT', "inventory/menu-items/{$burger->id}/recipe", ['items' => [], 'options' => [['option_id' => $large, 'items' => []]]])->assertOk();
        $this->as($this->shop['users']['cashier'], 'PATCH', "orders/$id/cancel")->assertOk();
        $this->assertOnHand($beef, 9.85);

        // Out of stock, but still named by the "No cheese" option.
        $this->boss('POST', "inventory/items/$cheese/adjustments", ['direction' => 'remove', 'quantity' => 980, 'notes' => 'x'])->assertOk();
        $this->assertStringContainsString('recipe', $this->boss('DELETE', "inventory/items/$cheese")->assertConflict()->json('message'));
        $other = $this->item(['name' => 'Water', 'unit' => 'ml']);
        $twice = ['option_id' => $large, 'items' => array_fill(0, 2, ['inventory_item_id' => $other, 'quantity_per_item' => 1])];
        $this->boss('PUT', "inventory/menu-items/{$burger->id}/recipe", ['items' => [], 'options' => [$twice]])->assertStatus(400);
        $this->boss('PUT', "inventory/menu-items/{$burger->id}/recipe", ['items' => [], 'options' => [['option_id' => 9999, 'items' => []]]])->assertStatus(400);
    }

    public function test_renaming_an_option_keeps_what_it_uses(): void
    {
        $burger = $this->shop['burger'];
        $group = $burger->modifierGroups()->create(['name' => 'Size', 'selection_type' => 'single', 'pricing_mode' => 'additive']);
        $option = $group->options()->create(['name' => 'Large', 'price_delta' => 50]);
        $option->inventoryItems()->attach($this->shop['bun']->id, ['quantity_per_item' => 1]);

        $this->boss('PUT', "menu-items/{$burger->id}", ['modifier_groups' => [[
            'id' => $group->id, 'name' => 'Portion', 'selection_type' => 'single', 'pricing_mode' => 'additive',
            'options' => [['name' => 'Small', 'price_delta' => 0], ['id' => $option->id, 'name' => 'Big', 'price_delta' => 60]],
        ]]])->assertOk();

        $this->assertSame('Big', $option->fresh()->name);
        $this->assertSame(1, $option->inventoryItems()->count());
        $this->assertSame(2, $group->options()->count());
    }

    public function test_expiring_stock_is_what_is_left_of_the_dated_deliveries(): void
    {
        $milk = $this->item(['name' => 'Milk', 'unit' => 'l']);
        $day = fn ($days) => BusinessTime::now()->addDays($days)->toDateString();
        $add = fn ($quantity, $days) => $this->boss('POST', "inventory/items/$milk/adjustments", ['direction' => 'add', 'quantity' => $quantity, 'notes' => 'x', 'expires_on' => $days === null ? null : $day($days)])->assertOk();
        $use = fn ($quantity) => $this->boss('POST', "inventory/items/$milk/adjustments", ['direction' => 'remove', 'quantity' => $quantity, 'notes' => 'x'])->assertOk();
        $list = fn () => array_map(fn ($line) => [$line['expires_on'], $line['quantity'], $line['is_expired']], $this->boss('GET', 'inventory/expiring')->assertOk()->json('data'));

        $add(5, -1);
        $add(4, 0);
        $add(3, 7);
        $add(2, 8);
        $this->assertEquals([[$day(-1), 5, true], [$day(0), 4, false], [$day(7), 3, false]], $list());

        $use(7);
        $this->assertEquals([[$day(0), 2, false], [$day(7), 3, false]], $list());

        $use(7);
        $this->assertEquals([], $list());

        $add(6, 3);
        $add(4, -1); // delivered later, but already out of date
        $this->boss('POST', "inventory/items/$milk/adjustments", ['direction' => 'waste', 'quantity' => 4, 'reason' => 'expired'])->assertOk();
        $this->assertEquals([[$day(3), 6, false]], $list());

        $use(6);
        $add(2, -1);
        $add(9, null);
        $use(2);
        $this->assertEquals([], $list()); // the old litres went first

        // A cancelled order gives its milk back without a date, so it is the next to be used.
        $use(9);
        $add(5, 2);
        $this->shop['burger']->inventoryItems()->attach($milk, ['quantity_per_item' => 1]);
        $id = $this->placeOrder($this->shop)->assertCreated()->json('data.id');
        $this->assertEquals([[$day(2), 4, false]], $list());
        $this->as($this->shop['users']['cashier'], 'PATCH', "orders/$id/cancel")->assertOk();
        $this->placeOrder($this->shop)->assertCreated();
        $this->assertEquals([[$day(2), 4, false]], $list());
    }

    private function boss(string $method, string $uri, array $data = [])
    {
        return $this->as($this->shop['users']['manager'], $method, $uri, $data);
    }

    private function item(array $data): int
    {
        return $this->boss('POST', 'inventory/items', ['low_stock_threshold' => 0, 'cost_per_unit' => 0, ...$data])->assertCreated()->json('data.id');
    }

    private function countStock(array $lines)
    {
        return $this->boss('POST', 'inventory/counts', ['items' => array_map(
            fn ($line) => ['inventory_item_id' => $line[0], 'expected' => $line[1], 'counted' => $line[2]], $lines
        )]);
    }

    private function assertOnHand(int $id, float $expected): void
    {
        $this->assertEquals($expected, InventoryItem::find($id)->current_stock);
    }
}

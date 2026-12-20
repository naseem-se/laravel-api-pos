<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class FoodCostTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->makeRestaurant(); // burger 100, one bun at 5
    }

    public function test_the_cost_of_a_dish_and_its_options(): void
    {
        $burger = $this->shop['burger'];
        $beef = $this->item('Beef', 'kg', 200);
        $cheese = $this->item('Cheese', 'g', 0.5);
        $sauce = $this->item('Sauce', 'ml', 0);
        $size = $burger->modifierGroups()->create(['name' => 'Size', 'selection_type' => 'single', 'pricing_mode' => 'override']);
        $large = $size->options()->create(['name' => 'Large', 'price_delta' => 160]);
        $extras = $burger->modifierGroups()->create(['name' => 'Extras', 'selection_type' => 'multiple', 'pricing_mode' => 'additive']);
        $noCheese = $extras->options()->create(['name' => 'No cheese', 'price_delta' => 0]);
        $extras->options()->create(['name' => 'Cut in half', 'price_delta' => 0]);
        MenuItem::create(['menu_category_id' => $burger->menu_category_id, 'name' => 'Tea', 'price' => 50]);

        $this->recipe([[$this->shop['bun'], 1], [$beef, 0.1], [$cheese, 20], [$sauce, 5]], [
            ['option_id' => $large->id, 'items' => [['inventory_item_id' => $beef->id, 'quantity_per_item' => 50, 'unit' => 'g']]],
            ['option_id' => $noCheese->id, 'items' => [['inventory_item_id' => $cheese->id, 'quantity_per_item' => -30]]], // more than there is
        ]);

        [$plain, $tea] = $this->boss('GET', 'inventory/food-costs')->assertOk()->json('data');
        $figures = fn ($row) => [$row['name'], $row['price'], $row['cost'], $row['profit'], $row['cost_percent']];
        $this->assertEquals(['Burger', 100, 35, 65, 35], $figures($plain)); // 5 + 20 + 10 + 0
        $this->assertSame(['Sauce'], $plain['items_without_cost']);
        $this->assertEquals([['Large', 160, 45, 115, 28.1], ['No cheese', 100, 25, 75, 25]], array_map($figures, $plain['options']));
        $this->assertEquals(['Tea', 50, null, null, null], $figures($tea));
    }

    public function test_profit_per_dish_uses_the_cost_at_the_time_of_sale(): void
    {
        $burger = $this->shop['burger'];
        $tea = MenuItem::create(['menu_category_id' => $burger->menu_category_id, 'name' => 'Tea', 'price' => 50]);
        $sell = fn ($items) => $this->completeOrder($this->shop, $this->placeOrder($this->shop, ['items' => $items])->assertCreated()->json('data.id'));

        $sell([['menu_item_id' => $burger->id, 'quantity' => 2], ['menu_item_id' => $tea->id, 'quantity' => 1]]); // buns at 5
        $this->boss('PUT', "inventory/items/{$this->shop['bun']->id}", ['cost_per_unit' => 8, 'cost_reason' => 'Dearer'])->assertOk();
        $sell([['menu_item_id' => $burger->id, 'quantity' => 1]]); // bun at 8

        // Neither a cancelled order nor an open one is a sale; an edited order counts once.
        $this->placeOrder($this->shop)->assertCreated();
        $id = $this->placeOrder($this->shop)->json('data.id');
        $this->as($this->shop['users']['cashier'], 'PATCH', "orders/$id/cancel")->assertOk();
        $id = $this->placeOrder($this->shop)->json('data.id');
        $this->as($this->shop['users']['cashier'], 'PUT', "orders/$id/items", ['items' => [['menu_item_id' => $burger->id, 'quantity' => 2]]])->assertOk();
        $this->completeOrder($this->shop, $id); // 2 at 8

        $summary = $this->summary();
        [$burgers, $teas] = $summary['dishes'];
        $this->assertEquals(['Burger', 5, 500, 34, 466, 6.8], [$burgers['name'], $burgers['quantity_sold'], $burgers['revenue'], $burgers['cost'], $burgers['profit'], $burgers['cost_percent']]);
        $this->assertEquals([1, 50, 0, null, null], [$teas['quantity_sold'], $teas['revenue'], $teas['costed_quantity'], $teas['cost'], $teas['profit']]);
        $this->assertEquals(['cost' => 34, 'gross_profit' => 516, 'cost_percent' => 6.8, 'sales_without_cost' => 50], $summary['food_cost']);
        $this->assertStringNotContainsString('"cost"', $this->as($this->shop['users']['waiter'], 'GET', "orders/$id")->assertOk()->getContent());

        // A refund takes money back, not ingredients. A new cost or recipe leaves the past alone.
        $this->refund($this->shop, $id, 200)->assertOk();
        $this->boss('PUT', "inventory/items/{$this->shop['bun']->id}", ['cost_per_unit' => 50, 'cost_reason' => 'Typo'])->assertOk();
        $this->recipe([]);
        $this->assertEquals(['cost' => 34, 'gross_profit' => 316, 'cost_percent' => 6.8, 'sales_without_cost' => 50], $this->summary()['food_cost']);
    }

    public function test_sales_from_before_a_recipe_and_of_deleted_dishes_are_kept_apart(): void
    {
        $burger = $this->shop['burger'];
        $sell = fn ($id, $quantity) => $this->completeOrder($this->shop, $this->placeOrder($this->shop, ['items' => [['menu_item_id' => $id, 'quantity' => $quantity]]])->json('data.id'));
        $this->recipe([]);
        $sell($burger->id, 3);
        $this->recipe([[$this->item('Beef', 'kg', 0), 0.1], [$this->shop['bun'], 1]]);
        $sell($burger->id, 1);
        foreach (['Tea', 'Coffee'] as $name) {
            $dish = MenuItem::create(['menu_category_id' => $burger->menu_category_id, 'name' => $name, 'price' => 50]);
            $sell($dish->id, 1);
            $dish->delete();
        }

        $dishes = $this->summary()['dishes'];
        $this->assertSame(['Burger', 'Coffee', 'Tea'], array_column($dishes, 'name'));
        $this->assertEquals([4, 1, 100, 5, 95], [$dishes[0]['quantity_sold'], $dishes[0]['costed_quantity'], $dishes[0]['costed_sales'], $dishes[0]['cost'], $dishes[0]['profit']]);
    }

    private function boss(string $method, string $uri, array $data = [])
    {
        return $this->as($this->shop['users']['manager'], $method, $uri, $data);
    }

    private function summary(): array
    {
        return $this->boss('GET', 'reports/summary?days=1')->assertOk()->json('summary');
    }

    private function item(string $name, string $unit, float $cost): InventoryItem
    {
        return InventoryItem::create(['name' => $name, 'unit' => $unit, 'current_stock' => 1000, 'cost_per_unit' => $cost]);
    }

    private function recipe(array $lines, array $options = []): void
    {
        $this->boss('PUT', "inventory/menu-items/{$this->shop['burger']->id}/recipe", [
            'items' => array_map(fn ($line) => ['inventory_item_id' => $line[0]->id, 'quantity_per_item' => $line[1]], $lines),
            'options' => $options,
        ])->assertOk();
    }
}

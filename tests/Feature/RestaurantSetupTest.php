<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\MenuItem;
use App\Models\Order;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class RestaurantSetupTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    public function test_a_restaurant_with_no_location_can_add_tables_and_sell(): void
    {
        $shop = $this->makeRestaurant(withBranch: false);

        $table = $this->as($shop['users']['owner'], 'POST', 'tables', ['table_number' => 'T1'])->assertCreated();
        $this->placeOrder($shop, ['order_type' => 'dine-in', 'table_id' => $table->json('data.id')])->assertCreated();
        $this->placeOrder($shop)->assertCreated();

        $this->assertSame(1, Branch::count());
        $this->assertSame(0, Order::whereNull('branch_id')->count());
    }

    public function test_staff_without_a_location_see_todays_orders_on_the_dashboard(): void
    {
        $shop = $this->makeRestaurant();
        $this->placeOrder($shop);

        $stats = $this->as($shop['users']['cashier'], 'GET', 'dashboard/stats')->assertOk()->json('stats');
        $this->assertContains(1, array_values($stats));
    }

    public function test_tables_can_be_edited(): void
    {
        $shop = $this->makeRestaurant();
        $owner = $shop['users']['owner'];
        $id = $this->as($owner, 'POST', 'tables', ['table_number' => 'T1'])->json('data.id');
        $this->as($owner, 'POST', 'tables', ['table_number' => 'T2'])->assertCreated();

        $this->as($owner, 'PUT', "tables/$id", ['table_number' => 'T1', 'capacity' => 6])->assertOk();
        $this->as($owner, 'PUT', "tables/$id", ['table_number' => 'T2'])->assertConflict();

        $this->assertSame(6, DiningTable::find($id)->capacity);
    }

    public function test_a_table_with_an_open_order_cannot_be_deleted(): void
    {
        $shop = $this->makeRestaurant();
        $owner = $shop['users']['owner'];
        $id = $this->as($owner, 'POST', 'tables', ['table_number' => 'T1'])->json('data.id');
        $orderId = $this->placeOrder($shop, ['order_type' => 'dine-in', 'table_id' => $id])->json('data.id');

        $this->as($owner, 'DELETE', "tables/$id")->assertConflict();
        $this->as($owner, 'PATCH', "orders/$orderId/cancel")->assertOk();
        $this->as($owner, 'DELETE', "tables/$id")->assertOk();
    }

    public function test_recipe_description_and_image_can_be_cleared(): void
    {
        $shop = $this->makeRestaurant();
        $owner = $shop['users']['owner'];
        $uri = "menu-items/{$shop['burger']->id}";
        $this->as($owner, 'PUT', $uri, ['description' => 'Beef', 'image_url' => 'https://example.test/a.jpg'])->assertOk();

        $this->as($owner, 'PUT', $uri, ['description' => null, 'image_url' => null])->assertOk();
        $this->as($owner, 'PUT', "inventory/$uri/recipe", ['items' => []])->assertOk();

        $burger = MenuItem::find($shop['burger']->id);
        $this->assertSame([null, null, 'Burger'], [$burger->description, $burger->image_url, $burger->name]);
        $this->assertSame(0, $burger->inventoryItems()->count());
    }

    public function test_the_business_day_starts_at_local_midnight(): void
    {
        config(['app.business_timezone' => 'Asia/Karachi']); // UTC+5
        Carbon::setTestNow('2026-01-10 20:30:00'); // 01:30 on the 11th in Karachi

        $this->assertSame('2026-01-10 19:00:00', BusinessTime::startOfDay()->toDateTimeString());

        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');
        $this->completeOrder($shop, $id);

        $report = $this->as($shop['users']['owner'], 'GET', 'reports/export?days=1')->assertOk();
        $this->assertStringContainsString('2026-01-11', $report->streamedContent());
        $summary = $this->as($shop['users']['owner'], 'GET', 'reports/summary?days=1')->assertOk();
        $this->assertStringContainsString('2026-01-11', $summary->getContent());
        Carbon::setTestNow();
    }
}

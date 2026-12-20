<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class LongHistoryTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->makeRestaurant();
    }

    private function orders(string $query): array
    {
        $response = $this->as($this->shop['users']['owner'], 'GET', "orders?$query")->assertOk();

        return [$response->json('meta.total'), $response->json('count_is_minimum'), array_column($response->json('data'), 'order_number')];
    }

    public function test_counting_stops_a_thousand_orders_past_the_page_but_every_page_opens(): void
    {
        $rows = array_map(fn ($n) => [
            'order_number' => $n, 'order_type' => 'takeaway', 'status' => 'completed',
            'subtotal_amount' => 100, 'total_amount' => 100, 'created_at' => now()->addSeconds($n), 'updated_at' => now(),
        ], range(1, 1050));
        foreach (array_chunk($rows, 350) as $chunk) {
            Order::insert($chunk);
        }

        $this->assertSame([1001, true, [1050, 1049]], $this->orders('per_page=2'));
        $this->assertSame([1001, true, [1050, 1049]], $this->orders('per_page=2&status=completed&order_type=takeaway'));
        $this->assertSame([1050, false, [2, 1]], $this->orders('per_page=2&page=525'));
        $this->assertSame([1050, false, range(50, 1)], $this->orders('per_page=50&page=21'));
        $this->assertSame([0, false, []], $this->orders('per_page=2&status=cancelled'));
    }

    public function test_one_search_finds_number_name_phone_and_table(): void
    {
        $table = DiningTable::create(['table_number' => 'Garden 7', 'capacity' => 2]);
        $place = fn (array $data) => $this->placeOrder($this->shop, $data)->assertCreated()->json('data.order_number');
        $seated = $place(['order_type' => 'dine-in', 'table_id' => $table->id]);
        $named = $place(['customer_name' => 'Mariam Garden']);
        $known = $place(['customer_name' => 'Omar', 'customer_phone' => '0300 1234567']);
        Order::where('order_number', $known)->update(['order_number' => 98765, 'status' => 'cancelled']);

        $found = fn (string $search, string $more = '') => $this->orders('search='.urlencode($search).$more);
        $this->assertSame([2, false, [$named, $seated]], $found('garden'));
        $this->assertSame([1, false, [$seated]], $found('Garden', '&order_type=dine-in'));
        foreach (['98765', '#98765', '876', 'mar', '+92 300 1234567'] as $search) {
            $this->assertContains(98765, $found($search)[2], $search);
        }
        $this->assertSame([], $found('98765', '&status=pending')[2]);
        $this->assertSame([0, false, []], $found('nobody'));
        // Found in two places, listed once.
        Order::where('order_number', $named)->update(['table_id' => $table->id]);
        $this->assertSame([2, false, [$named, $seated]], $found('garden'));
    }

    public function test_customers_sort_by_visits_money_and_last_visit(): void
    {
        $visit = function (string $name, string $phone, int $burgers) {
            $this->completeOrder($this->shop, $this->placeOrder($this->shop, ['customer_name' => $name, 'customer_phone' => $phone], $burgers)->json('data.id'));
            $this->travel(1)->hours();
        };
        $visit('Often', '03001111111', 1);
        $visit('Often', '03001111111', 1);
        $visit('Rich', '03002222222', 5);
        Customer::create(['name' => 'Absent', 'phone' => '03003333333', 'phone_key' => Customer::phoneKey('03003333333')]);

        $by = fn (string $sort) => $this->as($this->shop['users']['owner'], 'GET', "customers?sort=$sort")->assertOk()->assertJsonPath('meta.total', 3)->json('data');
        $this->assertSame(['Often', 'Rich', 'Absent'], array_column($by('visits'), 'name'));
        $this->assertSame([2, 1, 0], array_column($by('visits'), 'visits'));
        $this->assertSame(['Rich', 'Often', 'Absent'], array_column($by('spent'), 'name'));
        $this->assertSame(['Rich', 'Often', 'Absent'], array_column($by('last_visit'), 'name'));
    }

    public function test_the_kitchen_list_leaves_out_money_and_staff(): void
    {
        $this->placeOrder($this->shop)->assertCreated();
        $get = fn (string $query) => $this->as($this->shop['users']['kitchen'], 'GET', "orders?$query")->assertOk()->json('data.0');
        $this->assertSame([], array_intersect(['payments', 'placed_by', 'branch'], array_keys($get('sort=kitchen&per_page=100'))));
        $this->assertNotEmpty($get('sort=kitchen')['items'][0]['name']);
        $this->assertArrayHasKey('payments', $get('per_page=100'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

/** One worked example, added up by hand, seen through every report. */
class ManagementReportTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => 'Asia/Karachi']);
        Carbon::setTestNow('2027-02-10 10:00');
        $this->shop = $this->makeRestaurant(); // burger 100, uses one bun of 5
        $this->shop['bun']->update(['current_stock' => 100]);
        $this->boss('PUT', 'restaurants/me', ['tax_rate_percent' => 10])->assertOk();
    }

    private function boss(string $method, string $uri, array $data = [])
    {
        return $this->as($this->shop['users']['owner'], $method, $uri, $data);
    }

    private function report(string $name, string $query = 'from=2027-03-01&to=2027-03-31'): array
    {
        $response = $this->boss('GET', "reports/$name?$query")->assertOk();

        return $response->json($name === 'summary' ? 'summary' : 'data');
    }

    private function sell(int $quantity, array $payment = []): int
    {
        $id = $this->placeOrder($this->shop, quantity: $quantity)->assertCreated()->json('data.id');
        $this->serveOrder($this->shop, $id);
        $this->pay($this->shop, $id, $payment)->assertOk();

        return $id;
    }

    private function stockChange(string $direction, float $quantity, array $more = []): void
    {
        $this->boss('POST', "inventory/items/{$this->shop['bun']->id}/adjustments", ['direction' => $direction, 'quantity' => $quantity, 'notes' => 'x', ...$more])->assertSuccessful();
    }

    private function march(): void
    {
        // February: outside the period, but its last sale is refunded in March.
        $old = $this->sell(2);
        $this->stockChange('waste', 1, ['reason' => 'expired']);

        // 28 February in UTC, already 1 March in Pakistan: 3 burgers at 10% tax.
        Carbon::setTestNow('2027-02-28 19:30');
        $this->sell(3, ['method' => 'card']);

        Carbon::setTestNow('2027-03-15 10:00');
        $this->boss('PUT', 'restaurants/me', ['tax_rate_percent' => 5])->assertOk();
        $this->sell(2, ['discount_amount' => 10, 'discount_reason' => 'Regular']);
        $this->refund($this->shop, $old, 110)->assertOk();
        $this->stockChange('waste', 4, ['reason' => 'spoiled']);
        $cancelled = $this->placeOrder($this->shop)->json('data.id');
        $this->boss('PATCH', "orders/$cancelled/status", ['status' => 'preparing'])->assertOk();
        $this->boss('PATCH', "orders/$cancelled/cancel")->assertOk();
        $left = (float) InventoryItem::find($this->shop['bun']->id)->current_stock;
        $this->boss('POST', 'inventory/counts', ['items' => [['inventory_item_id' => $this->shop['bun']->id, 'expected' => $left, 'counted' => $left - 2]]])->assertSuccessful();
        $this->boss('POST', 'expenses', ['category' => 'Rent', 'description' => 'Rent', 'amount' => 50, 'payment_method' => 'card', 'expense_date' => '2027-03-15'])->assertSuccessful();

        // 31 March in UTC, already April in Pakistan.
        Carbon::setTestNow('2027-03-31 19:30');
        $this->sell(1);
        $this->stockChange('waste', 1, ['reason' => 'expired']);
        $this->stockChange('add', 10, ['unit_cost' => 5]);
    }

    public function test_profit_takes_off_ingredients_waste_and_expenses(): void
    {
        $this->march();
        $summary = $this->report('summary');

        // Sales 500 - 10 discount - 100 refunded = 390; five burgers cost 25; wasted 4 + 1 cancelled = 25; rent 50.
        $this->assertEquals([390, 25, 365, 25, 10, 50, 290], [
            $summary['total_revenue'], $summary['food_cost']['cost'], $summary['food_cost']['gross_profit'],
            $summary['waste'], $summary['count_difference'], $summary['expenses']['total'], $summary['net_profit'],
        ]);
    }

    public function test_the_home_page_shows_the_same_money_as_the_reports(): void
    {
        $this->march(); // ends at 00:30 on 1 April in Pakistan
        $home = $this->boss('GET', 'reports/today')->assertOk()->json('data');
        $this->assertEquals([100, 5, 5, 90], [$home['today']['total_revenue'], $home['today']['food_cost']['cost'], $home['today']['waste'], $home['today']['net_profit']]);
        $this->assertEquals($home['today'], $home['month'], 'On the first day both are the same');

        Carbon::setTestNow('2027-03-15 12:00');
        $home = $this->boss('GET', 'reports/today')->assertOk()->json('data');
        foreach (['today' => 'from=2027-03-15&to=2027-03-15', 'month' => 'from=2027-03-01&to=2027-03-15'] as $part => $query) {
            $report = $this->report('summary', $query);
            foreach ($home[$part] as $key => $value) {
                $this->assertEquals($report[$key], $value, "$part $key");
            }
        }
        $this->assertEquals(390, $home['month']['total_revenue']);
        $this->assertSame('2027-03-09', $home['week'][0]['date']);
        $this->assertCount(7, $home['week']);
        $this->assertEquals($home['today']['total_revenue'], $home['week'][6]['revenue']);
    }

    public function test_earlier_days_are_compared_up_to_the_same_time(): void
    {
        foreach (['2027-03-03 10:00' => 1, '2027-03-03 14:00' => 5, '2027-03-09 10:00' => 2, '2027-03-09 14:00' => 3] as $time => $burgers) {
            Carbon::setTestNow($time);
            $this->sell($burgers);
        }
        Carbon::setTestNow('2027-03-10 12:00');
        $home = $this->boss('GET', 'reports/today')->assertOk()->json('data');

        $this->assertEquals([0, 200, 100], [$home['today']['total_revenue'], $home['yesterday_by_now'], $home['last_week_by_now']]);
    }

    public function test_tax_per_rate_and_day_adds_up_to_the_tax_in_the_summary(): void
    {
        $this->march();
        $tax = $this->report('tax');

        $this->assertEquals([
            ['rate' => '10.00', 'orders' => 1, 'net_sales' => 200, 'tax' => 20], // 300 + 30, less 100 + 10 refunded
            ['rate' => '5.00', 'orders' => 1, 'net_sales' => 190, 'tax' => 10],
        ], array_map(fn ($row) => [...$row, 'rate' => number_format((float) $row['rate'], 2)], $tax['by_rate']));
        $this->assertEquals([
            ['period' => '2027-03-01', 'orders' => 1, 'net_sales' => 300, 'tax' => 30],
            ['period' => '2027-03-15', 'orders' => 1, 'net_sales' => 90, 'tax' => 0],
        ], $tax['by_period']);
        $this->assertEquals(['orders' => 2, 'net_sales' => 390, 'tax' => 30], $tax['total']);
        $this->assertEquals($this->report('summary')['tax'], $tax['total']['tax']);

        // A long period is shown per month.
        $this->assertEquals([['2027-02', 1, 20], ['2027-03', 2, 30], ['2027-04', 1, 5]], array_map(
            fn ($row) => [$row['period'], $row['orders'], $row['tax']],
            $this->report('tax', 'from=2027-01-01&to=2027-12-31')['by_period'],
        ));
    }

    public function test_cashiers_show_sales_money_discounts_and_drawers(): void
    {
        $this->march();
        Carbon::setTestNow('2027-03-20 10:00');
        $drawer = $this->as($this->shop['users']['cashier'], 'GET', 'shifts/current')->json('data');
        $this->as($this->shop['users']['cashier'], 'POST', "shifts/{$drawer['id']}/close", ['counted_cash' => $drawer['expected_cash'] - 7, 'notes' => 'Short'])->assertOk();
        $report = $this->report('cashiers');

        $people = array_column($report['people'], null, 'name');
        $cashier = $people['cashier'];
        // Cash 200 + 10 tax - 10; card 300 + 30. The owner gave 110 back on an order the cashier had taken.
        $this->assertEquals([2, 390, 200, 330, 0, 530, 10], [$cashier['orders'], $cashier['net_sales'], $cashier['cash'], $cashier['card'], $cashier['refunds'], $cashier['received'], $cashier['discounts']]);
        $this->assertEquals([0, 0, -110, -110], [$people['owner']['orders'], $people['owner']['net_sales'], $people['owner']['refunds'], $people['owner']['received']]);

        $summary = $this->report('summary');
        $this->assertEquals([$summary['total_orders'], $summary['total_revenue'], $summary['total_collected'], $summary['discounts']],
            [$report['people_total']['orders'], $report['people_total']['net_sales'], $report['people_total']['received'], $report['people_total']['discounts']]);
        $this->assertEquals([['period' => '2027-03-01', 'cash' => 0, 'card' => 330, 'online' => 0, 'total' => 330], ['period' => '2027-03-15', 'cash' => 90, 'card' => 0, 'online' => 0, 'total' => 90]], $report['received']);
        $this->assertEquals($summary['total_collected'], $report['received_total']['total']);

        $this->assertCount(1, $report['shifts']);
        $this->assertEquals(['cashier', -7, 'Short'], [$report['shifts'][0]['name'], $report['shifts'][0]['difference'], $report['shifts'][0]['notes']]);
        $this->assertEquals([-7, 0], [$report['shifts_total']['difference'], $report['open_drawers']]);
        $this->assertSame([], $this->report('cashiers', 'from=2027-02-01&to=2027-02-28')['shifts']);
    }

    public function test_a_discount_belongs_to_the_person_who_gave_it(): void
    {
        Carbon::setTestNow('2027-03-10 10:00');
        $id = $this->placeOrder($this->shop)->assertCreated()->json('data.id'); // taken by the cashier; tax is on the price before the discount
        $this->serveOrder($this->shop, $id);
        $this->pay($this->shop, $id, ['discount_amount' => 20, 'discount_reason' => 'Regular'], 'owner')->assertOk();

        $people = array_column($this->report('cashiers')['people'], null, 'name');
        $this->assertEquals([1, 80, 0, 0], [$people['cashier']['orders'], $people['cashier']['net_sales'], $people['cashier']['discounts'], $people['cashier']['received']]);
        $this->assertEquals([0, 0, 20, 90], [$people['owner']['orders'], $people['owner']['net_sales'], $people['owner']['discounts'], $people['owner']['received']]);
    }

    public function test_stock_runs_from_opening_to_closing_and_names_the_waste(): void
    {
        $this->march();
        $stock = $this->report('stock');

        // 100 - 2 sold - 1 wasted in February = 97. March: 5 sold, 5 wasted, 2 missing. April is not in it.
        $this->assertCount(1, $stock['items']);
        $this->assertEquals([97, 0, -5, -5, -2, 0, 85], array_map(fn ($key) => $stock['items'][0][$key], ['opening', 'bought', 'used', 'wasted', 'count_difference', 'other', 'closing']));
        $this->assertEquals(['bought_value' => 0, 'used_value' => -25, 'wasted_value' => -25, 'count_difference_value' => -10], $stock['total']);
        $this->assertEquals([['Bun', 'spoiled', 4, 20], ['Bun', 'cancelled_order', 1, 5]], array_map(fn ($row) => [$row['name'], $row['reason'], $row['quantity'], $row['value']], $stock['waste']));
        $this->assertEquals($this->report('summary')['waste'], $stock['waste_total']);

        $april = $this->report('stock', 'from=2027-04-01&to=2027-04-30')['items'][0];
        $this->assertEquals([85, -1, -1, 10, 93], [$april['opening'], $april['used'], $april['wasted'], $april['other'], $april['closing']]);
    }

    public function test_the_order_list_downloads_more_orders_than_fit_in_one_group(): void
    {
        $this->shop['bun']->update(['current_stock' => 2000]);
        $first = Order::find($this->placeOrder($this->shop)->json('data.id'));
        foreach (range(1, 600) as $n) {
            $first->replicate()->fill(['order_number' => 5000 + $n])->save();
        }
        $rows = $this->boss('GET', 'reports/export?days=1')->assertOk()->json('rows');

        $this->assertCount(601, array_unique(array_column($rows, 'order_number')));
        $this->assertSame([5600, '1x Burger'], [$rows[0]['order_number'], $rows[600]['items']]);
        $this->boss('GET', 'reports/export?from=x&to=y')->assertUnprocessable();
    }
}

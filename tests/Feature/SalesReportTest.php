<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class SalesReportTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    public function test_every_total_in_the_report_and_dashboard_agrees(): void
    {
        config(['app.business_timezone' => 'Asia/Karachi']);
        $shop = $this->makeRestaurant();
        $owner = $shop['users']['owner'];
        $this->as($owner, 'PUT', 'restaurants/me', ['tax_rate_percent' => 10])->assertOk();

        // Yesterday: one sale of 200 + 20 tax.
        Carbon::setTestNow('2026-12-15 10:00');
        $old = $this->placeOrder($shop, quantity: 2)->json('data.id');
        $this->completeOrder($shop, $old);

        // Today: a sale of 100 less 10 discount, half of yesterday's sale refunded,
        // a deposit on an open order, a cancelled order and an unpaid one.
        Carbon::setTestNow('2026-12-16 10:00');
        $id = $this->placeOrder($shop)->json('data.id');
        $this->serveOrder($shop, $id);
        $this->pay($shop, $id, ['method' => 'card', 'discount_amount' => 10, 'discount_reason' => 'Regular'])->assertOk(); // 100
        $this->refund($shop, $old, 110)->assertOk(); // 100 + 10 tax
        $this->pay($shop, $this->placeOrder($shop)->json('data.id'), ['amount' => 25])->assertOk();
        $this->as($owner, 'PATCH', 'orders/'.$this->placeOrder($shop)->json('data.id').'/cancel')->assertOk();
        $this->placeOrder($shop)->assertCreated();

        $report = fn ($query) => $this->as($owner, 'GET', "reports/summary?$query")->assertOk()->json('summary');
        $summary = $report('days=2');

        $expected = [
            'total_orders' => 2, 'gross_sales' => 300, 'discounts' => 10, 'refunds' => 100, 'total_revenue' => 190,
            'tax' => 20, 'average_order' => 95, 'total_collected' => 235, // 220 + 100 - 110 + 25
        ];
        foreach ($expected as $key => $value) {
            $this->assertEquals($value, $summary[$key], $key);
        }
        $this->assertEquals([200, -10], array_column($summary['revenue_trend'], 'revenue'));
        $this->assertEquals(190, array_sum(array_column($summary['revenue_trend'], 'revenue')));
        $this->assertEquals(190, array_sum(array_column($summary['order_type_breakdown'], 'revenue')));
        $this->assertEquals(300, array_sum(array_column($summary['best_sellers'], 'revenue')));
        foreach (['revenue_trend' => 'order_count', 'peak_hours' => 'order_count', 'order_type_breakdown' => 'count'] as $list => $count) {
            $this->assertEquals(2, array_sum(array_column($summary[$list], $count)), $list);
        }

        // The same days chosen by date, then one day alone.
        $this->assertEquals($summary, $report('from=2026-12-15&to=2026-12-16'));
        $this->assertEquals(200, $report('from=2026-12-15&to=2026-12-15')['total_revenue']);

        $today = $this->as($owner, 'GET', 'reports/today')->assertOk()->json('data.today');
        $this->assertEquals([-10, 1], [$today['total_revenue'], $today['total_orders']]);

        $rows = collect($this->as($owner, 'GET', 'reports/export?days=2')->assertOk()->json('rows'));
        $this->assertEquals([5, 300, 110], [$rows->count(), $rows->where('closed_date', '!=', '')->sum('subtotal'), $rows->sum('refunded')]);
    }

    public function test_the_dashboard_warns_the_owner_about_low_stock(): void
    {
        $shop = $this->makeRestaurant();
        $low = fn ($role) => array_column($this->as($shop['users'][$role], 'GET', 'dashboard/stats')->json('stats.low_stock_items'), 'name');

        $this->assertSame([], $low('owner'));
        $this->as($shop['users']['owner'], 'PUT', "inventory/items/{$shop['bun']->id}", ['low_stock_threshold' => 10])->assertOk();
        $this->assertSame(['Bun'], $low('owner'));
        $this->assertSame([], $low('cashier'));
    }

    public function test_a_report_period_is_checked(): void
    {
        $owner = $this->makeRestaurant()['users']['owner'];

        foreach (['from=2026-12-02&to=2026-12-01', 'from=2026-12-01', 'from=x&to=y', 'from=2020-01-01&to=2026-12-01'] as $query) {
            $this->as($owner, 'GET', "reports/summary?$query")->assertUnprocessable();
        }
    }
}

<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class DeliveryTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->makeRestaurant();
        $this->as($this->shop['users']['owner'], 'PUT', 'restaurants/me', ['tax_rate_percent' => 10])->assertOk();
    }

    public function test_the_fee_is_on_the_bill_without_tax(): void
    {
        $order = $this->deliver(['delivery_fee' => 50.5])->assertCreated()->json('data');
        $this->assertEquals([200, 20, 50.5, 270.5], [$order['subtotal_amount'], $order['tax_amount'], $order['delivery_fee'], $order['total_amount']]);
        $this->assertSame(['delivery', '12 Canal Road', null], [$order['order_type'], $order['delivery_address'], $order['rider_name']]);
        $this->assertEquals(220, $this->deliver()->json('data.total_amount')); // free delivery

        $this->deliver(['delivery_address' => ''])->assertUnprocessable()->assertJsonPath('message', 'Enter the address for the delivery.');
        foreach ([-1, 1.234, 'x', 100000] as $fee) {
            $this->deliver(['delivery_fee' => $fee])->assertUnprocessable();
        }
        // Only a delivery has a fee.
        $takeaway = $this->placeOrder($this->shop, ['delivery_fee' => 50, 'delivery_address' => 'x'])->json('data');
        $this->assertEquals([110, 0, null], [$takeaway['total_amount'], $takeaway['delivery_fee'], $takeaway['delivery_address']]);
    }

    public function test_a_discount_and_an_edit_leave_the_fee_alone(): void
    {
        $id = $this->deliver(['delivery_fee' => 50])->json('data.id');
        $line = [['menu_item_id' => $this->shop['burger']->id, 'quantity' => 1]];
        $this->as($this->shop['users']['waiter'], 'PUT', "orders/$id/items", ['items' => $line])->assertOk()->assertJsonPath('data.total_amount', 160);

        // 110 is the most that can be taken off; the fee is still due.
        $give = fn ($discount) => $this->pay($this->shop, $id, ['discount_amount' => $discount, 'discount_reason' => 'Late'], 'owner');
        $give(110.01)->assertStatus(400);
        $give(110)->assertOk()->assertJsonPath('data.total_amount', 50)->assertJsonPath('data.paid_amount', 50);
    }

    public function test_rider_and_address_change_until_the_end_and_the_fee_until_payment(): void
    {
        $id = $this->deliver(['delivery_fee' => 50])->json('data.id');
        $set = fn ($data, $order = null) => $this->as($this->shop['users']['waiter'], 'PATCH', 'orders/'.($order ?? $id).'/delivery', ['delivery_address' => '9 Mall Road', 'delivery_fee' => 50, ...$data]);

        $set(['rider_name' => 'Bilal'])->assertOk()->assertJsonPath('data.rider_name', 'Bilal')->assertJsonPath('data.delivery_address', '9 Mall Road');
        $this->assertSame(0, AuditLog::where('action', 'delivery_fee_changed')->count());
        $set(['delivery_fee' => 80, 'rider_name' => 'Bilal'])->assertOk()->assertJsonPath('data.total_amount', 300);
        $log = AuditLog::where('action', 'delivery_fee_changed')->sole();
        $this->assertEquals([50, 80, 270, 300], [$log->before['delivery_fee'], $log->after['delivery_fee'], $log->before['total_amount'], $log->after['total_amount']]);

        $this->pay($this->shop, $id)->assertOk();
        $set(['delivery_fee' => 0])->assertStatus(400);
        $set(['delivery_fee' => 80, 'rider_name' => 'Asad'])->assertOk()->assertJsonPath('data.rider_name', 'Asad')->assertJsonPath('data.payment_status', 'paid');
        $set(['delivery_address' => ''])->assertUnprocessable();
        $this->serveOrder($this->shop, $id);
        $set(['delivery_fee' => 80, 'rider_name' => 'Late'])->assertStatus(400);
        $this->assertSame('Asad', Order::find($id)->rider_name);

        $set([], $this->placeOrder($this->shop)->json('data.id'))->assertStatus(400);
    }

    public function test_a_split_bill_keeps_the_fee_on_the_first_bill(): void
    {
        $order = $this->deliver(['delivery_fee' => 50])->json('data');
        $this->as($this->shop['users']['waiter'], 'PATCH', "orders/{$order['id']}/delivery", ['delivery_address' => 'A', 'delivery_fee' => 50, 'rider_name' => 'Bilal'])->assertOk();
        $this->serveOrder($this->shop, $order['id']);
        $bill = $this->as($this->shop['users']['cashier'], 'POST', "orders/{$order['id']}/split", ['idempotency_key' => 's', 'items' => [['id' => $order['items'][0]['id'], 'quantity' => 1]]])->assertCreated()->json('data');
        $this->assertEquals([110, 0, 'Bilal'], [$bill['total_amount'], $bill['delivery_fee'], $bill['rider_name']]);
        $first = Order::find($order['id']);
        $this->assertEquals([160, 50], [$first->total_amount, $first->delivery_fee]);

        $this->pay($this->shop, $bill['id'])->assertOk();
        $this->pay($this->shop, $order['id'])->assertOk();
        $this->assertEquals([['name' => 'Bilal', 'deliveries' => 1, 'fees' => 50, 'total' => 270]], $this->report('cashiers')['riders']);
    }

    public function test_every_report_counts_the_fee_once_and_they_agree(): void
    {
        $this->completeOrder($this->shop, $this->placeOrder($this->shop)->json('data.id')); // 100 + 10
        $id = $this->deliver(['delivery_fee' => 50])->json('data.id'); // 200 + 20 + 50
        $this->completeOrder($this->shop, $id);
        $this->deliver(['delivery_fee' => 70]); // still open

        $summary = $this->report('summary');
        $this->assertEquals([300, 50, 350, 30, 380], [$summary['gross_sales'], $summary['delivery_fees'], $summary['total_revenue'], $summary['tax'], $summary['total_collected']]);
        $types = array_column($summary['order_type_breakdown'], null, 'order_type');
        $this->assertEquals([1, 250, 100], [$types['delivery']['count'], $types['delivery']['revenue'], $types['takeaway']['revenue']]);
        $this->assertEquals(350, array_sum(array_column($summary['revenue_trend'], 'revenue')));
        $this->assertEquals(300, array_sum(array_column($summary['dishes'], 'revenue')));
        $tax = $this->report('tax');
        $this->assertEquals([350, 350, 50], [$tax['by_rate'][0]['net_sales'], $tax['total']['net_sales'], $tax['delivery_fees']]);
        $staff = $this->report('cashiers');
        $this->assertEquals([350, 1], [$staff['people_total']['net_sales'], $staff['riders_total']['deliveries']]);
        $this->assertSame('Not recorded', $staff['riders'][0]['name']);

        // Everything back: the fee goes with it and nothing is left.
        $this->refund($this->shop, $id, 100)->assertOk();
        $this->refund($this->shop, $id, 170)->assertOk();
        $after = $this->report('summary');
        $this->assertEquals([100, 10], [$after['total_revenue'], $after['tax']]);
    }

    public function test_a_held_delivery_comes_back_and_only_order_takers_see_the_address(): void
    {
        $items = [['menu_item_id' => $this->shop['burger']->id, 'quantity' => 1]];
        $hold = fn ($key, $data) => $this->as($this->shop['users']['cashier'], 'POST', 'held-orders', ['idempotency_key' => $key, 'items' => $items, ...$data])->assertCreated()->json('data');
        $held = $hold('a', ['delivery_fee' => 0, 'delivery_address' => '12 Canal Road']);
        $this->assertSame(['12 Canal Road', 0], [$held['delivery_address'], $held['delivery_fee']]);
        $this->assertNull($hold('b', [])['delivery_fee']);

        $id = $this->deliver()->json('data.id');
        $this->assertNull($this->as($this->shop['users']['kitchen'], 'GET', "orders/$id")->json('data.delivery_address'));
        $this->assertSame([$id], array_column($this->as($this->shop['users']['kitchen'], 'GET', 'orders?order_type=delivery')->json('data'), 'id'));
    }

    public function test_deleting_a_customer_removes_the_address(): void
    {
        $order = $this->deliver(['customer_name' => 'Sana', 'customer_phone' => '0300 1234567'])->json('data');
        $this->as($this->shop['users']['cashier'], 'POST', 'held-orders', ['idempotency_key' => 'h', 'customer_phone' => '03001234567', 'delivery_fee' => 0, 'delivery_address' => 'Here', 'items' => [['menu_item_id' => $this->shop['burger']->id, 'quantity' => 1]]])->assertCreated();
        $this->as($this->shop['users']['owner'], 'DELETE', "customers/{$order['customer']['id']}")->assertOk();
        $this->assertNull(Order::find($order['id'])->delivery_address);
        $this->assertNull(DB::table('held_orders')->value('delivery_address'));
    }

    private function deliver(array $data = [])
    {
        return $this->placeOrder($this->shop, ['order_type' => 'delivery', 'delivery_address' => '12 Canal Road', ...$data], 2);
    }

    private function report(string $name): array
    {
        $json = $this->as($this->shop['users']['owner'], 'GET', "reports/$name?days=1")->assertOk()->json();

        return $json['summary'] ?? $json['data'] ?? $json;
    }
}

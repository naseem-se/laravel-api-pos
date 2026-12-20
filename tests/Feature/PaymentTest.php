<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private function taxed(int $percent = 5): array
    {
        $shop = $this->makeRestaurant();
        $this->as($shop['users']['owner'], 'PUT', 'restaurants/me', ['tax_rate_percent' => $percent])->assertOk();

        return $shop;
    }

    public function test_an_order_can_be_paid_first_and_closes_when_served(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');

        $this->pay($shop, $id, ['tendered' => 500])->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.payments.0.tendered', 500);
        $this->assertNull(Order::find($id)->closed_at);

        $this->serveOrder($shop, $id, 'kitchen');
        $order = Order::find($id);
        $this->assertSame('completed', $order->status);
        $this->assertNotNull($order->closed_at);
    }

    public function test_a_served_order_closes_when_it_is_paid_and_frees_the_table(): void
    {
        $shop = $this->makeRestaurant();
        $table = DiningTable::create(['branch_id' => $shop['branch']->id, 'table_number' => '1', 'capacity' => 2]);
        $id = $this->placeOrder($shop, ['order_type' => 'dine-in', 'table_id' => $table->id])->json('data.id');
        $this->serveOrder($shop, $id);

        $this->as($shop['users']['cashier'], 'PATCH', "orders/$id/status", ['status' => 'completed'])->assertStatus(400);
        $this->assertSame('occupied', DiningTable::find($table->id)->status);

        $this->pay($shop, $id)->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame('available', DiningTable::find($table->id)->status);
    }

    public function test_a_bill_can_be_split_and_never_overpaid(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');

        $this->pay($shop, $id, ['method' => 'card', 'amount' => 33.33])->assertOk()
            ->assertJsonPath('data.payment_status', 'part_paid')->assertJsonPath('data.balance_due', 66.67);
        $this->pay($shop, $id, ['amount' => 66.68])->assertStatus(400);
        $this->pay($shop, $id, ['amount' => 50, 'tendered' => 40])->assertStatus(400);
        $this->pay($shop, $id, ['amount' => 1.234])->assertUnprocessable();
        $this->pay($shop, $id, ['method' => 'cheque'])->assertUnprocessable();
        $this->pay($shop, $id)->assertOk()
            ->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.payment_methods', 'Card + Cash');
        $this->pay($shop, $id)->assertStatus(400);

        $this->assertEquals(100, Payment::where('order_id', $id)->sum('amount'));
    }

    public function test_sending_the_same_payment_or_refund_twice_counts_once(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');

        foreach ([1, 2] as $_) {
            $this->pay($shop, $id, ['amount' => 40, 'idempotency_key' => 'tap'])->assertOk()->assertJsonPath('data.paid_amount', 40);
        }
        $this->pay($shop, $id);
        $this->serveOrder($shop, $id);
        foreach ([1, 2] as $_) {
            $this->refund($shop, $id, 30, ['idempotency_key' => 'back'])->assertOk()->assertJsonPath('data.paid_amount', 70);
        }
    }

    public function test_a_paid_order_must_be_refunded_before_it_is_edited_or_cancelled(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');
        $edit = fn () => $this->as($shop['users']['cashier'], 'PUT', "orders/$id/items", ['items' => [['menu_item_id' => $shop['burger']->id, 'quantity' => 2]]]);
        $cancel = fn () => $this->as($shop['users']['owner'], 'PATCH', "orders/$id/cancel");

        $this->pay($shop, $id, ['amount' => 60])->assertOk();
        $edit()->assertStatus(400);
        $cancel()->assertStatus(400);

        $this->refund($shop, $id, 20)->assertStatus(400); // an open order is refunded in full
        $this->refund($shop, $id, 60)->assertOk()->assertJsonPath('data.payment_status', 'unpaid');
        $edit()->assertOk()->assertJsonPath('data.balance_due', 200);
        $cancel()->assertOk()->assertJsonPath('data.payment_status', 'refunded');
        $this->pay($shop, $id)->assertStatus(400);
        $this->assertEquals(10, $this->stock($shop));
    }

    public function test_only_the_owner_refunds_and_never_more_than_was_paid(): void
    {
        $shop = $this->taxed();
        $id = $this->placeOrder($shop)->json('data.id'); // 100 + 5 tax
        $this->completeOrder($shop, $id);

        foreach (['cashier', 'kitchen'] as $role) {
            $this->refund($shop, $id, 10, role: $role)->assertForbidden();
        }
        $this->refund($shop, $id, 10, ['reason' => ''])->assertUnprocessable();
        $this->refund($shop, $id, 105.01)->assertStatus(400);

        foreach ([33.33, 33.33] as $amount) {
            $this->refund($shop, $id, $amount)->assertOk()->assertJsonPath('data.payment_status', 'part_refunded');
        }
        $this->refund($shop, $id, 38.35)->assertStatus(400);
        $this->refund($shop, $id, 38.34)->assertOk()->assertJsonPath('data.payment_status', 'refunded')->assertJsonPath('data.balance_due', 0);
        $this->pay($shop, $id)->assertStatus(400);

        // The parts add back to exactly the sale and its tax.
        $refunds = Payment::where('order_id', $id)->where('amount', '<', 0);
        $this->assertEquals([100, 5], [round((clone $refunds)->sum('refunded_sales'), 2), round($refunds->sum('refunded_tax'), 2)]);
        $this->assertSame(3, AuditLog::where('action', 'order_refunded')->count());
    }

    public function test_a_free_order_closes_without_a_payment(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');
        $this->serveOrder($shop, $id);

        $this->pay($shop, $id, ['discount_amount' => 100, 'discount_reason' => 'Complaint'], 'owner')->assertOk()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.payment_status', 'paid');
        $this->assertSame(0, Payment::count());
    }

    public function test_a_discount_is_fixed_after_the_first_payment_and_cleared_by_an_edit(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');
        $discount = fn ($amount) => ['discount_amount' => $amount, 'discount_reason' => 'Regular', 'amount' => 50];

        $this->pay($shop, $id, $discount(10))->assertOk()->assertJsonPath('data.balance_due', 40);
        $this->pay($shop, $id, $discount(5))->assertStatus(400);
        $this->refund($shop, $id, 50)->assertOk();
        $this->as($shop['users']['cashier'], 'PUT', "orders/$id/items", ['items' => [['menu_item_id' => $shop['burger']->id, 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('data.discount_amount', 0)->assertJsonPath('data.total_amount', 100);
    }

    public function test_a_payment_row_cannot_be_changed(): void
    {
        $shop = $this->makeRestaurant();
        $this->pay($shop, $this->placeOrder($shop)->json('data.id'));

        $this->expectException(LogicException::class);
        Payment::first()->update(['amount' => 1]);
    }

    public function test_the_kitchen_cannot_take_payments(): void
    {
        $shop = $this->makeRestaurant();
        $this->pay($shop, $this->placeOrder($shop)->json('data.id'), role: 'kitchen')->assertForbidden();
    }
}

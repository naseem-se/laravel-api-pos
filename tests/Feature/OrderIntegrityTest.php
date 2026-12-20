<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Services\OrderService;
use App\Services\PurchasingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class OrderIntegrityTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    public function test_sending_the_same_order_twice_creates_it_once(): void
    {
        $shop = $this->makeRestaurant();

        $first = $this->placeOrder($shop, ['idempotency_key' => 'tap-1'])->assertCreated();
        $second = $this->placeOrder($shop, ['idempotency_key' => 'tap-1'])->assertOk();
        $this->placeOrder($shop, ['idempotency_key' => 'tap-2'])->assertCreated();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(2, Order::count());
        $this->assertEquals(8, $this->stock($shop));
    }

    // Both requests loaded the order before either saved it.
    public function test_two_cancels_return_the_stock_once(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop, quantity: 2)->json('data.id');
        $this->assertEquals(8, $this->stock($shop));

        [$first, $second] = [Order::find($id), Order::find($id)];
        $orders = app(OrderService::class);
        $orders->cancel($first, $shop['users']['owner']);

        try {
            $orders->cancel($second, $shop['users']['owner']);
            $this->fail('The second cancel was accepted.');
        } catch (ApiException $e) {
            $this->assertStringContainsString('cancelled', $e->getMessage());
        }
        $this->assertEquals(10, $this->stock($shop));
        $this->assertSame(1, AuditLog::where('action', 'order_cancelled')->count());
    }

    public function test_an_order_cannot_be_edited_from_a_stale_copy(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');
        $stale = Order::find($id);
        app(OrderService::class)->transitionStatus(Order::find($id), 'preparing', $shop['users']['owner']);

        $this->expectException(ApiException::class);
        app(OrderService::class)->updateItems($stale, [['menu_item_id' => $shop['burger']->id, 'quantity' => 5]]);
    }

    public function test_a_received_purchase_cannot_be_cancelled_from_a_stale_copy(): void
    {
        $shop = $this->makeRestaurant();
        $purchase = Purchase::create([
            'supplier_id' => Supplier::create(['name' => 'Baker'])->id, 'purchase_number' => 'P-1',
            'purchase_date' => now()->toDateString(), 'status' => 'draft',
        ]);
        $stale = Purchase::find($purchase->id);
        $purchase->update(['status' => 'received']);

        $this->expectException(ApiException::class);
        app(PurchasingService::class)->cancelDraft($stale);
    }

    public function test_discounts_need_a_reason_and_respect_the_cashier_limit(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');
        $this->serveOrder($shop, $id);
        $pay = fn ($role, $discount, $reason = null) => $this->pay($shop, $id, ['discount_amount' => $discount, 'discount_reason' => $reason], $role);

        $pay('cashier', 5)->assertUnprocessable();
        $pay('cashier', 10.01, 'Regular')->assertForbidden();
        $this->as($shop['users']['owner'], 'PUT', 'restaurants/me', ['cashier_discount_limit_percent' => 20])->assertOk();
        $pay('cashier', 20, 'Regular')->assertOk()->assertJsonPath('data.discount_reason', 'Regular');

        $order = Order::find($id);
        $this->assertEquals([80, $shop['users']['cashier']->id], [$order->total_amount, $order->discounted_by_user_id]);
        $this->assertSame('Regular', AuditLog::firstWhere('action', 'order_discounted')->after['reason']);
        $pay('owner', 0)->assertStatus(400); // already paid
    }

    public function test_the_owner_has_no_discount_limit(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');

        $this->pay($shop, $id, ['discount_amount' => 99, 'discount_reason' => 'Complaint'], 'owner')->assertOk();
    }

    public function test_the_order_list_is_always_paged_and_filters_open_orders(): void
    {
        $shop = $this->makeRestaurant();
        foreach (range(1, 60) as $i) {
            Order::create(['order_number' => "X-$i", 'order_type' => 'takeaway', 'status' => $i <= 55 ? 'completed' : 'pending', 'subtotal_amount' => 1, 'total_amount' => 1]);
        }
        $owner = $shop['users']['owner'];

        $this->assertCount(50, $this->as($owner, 'GET', 'orders')->assertOk()->json('data'));
        $open = $this->as($owner, 'GET', 'orders?status=pending,preparing,ready&sort=oldest')->assertOk();
        $this->assertSame(['X-56', 'X-57', 'X-58', 'X-59', 'X-60'], array_column($open->json('data'), 'order_number'));
    }

    public function test_an_order_with_options_can_be_read_back_and_edited(): void
    {
        $shop = $this->makeRestaurant();
        $owner = $shop['users']['owner'];
        $groups = [['name' => 'Size', 'selection_type' => 'single', 'pricing_mode' => 'additive', 'is_required' => true, 'options' => [
            ['name' => 'Regular', 'price_delta' => 0], ['name' => 'Large', 'price_delta' => 50],
        ]]];
        $save = fn () => $this->as($owner, 'PUT', "menu-items/{$shop['burger']->id}", ['modifier_groups' => $groups])->assertOk();
        $save();
        $group = $shop['burger']->modifierGroups()->with('options')->first();
        $large = $group->options->firstWhere('name', 'Large');

        $order = $this->placeOrder($shop, ['items' => [[
            'menu_item_id' => $shop['burger']->id, 'quantity' => 1, 'notes' => 'No onion',
            'selected_modifiers' => [['group_id' => $group->id, 'option_id' => $large->id]],
        ]]])->assertCreated();

        $save(); // saving the menu again must not break orders already taken
        $line = $order->json('data.items.0');
        $edited = $this->as($owner, 'PUT', 'orders/'.$order->json('data.id').'/items', ['items' => [[
            'menu_item_id' => $shop['burger']->id, 'quantity' => 2, 'notes' => $line['notes'],
            'selected_modifiers' => array_map(fn ($m) => ['group_id' => $m['group_id'], 'option_id' => $m['option_id']], $line['selected_modifiers']),
        ]]])->assertOk();

        $this->assertEquals([300, 'No onion'], [$edited->json('data.subtotal_amount'), $edited->json('data.items.0.notes')]);
        $this->assertNotNull(AuditLog::firstWhere('action', 'order_edited'));
    }
}

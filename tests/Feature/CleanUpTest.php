<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\InventoryTransaction;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class CleanUpTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    public function test_cancelling_before_cooking_returns_stock_and_after_it_records_waste(): void
    {
        $shop = $this->makeRestaurant();
        $owner = $shop['users']['owner'];

        $new = $this->placeOrder($shop, quantity: 2)->json('data.id');
        $this->as($owner, 'PATCH', "orders/$new/cancel")->assertOk();
        $this->assertEquals(10, $this->stock($shop));
        $this->assertSame(0, InventoryTransaction::where('type', 'wastage')->count());

        foreach (['preparing', 'ready'] as $i => $status) {
            $id = $this->placeOrder($shop, quantity: 2)->json('data.id');
            $this->as($owner, 'PATCH', "orders/$id/status", ['status' => 'preparing'])->assertOk();
            if ($status === 'ready') {
                $this->as($owner, 'PATCH', "orders/$id/status", ['status' => 'ready'])->assertOk();
            }
            $this->as($owner, 'PATCH', "orders/$id/status", ['status' => 'cancelled'])->assertOk();
            $this->assertEquals(8 - 2 * $i, $this->stock($shop));
        }

        $waste = InventoryTransaction::where('type', 'wastage')->get();
        $this->assertEquals([-2, -2], $waste->pluck('quantity_change')->map(fn ($q) => (float) $q)->all());
        // Stock still equals its movements: 10 at the start, 6 now.
        $this->assertEquals(-4, InventoryTransaction::sum('quantity_change'));
    }

    public function test_tax_comes_before_or_after_the_discount_as_the_owner_chooses(): void
    {
        $shop = $this->makeRestaurant();
        $set = fn ($data) => $this->as($shop['users']['owner'], 'PUT', 'restaurants/me', $data)->assertOk();
        $sell = function ($discount, $role = 'owner') use ($shop) {
            $id = $this->placeOrder($shop)->json('data.id');

            return $this->pay($shop, $id, ['discount_amount' => $discount, 'discount_reason' => 'Regular', 'method' => 'card'], $role);
        };

        $set(['tax_rate_percent' => 16]);
        $sell(10)->assertOk()->assertJsonPath('data.tax_amount', 16)->assertJsonPath('data.total_amount', 106);
        $sell(116)->assertOk()->assertJsonPath('data.total_amount', 0);

        $set(['tax_after_discount' => true]);
        $id = $sell(10)->assertOk()->assertJsonPath('data.tax_amount', 14.4)->assertJsonPath('data.total_amount', 104.4)->json('data.id');
        $sell(100)->assertOk()->assertJsonPath('data.tax_amount', 0)->assertJsonPath('data.total_amount', 0);
        $sell(100.01)->assertStatus(400);
        $sell(10, 'cashier')->assertOk(); // the 10% limit is of the price before tax
        $sell(10.01, 'cashier')->assertForbidden();

        // The report and a full refund use the tax that was really charged.
        $this->serveOrder($shop, $id);
        $this->refund($shop, $id, 104.4, ['method' => 'card'])->assertOk();
        $this->assertEquals([90, 14.4], [(float) Order::find($id)->payments->last()->refunded_sales, (float) Order::find($id)->payments->last()->refunded_tax]);
    }

    public function test_an_open_order_keeps_the_tax_rate_it_was_placed_with(): void
    {
        $shop = $this->makeRestaurant();
        $set = fn ($data) => $this->as($shop['users']['owner'], 'PUT', 'restaurants/me', $data)->assertOk();
        $set(['tax_rate_percent' => 16, 'tax_after_discount' => true]);
        $id = $this->placeOrder($shop)->json('data.id');
        $old = $this->placeOrder($shop)->json('data.id');
        Order::whereKey($old)->update(['tax_rate_percent' => null]); // from before the rate was kept
        $set(['tax_rate_percent' => 50]);

        foreach ([$id, $old] as $order) {
            $this->pay($shop, $order, ['discount_amount' => 10, 'discount_reason' => 'Regular'])->assertOk()->assertJsonPath('data.total_amount', 104.4);
        }

        // Paid with the wrong discount, refunded, and paid again without one: the full tax is back.
        $this->refund($shop, $id, 104.4)->assertOk();
        $this->pay($shop, $id, ['discount_amount' => 0])->assertOk()->assertJsonPath('data.tax_amount', 16)->assertJsonPath('data.total_amount', 116);
    }

    public function test_changing_a_stock_cost_needs_a_reason_and_shows_in_the_history(): void
    {
        $shop = $this->makeRestaurant();
        $owner = $shop['users']['owner'];
        $uri = "inventory/items/{$shop['bun']->id}";

        $this->as($owner, 'PUT', $uri, ['name' => 'Soft bun', 'cost_per_unit' => 5])->assertOk(); // same cost, no reason needed
        $this->as($owner, 'PUT', $uri, ['name' => 'Bread', 'cost_per_unit' => 1])->assertStatus(400);
        $this->assertSame(['Soft bun', 5.0], [$shop['bun']->fresh()->name, (float) $shop['bun']->fresh()->cost_per_unit]);

        $this->as($owner, 'PUT', $uri, ['cost_per_unit' => 6, 'cost_reason' => 'Supplier invoice was wrong'])->assertOk();

        $entry = InventoryTransaction::where('type', 'cost_change')->sole();
        $this->assertSame([$owner->id, 0.0, 6.0], [$entry->created_by_user_id, (float) $entry->quantity_change, (float) $entry->unit_cost]);
        $this->assertStringContainsString('from 5 to 6. Supplier invoice was wrong', $entry->notes);
        $this->assertEquals(10, $this->stock($shop));
        $this->assertEquals(6, AuditLog::where('subject_type', 'InventoryItem')->latest('id')->first()->after['cost_per_unit']);
    }

    public function test_settings_accept_a_currency_code_only(): void
    {
        $shop = $this->makeRestaurant();
        $save = fn ($currency) => $this->as($shop['users']['owner'], 'PUT', 'restaurants/me', ['currency' => $currency]);

        $save('<b>')->assertUnprocessable();
        $save('KWD')->assertUnprocessable(); // three decimals
        $save('AED')->assertOk()->assertJsonPath('data.settings.currency', 'AED');
        $this->as($shop['users']['waiter'], 'GET', 'auth/me')->assertOk()->assertJsonPath('data.currency', 'AED');
    }
}

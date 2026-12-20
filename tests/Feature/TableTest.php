<?php

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\MenuItem;
use App\Models\MenuItemModifierGroup;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class TableTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->makeRestaurant();
    }

    public function test_a_split_bill_adds_up_to_the_original_to_the_last_cent(): void
    {
        // At 5% the tax of the two halves, each rounded alone, is a cent more than the tax of the whole.
        foreach ([[false, 5, 0], [false, 7.5, 9.99], [true, 16, 33.33], [false, 13, 0]] as [$taxAfterDiscount, $rate, $discount]) {
            $this->boss('PUT', 'restaurants/me', ['tax_rate_percent' => $rate, 'tax_after_discount' => $taxAfterDiscount])->assertOk();
            $soup = MenuItem::firstOrCreate(['name' => 'Soup'], ['menu_category_id' => $this->shop['burger']->menu_category_id, 'price' => 33.35]);
            $id = $this->served($this->table('T'.$rate), [[$this->shop['burger']->id, 1], [$soup->id, 3]]);
            $order = Order::find($id);
            if ($discount) {
                $order->update(['discount_amount' => $discount, 'discount_reason' => 'Regular', 'discounted_by_user_id' => $this->shop['users']['owner']->id, 'total_amount' => round($order->total_amount - $discount, 2)]);
            }
            $original = $this->order($id);

            $bill = $this->split($id, [[$original['items'][1]['id'], 1]])->assertCreated()->json('data');
            $left = $this->order($id);

            foreach (['subtotal_amount', 'tax_amount', 'discount_amount', 'total_amount'] as $key) {
                $this->assertEquals($original[$key], round($bill[$key] + $left[$key], 2), $key);
            }
            foreach ([$bill, $left] as $half) {
                $this->assertEquals($half['total_amount'], round($half['subtotal_amount'] + $half['tax_amount'] - $half['discount_amount'], 2));
                $this->assertEquals($half['subtotal_amount'], round(array_sum(array_column($half['items'], 'subtotal')), 2));
            }
            $this->assertSame([33.35, 1, 2], [$bill['subtotal_amount'], $bill['items'][0]['quantity'], $left['items'][1]['quantity']]);
            $this->assertSame(['id' => $id, 'order_number' => $original['order_number']], $bill['split_from']);
            $this->assertSame($original['created_at'], $bill['created_at']);
        }
    }

    public function test_both_halves_are_paid_alone_and_the_reports_do_not_change(): void
    {
        $table = $this->table('T1');
        $id = $this->served($table, [[$this->shop['burger']->id, 4]]);
        $line = $this->order($id)['items'][0]['id'];
        $bill = $this->split($id, [[$line, 1]], 'same')->json('data.id');
        $this->assertSame($bill, $this->split($id, [[$line, 1]], 'same')->json('data.id'), 'A double tap splits once');
        $this->assertSame(2, Order::count());

        $this->pay($this->shop, $bill)->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame('occupied', $table->fresh()->status);
        $this->pay($this->shop, $id)->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame('available', $table->fresh()->status);

        $summary = $this->boss('GET', 'reports/summary?days=1')->json('summary');
        $this->assertEquals([400, 20, 4], [$summary['total_revenue'], $summary['food_cost']['cost'], $summary['dishes'][0]['quantity_sold']]);
    }

    public function test_choices_go_along_and_a_split_order_stays_out_of_the_kitchen(): void
    {
        $group = MenuItemModifierGroup::create(['menu_item_id' => $this->shop['burger']->id, 'name' => 'Size', 'selection_type' => 'single', 'pricing_mode' => 'additive', 'is_required' => false]);
        $option = $group->options()->create(['name' => 'Large', 'price_delta' => 50]);
        $order = $this->placeOrder($this->shop, ['items' => [['menu_item_id' => $this->shop['burger']->id, 'quantity' => 2, 'notes' => 'No salt', 'selected_modifiers' => [['group_id' => $group->id, 'option_id' => $option->id]]]]])->json('data');
        $this->serveOrder($this->shop, $order['id']);

        $bill = $this->split($order['id'], [[$order['items'][0]['id'], 1]])->assertCreated()->json('data');
        $this->assertEquals([150, 'No salt', 'Large'], [$bill['total_amount'], $bill['items'][0]['notes'], $bill['items'][0]['selected_modifiers'][0]['option_name']]);
        foreach ([$order['id'], $bill['id']] as $id) {
            $this->boss('PATCH', "orders/$id/recall")->assertStatus(400);
        }
    }

    public function test_what_cannot_be_split(): void
    {
        $order = $this->placeOrder($this->shop, quantity: 2)->json('data');
        $line = $order['items'][0]['id'];
        $this->split($order['id'], [[$line, 1]])->assertStatus(400); // the kitchen is not done
        $this->serveOrder($this->shop, $order['id']);

        $this->split($order['id'], [[$line, 2]])->assertStatus(400); // everything
        $this->split($order['id'], [[$line, 3]])->assertStatus(400);
        $this->split($order['id'], [[999, 1]])->assertStatus(400);
        $this->split($order['id'], [[$line, 0]])->assertUnprocessable();
        $this->split($order['id'], [[$line, 1], [$line, 1]])->assertUnprocessable();
        $this->pay($this->shop, $order['id'], ['amount' => 10])->assertOk();
        $this->split($order['id'], [[$line, 1]])->assertStatus(400);
        $this->assertSame(1, Order::count());
    }

    public function test_orders_of_one_table_go_on_one_bill_and_count_once(): void
    {
        $this->boss('PUT', 'restaurants/me', ['tax_rate_percent' => 10])->assertOk();
        $table = $this->table('T1');
        [$a, $b, $c] = array_map(fn ($quantity) => $this->served($table, [[$this->shop['burger']->id, $quantity]]), [1, 2, 3]);
        $elsewhere = $this->served($this->table('T2'), [[$this->shop['burger']->id, 1]]);
        $merge = fn ($ids) => $this->as($this->shop['users']['waiter'], 'POST', "orders/$a/merge", ['order_ids' => $ids]);

        $merge([$elsewhere])->assertStatus(400);
        $merge([$a])->assertUnprocessable();
        Order::find($b)->update(['discount_amount' => 5]);
        $merge([$b, $c])->assertStatus(400);
        $this->assertEquals(110, $this->order($a)['total_amount'], 'Nothing is half done');
        Order::find($b)->update(['discount_amount' => 0]);

        $bill = $merge([$b, $c])->assertOk()->json('data');
        $this->assertEquals([600, 60, 660, 6], [$bill['subtotal_amount'], $bill['tax_amount'], $bill['total_amount'], array_sum(array_column($bill['items'], 'quantity'))]);
        $empty = $this->order($b);
        $this->assertEquals(['cancelled', 0, $a, []], [$empty['status'], $empty['total_amount'], $empty['merged_into']['id'], $empty['items']]);
        $merge([$b])->assertStatus(400);
        $this->assertSame('occupied', $table->fresh()->status);

        $this->pay($this->shop, $a)->assertOk();
        $this->assertSame('available', $table->fresh()->status);
        $summary = $this->boss('GET', 'reports/summary?days=1')->json('summary');
        $this->assertEquals([600, 60, 1, 30], [$summary['total_revenue'], $summary['tax'], $summary['total_orders'], $summary['food_cost']['cost']]);
    }

    public function test_joined_tables_share_their_orders_until_the_last_one_is_paid(): void
    {
        [$one, $two, $three] = [$this->table('T1'), $this->table('T2'), $this->table('T3')];
        $join = fn ($table, $to) => $this->as($this->shop['users']['waiter'], 'PATCH', "tables/{$table->id}/join", ['table_id' => $to?->id]);
        $first = $this->served($two, [[$this->shop['burger']->id, 1]]);

        $join($two, $one)->assertOk()->assertJsonPath('data.joined_to.table_number', 'T1');
        $this->assertSame($one->id, Order::find($first)->table_id);
        $this->assertSame(['occupied', 'occupied'], [$one->fresh()->status, $two->fresh()->status]);

        $second = $this->served($two, [[$this->shop['burger']->id, 1]]); // ordered from the joined table
        $this->assertSame($one->id, Order::find($second)->table_id);
        $join($three, $two)->assertConflict();
        $join($one, $three)->assertConflict();
        $join($one, $one)->assertStatus(400);
        $this->boss('DELETE', "tables/{$two->id}")->assertConflict();
        $this->boss('PATCH', "tables/{$two->id}/status", ['status' => 'available'])->assertConflict();

        $join($three, $one)->assertOk();
        $join($three, null)->assertOk();
        $this->assertSame(['available', null], [$three->fresh()->status, $three->fresh()->joined_to_id]);

        $this->pay($this->shop, $first)->assertOk();
        $this->assertSame($one->id, $two->fresh()->joined_to_id);
        $this->pay($this->shop, $second)->assertOk();
        $this->assertSame(['available', 'available', null], [$one->fresh()->status, $two->fresh()->status, $two->fresh()->joined_to_id]);
    }

    public function test_a_table_can_be_reserved_and_needs_cleaning_only_if_the_owner_wants_it(): void
    {
        $table = $this->table('T1');
        $set = fn ($status, $extra = []) => $this->as($this->shop['users']['waiter'], 'PATCH', "tables/{$table->id}/status", ['status' => $status, ...$extra]);
        $set('reserved', ['reserved_for' => 'Ali, 8 pm'])->assertOk()->assertJsonPath('data.reserved_for', 'Ali, 8 pm');

        $id = $this->served($table, [[$this->shop['burger']->id, 1]]);
        $this->assertSame(['occupied', null], [$table->fresh()->status, $table->fresh()->reserved_for]);
        foreach (['available', 'reserved', 'cleaning'] as $status) {
            $set($status)->assertConflict();
        }
        $this->pay($this->shop, $id)->assertOk();
        $this->assertSame('available', $table->fresh()->status);

        $this->boss('PUT', 'restaurants/me', ['tables_need_cleaning' => true])->assertOk()->assertJsonPath('data.settings.tablesNeedCleaning', true);
        $cancelled = $this->placeOrder($this->shop, ['order_type' => 'dine-in', 'table_id' => $table->id])->json('data.id');
        $this->boss('PATCH', "orders/$cancelled/cancel")->assertOk();
        $this->assertSame('available', $table->fresh()->status);
        $this->pay($this->shop, $this->served($table, [[$this->shop['burger']->id, 1]]))->assertOk();
        $this->assertSame('cleaning', $table->fresh()->status);
        $set('available')->assertOk();
    }

    public function test_every_place_on_the_floor_plan_holds_one_table(): void
    {
        [$one, $two] = [$this->table('T1'), $this->table('T2')];
        $put = fn ($table, $data) => $this->boss('PUT', "tables/{$table->id}", $data);

        $put($one, ['pos_x' => 2, 'pos_y' => 3])->assertOk()->assertJsonPath('data.pos_x', 2);
        $put($two, ['pos_x' => 2, 'pos_y' => 3])->assertConflict();
        $put($two, ['pos_x' => 2])->assertUnprocessable();
        $put($two, ['pos_x' => 12, 'pos_y' => 0])->assertUnprocessable();
        $put($two, ['area' => 'Garden', 'pos_x' => 2, 'pos_y' => 3])->assertOk();
        $put($one, ['capacity' => 6])->assertOk()->assertJsonPath('data.pos_x', 2);
        $put($two, ['area' => null])->assertOk()->assertJsonPath('data.pos_x', null); // T1 is there
        $put($one, ['pos_x' => null, 'pos_y' => null])->assertOk()->assertJsonPath('data.pos_x', null);
    }

    private function table(string $number): DiningTable
    {
        return DiningTable::create(['branch_id' => $this->shop['branch']->id, 'table_number' => $number, 'capacity' => 4])->refresh();
    }

    private function boss(string $method, string $uri, array $data = [])
    {
        return $this->as($this->shop['users']['owner'], $method, $uri, $data);
    }

    private function order(int $id): array
    {
        return $this->boss('GET', "orders/$id")->assertOk()->json('data');
    }

    private function served(DiningTable $table, array $lines): int
    {
        $id = $this->placeOrder($this->shop, [
            'order_type' => 'dine-in', 'table_id' => $table->id,
            'items' => array_map(fn ($line) => ['menu_item_id' => $line[0], 'quantity' => $line[1]], $lines),
        ])->assertCreated()->json('data.id');
        $this->serveOrder($this->shop, $id);

        return $id;
    }

    private function split(int $id, array $lines, ?string $key = null)
    {
        return $this->as($this->shop['users']['waiter'], 'POST', "orders/$id/split", [
            'items' => array_map(fn ($line) => ['id' => $line[0], 'quantity' => $line[1]], $lines),
            'idempotency_key' => $key ?? uniqid(),
        ]);
    }
}

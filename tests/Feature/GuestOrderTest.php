<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\MenuItem;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class GuestOrderTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    private DiningTable $table;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->makeRestaurant();
        $this->table = DiningTable::create(['table_number' => 'T1', 'branch_id' => $this->shop['branch']->id]);
        $this->as($this->shop['users']['owner'], 'PUT', 'restaurants/me', ['tax_rate_percent' => 10, 'guest_ordering' => true])->assertOk();
    }

    public function test_an_order_waits_for_staff_before_it_counts_anywhere(): void
    {
        $this->send('a', ['customer_name' => 'Sana', 'notes' => 'No ice'], 2)->assertCreated()->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.total_amount', 220);
        $this->assertSame([0, 10.0, 'available'], [Order::count(), $this->stock($this->shop), $this->table->fresh()->status]);

        $waiting = $this->staff('GET', 'guest-orders')->assertOk()->json('data');
        $this->assertEquals(['T1', 'Sana', 'No ice', 220], [$waiting[0]['table_number'], $waiting[0]['customer_name'], $waiting[0]['notes'], $waiting[0]['total_amount']]);
        $this->assertSame([['Burger', 2]], array_map(fn ($line) => [$line['name'], $line['quantity']], $waiting[0]['lines']));

        $order = $this->staff('POST', "guest-orders/{$waiting[0]['id']}/accept")->assertCreated()->json('data');
        $this->assertEquals(['dine-in', 220, 'Sana', 'No ice', 'pending'], [$order['order_type'], $order['total_amount'], $order['customer_name'], $order['notes'], $order['status']]);
        $this->assertSame([1, 8.0, 'occupied'], [Order::count(), $this->stock($this->shop), $this->table->fresh()->status]);
        $this->assertSame([], $this->staff('GET', 'guest-orders')->json('data'));
        $sent = $this->look(['a'])->json('data.0');
        $this->assertSame(['accepted', $order['order_number'], 'pending'], [$sent['status'], $sent['order_number'], $sent['order_status']]);
    }

    public function test_it_is_decided_once(): void
    {
        $this->send('a');
        $this->send('b');
        [$first, $second] = GuestOrder::pluck('id')->all();

        $this->staff('POST', "guest-orders/$first/accept")->assertCreated();
        $this->staff('POST', "guest-orders/$first/accept")->assertConflict()->assertJsonPath('message', 'This guest order was already accepted by waiter.');
        $this->staff('POST', "guest-orders/$first/decline")->assertConflict();
        $this->assertSame(1, Order::count());

        $this->staff('POST', "guest-orders/$second/decline", ['reason' => 'Kitchen is closed'])->assertOk();
        $this->staff('POST', "guest-orders/$second/accept")->assertConflict();
        $sent = $this->look(['b'])->json('data.0');
        $this->assertSame(['declined', 'Kitchen is closed'], [$sent['status'], $sent['decline_reason']]);
        $this->assertSame([1, $this->shop['users']['waiter']->id], [Order::count(), GuestOrder::find($second)->handled_by_user_id]);
    }

    public function test_an_old_code_stops_working_when_it_is_renewed(): void
    {
        $this->send('a')->assertCreated();
        $old = $this->table->qr_token;
        $this->as($this->shop['users']['waiter'], 'POST', "tables/{$this->table->id}/new-code")->assertForbidden();
        $new = $this->as($this->shop['users']['manager'], 'POST', "tables/{$this->table->id}/new-code")->assertOk()->json('data.qr_token');

        $this->assertNotSame($old, $new);
        foreach ([['GET', ''], ['GET', '/orders?keys[]='.$this->key('a')], ['POST', '/orders']] as [$method, $path]) {
            $this->guest($method, $old.$path, $this->body('b'))->assertNotFound()->assertJsonPath('message', 'This code no longer works. Ask our staff for the new one.');
        }
        $this->assertSame(1, GuestOrder::count());
        $this->guest('GET', $new)->assertOk()->assertJsonPath('data.table_number', 'T1');
        $log = json_encode(AuditLog::where('action', 'table_code_renewed')->sole());
        $this->assertStringNotContainsString($new, $log);
        $this->assertStringNotContainsString($old, $log);
    }

    public function test_nothing_can_be_ordered_while_it_is_switched_off(): void
    {
        $this->send('a')->assertCreated();
        $this->as($this->shop['users']['owner'], 'PUT', 'restaurants/me', ['guest_ordering' => false])->assertOk();
        $this->guest('GET', $this->table->qr_token)->assertForbidden();
        $this->send('b')->assertForbidden();
        $this->look(['a'])->assertOk()->assertJsonCount(1, 'data'); // those already sent are still answered
    }

    public function test_the_menu_shows_only_what_can_be_ordered_and_no_figures_of_the_business(): void
    {
        $setAvailable = fn (bool $is) => $this->as($this->shop['users']['owner'], 'PATCH', "menu-items/{$this->shop['burger']->id}/availability", ['is_available' => $is])->assertOk();
        $setAvailable(false);
        $this->assertSame([], $this->guest('GET', $this->table->qr_token)->json('data.items'));
        $this->send('a')->assertStatus(400);
        $combo = $this->as($this->shop['users']['owner'], 'POST', 'menu-items', [
            'name' => 'Deal', 'price' => 90, 'menu_category_id' => $this->shop['burger']->menu_category_id,
            'combo_items' => [['menu_item_id' => $this->shop['burger']->id, 'quantity' => 2]],
        ])->assertCreated()->json('data.id');
        $this->assertSame([], $this->guest('GET', $this->table->qr_token)->json('data.items')); // its burger is off
        MenuItem::findOrFail($combo)->delete();
        $setAvailable(true);
        $this->shop['burger']->update(['serve_days' => [now()->addDays(3)->isoWeekday()]]);
        $this->assertSame([], $this->guest('GET', $this->table->qr_token)->json('data.items'));
        $this->shop['burger']->update(['serve_days' => null]);

        $menu = $this->guest('GET', $this->table->qr_token)->assertOk();
        $this->assertSame(['Burger'], array_column($menu->json('data.items'), 'name'));
        $this->assertSame(['restaurant', 'table_number', 'categories', 'items'], array_keys($menu->json('data')));
        $this->assertDoesNotMatchRegularExpression('/cost|stock|email|qr_token|recipe/', $menu->content());
    }

    public function test_a_sold_out_dish_is_refused_again_when_staff_accept(): void
    {
        $this->send('a');
        $this->shop['burger']->update(['is_available' => false]);
        $id = GuestOrder::value('id');
        $this->staff('POST', "guest-orders/$id/accept")->assertStatus(400)->assertJsonPath('message', "'Burger' is currently unavailable");
        $this->assertSame([0, 'waiting'], [Order::count(), GuestOrder::find($id)->status]);
    }

    public function test_the_same_order_twice_and_too_many_are_stopped(): void
    {
        $this->send('a')->assertCreated();
        $this->send('a')->assertOk();
        foreach (['b', 'c', 'd', 'e'] as $key) {
            $this->send($key)->assertCreated();
        }
        $this->send('f')->assertConflict();
        $this->assertSame(5, GuestOrder::count());
        $this->assertCount(2, $this->look(['a', 'c', 'zz'])->json('data')); // only the keys asked for

        $this->travel(2)->minutes();
        $bad = [['items' => []], ['idempotency_key' => 'short'], ['customer_name' => str_repeat('x', 61)],
            ['items' => [['menu_item_id' => $this->shop['burger']->id, 'quantity' => 21]]], ['items' => [['menu_item_id' => 999, 'quantity' => 1]]]];
        foreach ($bad as $data) {
            $this->send('g', $data)->assertUnprocessable();
        }
        foreach (range(1, 5) as $try) {
            $this->send('g')->assertConflict();
        }
        $this->send('g')->assertTooManyRequests();
    }

    public function test_a_guest_cannot_choose_table_price_or_status(): void
    {
        $other = DiningTable::create(['table_number' => 'T2', 'branch_id' => $this->shop['branch']->id]);
        $this->send('a', ['table_id' => $other->id, 'status' => 'accepted', 'total_amount' => 1, 'lines' => [], 'order_id' => 1])->assertCreated();
        $sent = GuestOrder::sole();
        $this->assertEquals([$this->table->id, 'waiting', 110, null], [$sent->table_id, $sent->status, $sent->total_amount, $sent->order_id]);
        $this->assertSame([], $this->guest('GET', $other->qr_token.'/orders?keys[]='.$this->key('a'))->assertOk()->json('data'));
    }

    public function test_codes_are_shown_to_managers_only(): void
    {
        $code = fn ($role) => $this->as($this->shop['users'][$role], 'GET', 'tables')->json('data.0.qr_token');
        $this->assertSame([$this->table->qr_token, null, null], [$code('manager'), $code('waiter'), $code('kitchen')]);
    }

    public function test_a_joined_table_and_a_joined_bill(): void
    {
        $main = DiningTable::create(['table_number' => 'T2', 'branch_id' => $this->shop['branch']->id]);
        $this->staff('PATCH', "tables/{$this->table->id}/join", ['table_id' => $main->id])->assertOk();
        $this->send('a');
        $this->send('b');
        $orders = GuestOrder::pluck('id')->map(fn ($id) => $this->staff('POST', "guest-orders/$id/accept")->assertCreated()->json('data'));
        $this->assertSame($main->id, Order::first()->table_id);

        foreach ($orders as $order) {
            $this->serveOrder($this->shop, $order['id']);
        }
        $this->staff('POST', "orders/{$orders[0]['id']}/merge", ['order_ids' => [$orders[1]['id']]])->assertOk();
        $sent = $this->look(['b'])->json('data.0');
        $this->assertSame([$orders[0]['order_number'], 'served'], [$sent['order_number'], $sent['order_status']]);
    }

    public function test_deleting_the_customer_removes_the_name_here_too(): void
    {
        $this->send('a', ['customer_name' => 'Sana']);
        $order = $this->staff('POST', 'guest-orders/'.GuestOrder::value('id').'/accept')->json('data.id');
        $customer = $this->staff('PATCH', "orders/$order/customer", ['customer_name' => 'Sana', 'customer_phone' => '0300 1234567'])->assertOk()->json('data.customer.id');
        $this->as($this->shop['users']['manager'], 'DELETE', "customers/$customer")->assertOk();
        $this->assertNull(GuestOrder::sole()->customer_name);
    }

    private function key(string $name): string
    {
        return str_pad($name, 20, '-');
    }

    private function body(string $key, array $data = [], int $quantity = 1): array
    {
        return ['idempotency_key' => $this->key($key), 'items' => [['menu_item_id' => $this->shop['burger']->id, 'quantity' => $quantity]], ...$data];
    }

    private function guest(string $method, string $path, array $data = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withoutHeader('Authorization')->json($method, "/api/v1/guest/$path", $method === 'POST' ? $data : []);
    }

    private function send(string $key, array $data = [], int $quantity = 1)
    {
        return $this->guest('POST', $this->table->qr_token.'/orders', $this->body($key, $data, $quantity));
    }

    private function look(array $names)
    {
        return $this->guest('GET', $this->table->qr_token.'/orders?'.http_build_query(['keys' => array_map(fn ($name) => $this->key($name), $names)]));
    }

    private function staff(string $method, string $uri, array $data = [])
    {
        return $this->as($this->shop['users']['waiter'], $method, $uri, $data);
    }
}

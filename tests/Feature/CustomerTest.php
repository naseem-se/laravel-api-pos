<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class CustomerTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->makeRestaurant();
    }

    public function test_a_walk_in_never_needs_details_and_leaves_no_record(): void
    {
        $this->assertNull($this->placeOrder($this->shop)->assertCreated()->json('data.customer'));
        $this->assertSame('Ali', $this->placeOrder($this->shop, ['customer_name' => 'Ali'])->assertCreated()->json('data.customer_name'));
        $this->assertSame(0, Customer::count());
    }

    public function test_a_number_makes_one_customer_however_it_is_written(): void
    {
        $first = $this->placeOrder($this->shop, ['customer_name' => 'Sana', 'customer_phone' => '0300 1234567', 'idempotency_key' => 'a'])->assertCreated()->json('data');
        $this->placeOrder($this->shop, ['customer_name' => 'Sana', 'customer_phone' => '0300 1234567', 'idempotency_key' => 'a'])->assertOk();
        foreach (['+92 300 1234567', '0092-300-1234567', '3001234567'] as $phone) {
            $again = $this->placeOrder($this->shop, ['customer_phone' => $phone])->assertCreated()->json('data');
            $this->assertSame([$first['customer']['id'], 'Sana'], [$again['customer']['id'], $again['customer_name']]);
        }
        // Somebody else picks up: the order says so, the record stays.
        $this->assertSame('Omar', $this->placeOrder($this->shop, ['customer_name' => 'Omar', 'customer_phone' => '03001234567'])->json('data.customer_name'));
        $this->assertSame(['Sana'], Customer::pluck('name')->all());

        $this->assertSame('0311 7654321', $this->placeOrder($this->shop, ['customer_phone' => '0311 7654321'])->json('data.customer.name'));
        foreach (['12345', 'call me', '1234567890123456'] as $bad) {
            $this->placeOrder($this->shop, ['customer_phone' => $bad])->assertUnprocessable()->assertJsonPath('message', Customer::PHONE_MESSAGE);
        }
    }

    public function test_history_counts_paid_visits_less_refunds(): void
    {
        $order = fn () => $this->placeOrder($this->shop, ['customer_name' => 'Sana', 'customer_phone' => '03001234567'], 2)->json('data.id');
        $this->placeOrder($this->shop); // somebody else's
        $this->completeOrder($this->shop, $order());
        $this->completeOrder($this->shop, $refunded = $order());
        $this->refund($this->shop, $refunded, 50)->assertOk();
        $open = $order();
        $this->pay($this->shop, $open)->assertOk(); // paid, not served yet
        $this->as($this->shop['users']['cashier'], 'PATCH', 'orders/'.$order().'/cancel')->assertOk();
        Customer::create(['name' => 'New', 'phone' => '0311 0000000']);

        $sana = $this->boss('GET', 'customers')->json('data.0');
        $this->assertEquals(['Sana', 2, 350], [$sana['name'], $sana['visits'], $sana['spent']]);
        $this->assertSame(['New', 'Sana'], array_column($this->boss('GET', 'customers?sort=name')->json('data'), 'name'));
        $this->assertSame(2, $this->boss('GET', 'customers')->json('meta.total'));

        $profile = $this->boss('GET', "customers/{$sana['id']}")->assertOk()->json('data');
        $this->assertEquals([2, 350, [['name' => 'Burger', 'quantity' => 4]]], [$profile['visits'], $profile['spent'], $profile['favourites']]);
        $this->assertNotNull($profile['last_visit']);
        $this->assertCount(4, $this->boss('GET', "orders?customer_id={$sana['id']}")->json('data'));
    }

    public function test_split_and_merged_bills_stay_with_the_customer_and_count_one_visit(): void
    {
        $table = DiningTable::create(['branch_id' => $this->shop['branch']->id, 'table_number' => '1', 'capacity' => 2])->id;
        $at = fn ($extra) => $this->placeOrder($this->shop, ['order_type' => 'dine-in', 'table_id' => $table, ...$extra], 2)->json('data');
        $plain = $at([]);
        $named = $at(['customer_name' => 'Sana', 'customer_phone' => '03001234567']);
        $this->serveOrder($this->shop, $plain['id']);
        $this->serveOrder($this->shop, $named['id']);

        $this->boss('POST', "orders/{$plain['id']}/merge", ['order_ids' => [$named['id']]])->assertOk()->assertJsonPath('data.customer.name', 'Sana')->assertJsonPath('data.customer_name', 'Sana');
        $bill = $this->boss('POST', "orders/{$plain['id']}/split", ['idempotency_key' => 'x', 'items' => [['id' => $plain['items'][0]['id'], 'quantity' => 1]]])->assertCreated()->assertJsonPath('data.customer.name', 'Sana')->json('data.id');
        $this->pay($this->shop, $plain['id'])->assertOk();
        $this->pay($this->shop, $bill)->assertOk();

        $sana = $this->boss('GET', 'customers')->json('data.0');
        $this->assertEquals([1, 400], [$sana['visits'], $sana['spent']]);
    }

    public function test_the_customer_of_an_open_order_can_be_set_changed_and_removed(): void
    {
        $id = $this->placeOrder($this->shop)->json('data.id');
        $set = fn ($data) => $this->as($this->shop['users']['waiter'], 'PATCH', "orders/$id/customer", $data);

        $set(['customer_name' => 'Sana', 'customer_phone' => '03001234567'])->assertOk()->assertJsonPath('data.customer.phone', '03001234567');
        $set(['customer_name' => 'Ali'])->assertOk()->assertJsonPath('data.customer', null)->assertJsonPath('data.customer_name', 'Ali');
        $set([])->assertOk()->assertJsonPath('data.customer_name', null);
        $this->completeOrder($this->shop, $id);
        $set(['customer_name' => 'Late'])->assertStatus(400);
        $this->assertNull(Order::find($id)->customer_name);
    }

    public function test_staff_look_up_a_few_and_only_bosses_see_the_list(): void
    {
        foreach (range(1, 7) as $n) {
            Customer::create(['name' => "Guest $n", 'phone' => "0300 123456$n", 'notes' => 'No nuts']);
        }
        $find = fn ($search, $role = 'waiter') => $this->as($this->shop['users'][$role], 'GET', 'customers/lookup?search='.urlencode($search));

        $this->assertCount(5, $find('Guest')->assertOk()->json('data'));
        $this->assertSame([['Guest 3', true]], array_map(fn ($row) => [$row['name'], $row['is_this_number']], $find('+92 300 1234563')->json('data')));
        $this->assertFalse($find('0300 12345')->json('data.0.is_this_number'));
        $this->assertCount(5, $find('+92 300 12')->json('data'));
        $this->assertCount(5, $find('0092 300')->json('data'));
        $this->assertSame([], $find('+92')->json('data')); // a country code alone is nobody
        $this->assertSame([], $find('%%%')->json('data'));
        $find('Gu')->assertUnprocessable();
        $find('Guest', 'kitchen')->assertForbidden();
        $this->as($this->shop['users']['waiter'], 'GET', 'customers')->assertForbidden();

        $id = $this->placeOrder($this->shop, ['customer_phone' => '0300 1234561'])->assertJsonPath('data.customer.notes', 'No nuts')->json('data.id');
        $this->assertNull($this->as($this->shop['users']['kitchen'], 'GET', "orders/$id")->assertOk()->json('data.customer'));
        $this->assertSame([$id], array_column($this->boss('GET', 'orders?search=03001234561')->json('data'), 'id'));
    }

    public function test_a_number_belongs_to_one_customer(): void
    {
        $add = fn ($name, $phone) => $this->boss('POST', 'customers', ['name' => $name, 'phone' => $phone]);
        $id = $add('Sana', '0300 1234567')->assertCreated()->json('data.id');
        $add('Copy', '+923001234567')->assertConflict()->assertJsonPath('message', 'This number belongs to Sana.');
        $other = $add('Omar', '0311 1234567')->json('data.id');
        $this->boss('PUT', "customers/$other", ['name' => 'Omar', 'phone' => '03001234567'])->assertConflict();
        $this->boss('PUT', "customers/$id", ['name' => 'Sana K', 'phone' => '0300-1234567', 'notes' => 'Window seat'])->assertOk()->assertJsonPath('data.notes', 'Window seat');
        $add('', '0300')->assertUnprocessable();
    }

    public function test_deleting_a_customer_removes_the_details_and_keeps_the_money(): void
    {
        $details = ['customer_name' => 'Sana', 'customer_phone' => '0300 1234567'];
        $order = $this->placeOrder($this->shop, $details)->json('data');
        $this->completeOrder($this->shop, $order['id']);
        $this->as($this->shop['users']['cashier'], 'POST', 'held-orders', [...$details, 'idempotency_key' => 'h', 'items' => [['menu_item_id' => $this->shop['burger']->id, 'quantity' => 1]]])->assertCreated()->assertJsonPath('data.customer_phone', '0300 1234567');

        $this->boss('DELETE', "customers/{$order['customer']['id']}")->assertOk();

        $kept = Order::find($order['id']);
        $this->assertEquals([null, null, 100], [$kept->customer_id, $kept->customer_name, $kept->total_amount]);
        $held = $this->boss('GET', 'held-orders')->json('data.0');
        $this->assertSame([null, null], [$held['customer_name'], $held['customer_phone']]);
        $log = AuditLog::where('action', 'customer_deleted')->sole();
        $this->assertSame([null, null], [$log->before, $log->after]);
    }

    private function boss(string $method, string $uri, array $data = [])
    {
        return $this->as($this->shop['users']['manager'], $method, $uri, $data);
    }
}

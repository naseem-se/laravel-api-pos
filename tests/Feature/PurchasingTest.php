<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class PurchasingTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-19 10:00');
        $this->shop = $this->makeRestaurant();
        $this->supplier = $this->supplier('Dairy');
    }

    public function test_a_purchase_comes_in_parts_that_add_up_to_the_whole(): void
    {
        $flour = $this->item('Flour', ['purchase_unit' => 'sack', 'units_per_purchase_unit' => 25]);
        $oil = $this->item('Oil');
        // 3 x 33.33 + 1 x 50 = 149.99, plus 10 tax = 159.99
        $purchase = $this->purchase([[$flour, 3, 33.33, 'sack'], [$oil, 1, 50]], ['tax_amount' => 10]);
        [$flourLine, $oilLine] = array_column($purchase['items'], 'id');
        $receive = fn ($lines, $extra = []) => $this->boss('POST', "purchases/{$purchase['id']}/receive", [
            'items' => array_map(fn ($line) => ['purchase_item_id' => $line[0], 'quantity' => $line[1], 'expires_on' => $line[2] ?? null], $lines), ...$extra,
        ]);

        $first = $receive([[$flourLine, 1, '2027-01-10']], ['idempotency_key' => 'a', 'reference' => 'DN-1'])->assertOk()->json('data');
        $this->assertSame('part_received', $first['status']);
        $this->assertEquals(35.55, $first['due_amount']); // 33.33 x 159.99 / 149.99
        $this->assertOnHand($flour, 25);
        $this->assertEquals([1, 0], array_column($first['items'], 'received_quantity'));

        $this->assertCount(1, $receive([[$flourLine, 1]], ['idempotency_key' => 'a'])->assertOk()->json('data.deliveries')); // double tap
        $receive([[$flourLine, 2.5]])->assertStatus(400);
        $receive([[$flourLine, 1], [$oilLine, 2]])->assertStatus(400); // nothing of it is saved
        $receive([[999, 1]])->assertStatus(400);
        $receive([[$flourLine, 1]], ['happened_on' => '2026-12-21'])->assertUnprocessable();
        $this->assertOnHand($flour, 25);

        $receive([[$flourLine, 1]])->assertOk();
        $last = $this->boss('POST', "purchases/{$purchase['id']}/receive")->assertOk()->json('data'); // the rest
        $this->assertSame('received', $last['status']);
        $this->assertEquals([159.99, 159.99], [$last['received_amount'], $last['due_amount']]);
        $this->assertOnHand($flour, 75);
        $this->assertOnHand($oil, 1);
        $this->boss('POST', "purchases/{$purchase['id']}/receive")->assertStatus(400);
        $this->assertSame('2027-01-10', InventoryTransaction::where('type', 'purchase')->orderBy('id')->first()->expires_on->toDateString());
    }

    public function test_a_draft_can_be_changed_with_its_lines(): void
    {
        $purchase = $this->purchase([[$this->item('Salt'), 2, 10]]);
        $changed = $this->boss('PUT', "purchases/{$purchase['id']}", [
            'supplier_invoice_number' => 'INV-77', 'tax_amount' => 5,
            'items' => [['inventory_item_id' => $this->item('Sugar'), 'quantity' => 3, 'unit_cost' => 20]],
        ])->assertOk()->json('data');

        $this->assertSame('INV-77', $changed['supplier_invoice_number']);
        $this->assertEquals([1, 65], [count($changed['items']), $changed['total_amount']]);
    }

    public function test_when_the_rest_is_not_coming_only_what_came_is_owed(): void
    {
        $milk = $this->item('Milk');
        $purchase = $this->purchase([[$milk, 10, 4]]);
        $this->boss('POST', "purchases/{$purchase['id']}/close")->assertStatus(400);
        $this->boss('POST', "purchases/{$purchase['id']}/payments", $this->money(1))->assertStatus(400)->assertJsonPath('message', 'Receive this purchase before recording a payment.');
        $this->receive($purchase, 6);
        $this->boss('POST', "purchases/{$purchase['id']}/cancel")->assertStatus(400);
        $this->boss('PUT', "purchases/{$purchase['id']}", ['tax_amount' => 5])->assertStatus(400);
        $this->boss('DELETE', "purchases/{$purchase['id']}")->assertStatus(400);

        $closed = $this->boss('POST', "purchases/{$purchase['id']}/close")->assertOk()->json('data');
        $this->assertEquals(['received', 24], [$closed['status'], $closed['due_amount']]);
        $this->receive($purchase, 1, 400);
        $this->boss('POST', "purchases/{$purchase['id']}/payments", $this->money(25))->assertStatus(400);
        $this->assertSame('paid', $this->boss('POST', "purchases/{$purchase['id']}/payments", $this->money(24))->assertCreated()->json('data.payment_status'));
    }

    public function test_a_return_takes_stock_out_at_its_own_price_and_lowers_the_debt(): void
    {
        $milk = $this->item('Milk', ['current_stock' => 10, 'cost_per_unit' => 2]);
        $purchase = $this->purchase([[$milk, 10, 4]]);
        $back = fn ($quantity, $extra = []) => $this->boss('POST', "purchases/{$purchase['id']}/returns", [
            'items' => [['purchase_item_id' => $purchase['items'][0]['id'], 'quantity' => $quantity]], 'notes' => 'Sour', ...$extra,
        ]);
        $back(1)->assertStatus(400); // nothing came yet
        $this->receive($purchase, 10);
        $this->assertEquals(3, InventoryItem::find($milk)->cost_per_unit);

        $back(1, ['notes' => ''])->assertUnprocessable();
        $back(11)->assertStatus(400);
        $result = $back(4, ['idempotency_key' => 'r'])->assertCreated()->json('data');
        $back(4, ['idempotency_key' => 'r'])->assertCreated();
        $this->assertEquals([40, 16, 24], [$result['received_amount'], $result['returned_amount'], $result['due_amount']]);
        $this->assertOnHand($milk, 16);
        $this->assertEquals(2.75, InventoryItem::find($milk)->cost_per_unit); // 10 at 2 and 6 at 4

        $back(7)->assertStatus(400);
        $this->assertEquals(0, $back(6)->assertCreated()->json('data.due_amount'));
        $this->assertEquals(2, InventoryItem::find($milk)->cost_per_unit); // as if it was never bought

        // Used up meanwhile: it cannot go back.
        $second = $this->purchase([[$milk, 5, 4]]);
        $this->receive($second, 5);
        $this->boss('POST', "inventory/items/$milk/adjustments", ['direction' => 'remove', 'quantity' => 12, 'notes' => 'x'])->assertOk();
        $line = ['purchase_item_id' => $second['items'][0]['id'], 'quantity' => 4];
        $this->boss('POST', "purchases/{$second['id']}/returns", ['items' => [$line], 'notes' => 'x'])->assertStatus(400);
        $this->assertOnHand($milk, 3);
    }

    public function test_returned_goods_leave_the_use_by_list_first(): void
    {
        $milk = $this->item('Milk');
        [$old, $new] = [$this->purchase([[$milk, 5, 4]]), $this->purchase([[$milk, 5, 4]])];
        $this->receive($old, 5, 200, '2026-12-20');
        $this->receive($new, 5, 200, '2026-12-22');
        $this->boss('POST', "purchases/{$new['id']}/returns", ['items' => [['purchase_item_id' => $new['items'][0]['id'], 'quantity' => 5]], 'notes' => 'Wrong brand'])->assertCreated();
        $this->assertEquals([['2026-12-20', 5]], array_map(fn ($line) => [$line['expires_on'], $line['quantity']], $this->boss('GET', 'inventory/expiring')->json('data')));
    }

    public function test_the_statement_equals_what_is_owed_through_credit_refunds_and_corrections(): void
    {
        $milk = $this->item('Milk');
        $first = $this->purchase([[$milk, 10, 10]]);
        $this->receive($first, 10);
        foreach ([1, 2] as $tap) {
            $this->boss('POST', "purchases/{$first['id']}/payments", $this->money(60, ['idempotency_key' => 'p', 'paid_at' => '2026-12-18']))->assertCreated();
        }
        $this->boss('POST', "purchases/{$first['id']}/payments", $this->money(40, ['paid_at' => '2026-12-18']))->assertCreated();
        $credit = $this->boss('POST', "purchases/{$first['id']}/returns", ['items' => [['purchase_item_id' => $first['items'][0]['id'], 'quantity' => 4]], 'notes' => 'Sour', 'reference' => 'CN-7'])->json('data');
        $this->assertEquals(['credit', 0, 40], [$credit['payment_status'], $credit['due_amount'], $credit['credit_amount']]);
        $this->assertEquals([-40, 40], $this->owed());

        // Another supplier's debt is not lowered by this credit.
        $other = $this->purchase([[$milk, 1, 30]], ['supplier_id' => $this->supplier('Baker')]);
        $this->receive($other, 1);
        $this->assertEquals(30, $this->boss('GET', 'purchases/summary')->json('data.amount_owed_to_suppliers'));
        $this->boss('POST', "purchases/{$other['id']}/payments", $this->money(10, ['method' => 'supplier_credit']))->assertStatus(400);

        $second = $this->purchase([[$milk, 5, 10]]);
        $this->receive($second, 5);
        $pay = fn ($amount, $extra = []) => $this->boss('POST', "purchases/{$second['id']}/payments", $this->money($amount, $extra));
        $pay(45, ['method' => 'supplier_credit'])->assertStatus(400);
        $this->assertEquals(25, $pay(25, ['method' => 'supplier_credit'])->assertCreated()->json('data.due_amount'));
        $this->assertEquals([10, 15], $this->owed());

        // The supplier gives 15 back in cash, and a payment typed as 25 was really 20.
        $refund = fn ($amount, $notes) => $this->boss('POST', "purchases/{$first['id']}/payments", $this->money($amount, ['is_refund' => true, 'notes' => $notes]));
        $refund(15, null)->assertUnprocessable();
        $refund(76, 'x')->assertStatus(400);
        $this->assertSame('paid', $refund(15, 'Cash back')->assertCreated()->json('data.payment_status'));
        $pay(25)->assertCreated();
        $this->assertEquals(5, $pay(5, ['is_refund' => true, 'notes' => 'Typed wrong'])->assertCreated()->json('data.due_amount'));
        $this->assertEquals([5, 0], $this->owed());

        $statement = fn ($from) => $this->boss('GET', "suppliers/{$this->supplier}/statement?from=$from&to=2026-12-31")->assertOk()->json('data');
        $all = $statement('2026-12-01');
        $this->assertEquals(
            [['payment', -60, -60], ['payment', -40, -100], ['delivery', 100, 0], ['return', -40, -40], ['delivery', 50, 10], ['refund', 15, 25], ['payment', -25, 0], ['refund', 5, 5]],
            array_map(fn ($line) => [$line['type'], $line['amount'], $line['balance']], $all['lines']),
        );
        $this->assertEquals([0, 5], [$all['opening_balance'], $all['closing_balance']]);
        $today = $statement('2026-12-19');
        $this->assertEquals([-100, 5, 6], [$today['opening_balance'], $today['closing_balance'], count($today['lines'])]);
        $this->assertEquals(140, $this->boss('GET', 'purchases/summary')->json('data.purchases_this_month')); // 100 - 40 + 30 + 50
    }

    public function test_price_history_compares_like_with_like(): void
    {
        $flour = $this->item('Flour', ['purchase_unit' => 'sack', 'units_per_purchase_unit' => 25]);
        $this->receive($this->purchase([[$flour, 2, 2500, 'sack']], ['purchase_date' => '2026-12-01', 'tax_amount' => 500]), 2);
        $this->receive($this->purchase([[$flour, 10, 110]], ['purchase_date' => '2026-12-10', 'supplier_id' => null]), 10);
        $this->purchase([[$flour, 1, 1]]); // a draft is not a price paid

        $prices = $this->boss('GET', "inventory/items/$flour/prices")->assertOk()->json('data');
        $this->assertEquals([['2026-12-10', null, 110], ['2026-12-01', 'Dairy', 100]], array_map(fn ($row) => [$row['purchased_on'], $row['supplier_name'], $row['cost_per_stock_unit']], $prices));
    }

    public function test_an_item_that_was_bought_keeps_its_unit(): void
    {
        $flour = $this->item('Flour');
        $purchase = $this->purchase([[$flour, 50, 1]]);
        $this->boss('PUT', "inventory/items/$flour", ['unit' => 'g'])->assertStatus(400);
        $this->boss('DELETE', "inventory/items/$flour")->assertConflict();
        $this->boss('POST', "purchases/{$purchase['id']}/cancel")->assertOk();
        $this->boss('PUT', "inventory/items/$flour", ['unit' => 'g'])->assertOk();

        // Bought and used up: a return would still count in the old unit.
        $this->receive($this->purchase([[$flour, 5, 1]]), 5);
        $this->boss('POST', "inventory/items/$flour/adjustments", ['direction' => 'remove', 'quantity' => 5, 'notes' => 'x'])->assertOk();
        $this->boss('PUT', "inventory/items/$flour", ['unit' => 'kg'])->assertStatus(400);
        $this->boss('DELETE', "inventory/items/$flour")->assertOk();
    }

    // A minute passes between actions, as the statement lists them in order.
    private function boss(string $method, string $uri, array $data = [])
    {
        Carbon::setTestNow(now()->addMinute());

        return $this->as($this->shop['users']['manager'], $method, $uri, $data);
    }

    private function supplier(string $name): int
    {
        return $this->boss('POST', 'suppliers', ['name' => $name])->assertCreated()->json('data.id');
    }

    private function item(string $name, array $data = []): int
    {
        return $this->boss('POST', 'inventory/items', ['name' => $name, 'unit' => 'kg', 'low_stock_threshold' => 0, 'cost_per_unit' => 0, ...$data])->assertCreated()->json('data.id');
    }

    private function purchase(array $lines, array $data = []): array
    {
        return $this->boss('POST', 'purchases', [
            'supplier_id' => $this->supplier, 'purchase_date' => '2026-12-19',
            'items' => array_map(fn ($line) => ['inventory_item_id' => $line[0], 'quantity' => $line[1], 'unit_cost' => $line[2], 'unit' => $line[3] ?? null], $lines),
            ...$data,
        ])->assertCreated()->json('data');
    }

    private function receive(array $purchase, float $quantity, int $status = 200, ?string $expiresOn = null): void
    {
        $line = ['purchase_item_id' => $purchase['items'][0]['id'], 'quantity' => $quantity, 'expires_on' => $expiresOn];
        $this->boss('POST', "purchases/{$purchase['id']}/receive", ['items' => [$line]])->assertStatus($status);
    }

    private function money(float $amount, array $extra = []): array
    {
        return ['amount' => $amount, 'method' => 'cash', 'paid_at' => BusinessTime::now()->toDateString(), ...$extra];
    }

    private function owed(): array
    {
        $supplier = collect($this->boss('GET', 'suppliers')->json('data'))->firstWhere('id', $this->supplier);

        return [$supplier['balance'], $supplier['credit']];
    }

    private function assertOnHand(int $id, float $expected): void
    {
        $this->assertEquals($expected, InventoryItem::find($id)->current_stock);
    }
}

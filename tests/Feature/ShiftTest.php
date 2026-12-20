<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class ShiftTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private function open(array $shop, float $cash = 1000, string $role = 'cashier'): int
    {
        return $this->as($shop['users'][$role], 'POST', 'shifts', ['opening_cash' => $cash])->assertCreated()->json('data.id');
    }

    private function move(array $shop, int $shift, string $type, float $amount, array $data = [], string $role = 'cashier'): TestResponse
    {
        return $this->as($shop['users'][$role], 'POST', "shifts/$shift/movements", [
            'type' => $type, 'amount' => $amount, 'reason' => 'Test', 'idempotency_key' => uniqid(), ...$data,
        ]);
    }

    private function close(array $shop, int $shift, float $counted, ?string $notes = null, string $role = 'cashier'): TestResponse
    {
        return $this->as($shop['users'][$role], 'POST', "shifts/$shift/close", ['counted_cash' => $counted, 'notes' => $notes]);
    }

    public function test_the_drawer_adds_up_and_is_locked_after_closing(): void
    {
        $shop = $this->makeRestaurant(openDrawer: false);
        $shift = $this->open($shop);
        $order = $this->placeOrder($shop, quantity: 3)->json('data.id'); // 300

        $this->pay($shop, $order, ['amount' => 180, 'tendered' => 500])->assertOk();
        $this->pay($shop, $order, ['amount' => 120, 'method' => 'card'])->assertOk();
        $this->serveOrder($shop, $order);
        $this->refund($shop, $order, 50)->assertOk(); // by the owner, from the only open drawer
        $this->move($shop, $shift, 'in', 200)->assertOk();
        $this->move($shop, $shift, 'out', 75.25)->assertOk();
        $this->move($shop, $shift, 'drop', 500)->assertOk()
            ->assertJsonPath('data.cash_payments', 180)->assertJsonPath('data.cash_refunds', -50)
            ->assertJsonPath('data.cash_in', 200)->assertJsonPath('data.cash_out', -575.25)
            ->assertJsonPath('data.card', 120)->assertJsonPath('data.expected_cash', 754.75);

        $this->close($shop, $shift, 750)->assertStatus(400); // a difference needs a note
        $this->close($shop, $shift, 750, 'Wrong change given')->assertOk()
            ->assertJsonPath('data.difference', -4.75)->assertJsonPath('data.expected_cash', 754.75);

        $this->close($shop, $shift, 754.75)->assertStatus(400);
        $this->move($shop, $shift, 'in', 10)->assertStatus(400);
        $this->assertSame(1, AuditLog::where('action', 'shift_closed')->count());

        $this->expectException(LogicException::class);
        Shift::find($shift)->update(['counted_cash' => 754.75]);
    }

    public function test_cash_needs_an_open_drawer_but_card_does_not(): void
    {
        $shop = $this->makeRestaurant(openDrawer: false);
        $order = $this->placeOrder($shop)->json('data.id');

        $this->as($shop['users']['cashier'], 'GET', 'shifts/current')->assertOk()->assertJsonMissingPath('data');
        $this->pay($shop, $order)->assertStatus(400);
        $this->assertSame(0, Payment::count());
        $this->pay($shop, $order, ['method' => 'card', 'amount' => 40])->assertOk();
        $this->open($shop);
        $this->pay($shop, $order)->assertOk();
    }

    public function test_the_owner_shares_a_single_drawer_but_not_one_of_several(): void
    {
        $shop = $this->makeRestaurant(openDrawer: false);
        $second = User::create(['name' => 'B', 'email' => 'b@cafe.test', 'password' => 'secret123', 'is_active' => true]);
        $second->assignRole('cashier');
        $shop['users']['second'] = $second;
        $shift = $this->open($shop);
        $order = $this->placeOrder($shop)->json('data.id');

        $this->pay($shop, $order, ['amount' => 10], 'owner')->assertOk();
        $this->pay($shop, $order, ['amount' => 10], 'second')->assertStatus(400);
        $this->open($shop, role: 'second');
        $this->pay($shop, $order, ['amount' => 10], 'owner')->assertStatus(400);

        // Cashiers see and use only their own drawer; the owner can close any.
        $this->as($second, 'GET', "shifts/$shift")->assertForbidden();
        $this->move($shop, $shift, 'out', 5, role: 'second')->assertForbidden();
        $this->close($shop, $shift, 1010, role: 'second')->assertForbidden();
        $this->close($shop, $shift, 1010, role: 'owner')->assertOk()->assertJsonPath('data.difference', 0)->assertJsonPath('data.closed_by', 'owner');
        $this->assertCount(0, $this->as($second, 'GET', 'shifts')->assertOk()->json('data'));
        $this->assertCount(1, $this->as($shop['users']['owner'], 'GET', 'shifts')->assertOk()->json('data'));
        $this->assertCount(1, $this->as($shop['users']['owner'], 'GET', 'shifts?open=1')->assertOk()->json('data'));
        $this->as($shop['users']['kitchen'], 'GET', 'shifts')->assertForbidden();
    }

    public function test_more_cash_than_the_drawer_holds_cannot_leave_it(): void
    {
        $shop = $this->makeRestaurant(openDrawer: false);
        $shift = $this->open($shop, 0);
        $order = $this->placeOrder($shop)->json('data.id');
        $this->pay($shop, $order);
        $this->serveOrder($shop, $order);

        $this->move($shop, $shift, 'drop', 100.01)->assertStatus(400);
        $this->move($shop, $shift, 'drop', 60)->assertOk();
        $this->refund($shop, $order, 50)->assertStatus(400);
        $this->refund($shop, $order, 50, ['method' => 'card'])->assertOk();
        $this->refund($shop, $order, 40)->assertOk();
    }

    public function test_repeats_and_bad_input(): void
    {
        $shop = $this->makeRestaurant(openDrawer: false);
        $shift = $this->open($shop);
        $this->as($shop['users']['cashier'], 'POST', 'shifts', ['opening_cash' => 5])->assertConflict();

        foreach ([1, 2] as $_) {
            $this->move($shop, $shift, 'out', 100, ['idempotency_key' => 'tap'])->assertOk()->assertJsonPath('data.expected_cash', 900);
        }
        $this->move($shop, $shift, 'out', -5)->assertUnprocessable();
        $this->move($shop, $shift, 'gift', 5)->assertUnprocessable();
        $this->move($shop, $shift, 'out', 5, ['reason' => ''])->assertUnprocessable();
        $this->close($shop, $shift, -1)->assertUnprocessable();
    }

    public function test_staff_with_a_shift_cannot_be_deleted(): void
    {
        $shop = $this->makeRestaurant(openDrawer: false);
        $this->open($shop);

        $this->as($shop['users']['owner'], 'DELETE', "staff/{$shop['users']['cashier']->id}")->assertConflict();
    }
}

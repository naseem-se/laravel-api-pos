<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

// No seeder here: a real install runs the migrations only.
class FirstSetupTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    private const FORM = ['restaurant_name' => 'Chai Corner', 'owner_name' => 'Sam', 'email' => 'sam@chai.test', 'password' => 'secret123'];

    public function test_a_fresh_install_goes_from_setup_to_the_first_sale(): void
    {
        $this->getJson('/api/v1/auth/setup')->assertOk()->assertJsonPath('data.needed', true);

        $token = $this->postJson('/api/v1/auth/setup', self::FORM)->assertCreated()->assertJsonPath('data.user.role', 'owner')->json('data.token');
        $this->getJson('/api/v1/auth/setup')->assertJsonPath('data.needed', false);
        $this->assertSame([1, 1, 'Chai Corner'], [Restaurant::count(), Branch::count(), Restaurant::current()->name]);

        $owner = User::firstOrFail();
        $send = fn ($method, $uri, $data = []) => $this->as($owner, $method, $uri, $data, $token);
        $category = $send('POST', 'menu-categories', ['name' => 'Drinks'])->assertSuccessful()->json('data.id');
        $item = $send('POST', 'menu-items', ['menu_category_id' => $category, 'name' => 'Chai', 'price' => 80])->assertSuccessful()->json('data.id');
        $send('POST', 'shifts', ['opening_cash' => 500])->assertSuccessful();
        $order = $send('POST', 'orders', ['order_type' => 'takeaway', 'items' => [['menu_item_id' => $item, 'quantity' => 2]]])->assertCreated()->json('data.id');
        $send('POST', "orders/$order/payments", ['method' => 'cash', 'idempotency_key' => 'a'])->assertOk();
        foreach (['preparing', 'ready', 'served'] as $status) {
            $send('PATCH', "orders/$order/status", ['status' => $status])->assertOk();
        }

        $this->assertNotNull(Order::find($order)->closed_at);
        $send('POST', 'staff', ['name' => 'W', 'email' => 'w@chai.test', 'password' => 'secret123', 'role' => 'waiter'])->assertCreated();
        $send('POST', 'branches', ['name' => 'Second'])->assertCreated();
    }

    public function test_setup_works_once_and_never_again(): void
    {
        $this->postJson('/api/v1/auth/setup', [...self::FORM, 'password' => 'short'])->assertUnprocessable();
        $this->assertSame(0, Restaurant::count());
        $this->postJson('/api/v1/auth/setup', self::FORM)->assertCreated();
        $this->postJson('/api/v1/auth/setup', [...self::FORM, 'email' => 'second@chai.test'])->assertConflict();

        $this->assertSame([1, 1], [User::count(), Restaurant::count()]);
    }

    public function test_the_old_sign_up_plan_and_admin_addresses_are_gone(): void
    {
        $shop = $this->freshShop();
        $this->postJson('/api/v1/auth/register-restaurant', self::FORM)->assertNotFound();
        foreach (['plans', 'admin/stats', 'admin/plans', 'admin/restaurants'] as $uri) {
            $this->as($shop, 'GET', $uri)->assertNotFound();
        }
    }

    private function freshShop(): User
    {
        $this->postJson('/api/v1/auth/setup', self::FORM)->assertCreated();

        return User::firstOrFail();
    }
}

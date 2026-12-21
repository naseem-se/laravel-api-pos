<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

// Odd or repeated input is answered with a clear message, never a server error or a double entry.
class InputAndRepeatTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->shop = $this->makeRestaurant();
    }

    private function owner(string $method, string $uri, array $data = [])
    {
        return $this->as($this->shop['users']['owner'], $method, $uri, $data);
    }

    public function test_list_filters_must_be_single_values_and_ids_numbers(): void
    {
        foreach (['orders?status[]=x', 'orders?search[]=x', 'inventory/items?search[]=x', 'menu-items?category_id[]=1', 'menu-items?category_id=abc', 'tables?branch_id=abc'] as $uri) {
            $this->owner('GET', $uri)->assertUnprocessable();
        }
        $this->owner('GET', 'orders?status=pending,preparing')->assertOk();
    }

    public function test_amounts_and_texts_beyond_what_is_stored_are_refused(): void
    {
        $category = $this->shop['burger']->menu_category_id;
        $day = now()->toDateString();
        $calls = [
            ['POST', 'menu-items', ['category_id' => $category, 'name' => 'A', 'price' => 99999999999]],
            ['POST', 'menu-items', ['category_id' => $category, 'name' => 'B', 'price' => 5, 'preparation_time_minutes' => 99999999]],
            ['POST', 'menu-items', ['category_id' => $category, 'name' => 'C', 'price' => 5, 'image_url' => 'javascript:alert(1)']],
            ['POST', 'menu-items', ['category_id' => $category, 'name' => 'D', 'price' => 9.999]],
            ['POST', 'menu-items', ['category_id' => $category, 'name' => 'E', 'price' => 5, 'image_url' => 'https://x.test/'.str_repeat('a', 300)]],
            ['POST', 'tables', ['table_number' => 'Big', 'capacity' => 99999999999]],
            ['POST', 'expenses', ['category' => 'Rent', 'description' => 'x', 'amount' => 99999999999999, 'payment_method' => 'card', 'expense_date' => $day]],
            ['POST', "inventory/items/{$this->shop['bun']->id}/adjustments", ['direction' => 'add', 'quantity' => 99999999999, 'notes' => 'x']],
            ['PUT', 'restaurants/me', ['address' => str_repeat('a', 300)]],
            ['POST', 'branches', ['name' => 'Two', 'address' => str_repeat('a', 300)]],
            ['POST', 'expenses', ['category' => 'Rent', 'description' => 'x', 'amount' => 5, 'payment_method' => 'card', 'expense_date' => '1900-01-01']],
            ['POST', 'expenses', ['category' => 'Rent', 'description' => 'x', 'amount' => 5, 'payment_method' => 'card', 'expense_date' => '2099-01-01']],
            ['POST', 'purchases', ['purchase_date' => '2099-01-01', 'items' => [['inventory_item_id' => $this->shop['bun']->id, 'quantity' => 1, 'unit_cost' => 1]]]],
        ];
        foreach ($calls as [$method, $uri, $data]) {
            $this->assertSame(422, $this->owner($method, $uri, $data)->status(), "$method $uri ".json_encode(array_slice($data, -1)));
        }
        $this->owner('POST', 'menu-items', ['category_id' => $category, 'name' => 'F', 'price' => 9.99, 'image_url' => '/storage/menu/f.jpg'])->assertCreated();
    }

    public function test_a_huge_order_is_refused_with_a_message(): void
    {
        $this->placeOrder($this->shop, [], 900000)->assertUnprocessable();

        $dish = MenuItem::create(['menu_category_id' => $this->shop['burger']->menu_category_id, 'name' => 'Gold', 'price' => 999999]);
        $line = ['menu_item_id' => $dish->id, 'quantity' => 999];
        $this->as($this->shop['users']['cashier'], 'POST', 'orders', ['order_type' => 'takeaway', 'items' => [$line, $line]])
            ->assertStatus(400)->assertJsonPath('message', 'This order is too large. Split it into smaller orders.');
    }

    public function test_a_refused_order_adds_no_customer(): void
    {
        $this->placeOrder($this->shop, ['customer_phone' => '03001234567'], 500)->assertStatus(400);
        $this->assertSame(0, Customer::count());

        $this->placeOrder($this->shop, ['customer_phone' => '03001234567'])->assertCreated();
        $this->assertSame(1, Customer::count());
    }

    public function test_a_repeated_stock_change_or_expense_counts_once(): void
    {
        $bun = $this->shop['bun'];
        $stock = (float) $bun->current_stock;
        $change = ['direction' => 'add', 'quantity' => 5, 'unit' => 'pc', 'notes' => 'x', 'idempotency_key' => 'same-key'];
        $this->owner('POST', "inventory/items/{$bun->id}/adjustments", $change)->assertSuccessful();
        $this->owner('POST', "inventory/items/{$bun->id}/adjustments", $change)->assertSuccessful();
        $this->assertEquals($stock + 5, $bun->fresh()->current_stock);

        $expense = ['category' => 'Rent', 'description' => 'x', 'amount' => 100, 'payment_method' => 'card', 'expense_date' => now()->toDateString(), 'idempotency_key' => 'same-key'];
        $first = $this->owner('POST', 'expenses', $expense)->assertSuccessful()->json('data.id');
        $this->assertSame($first, $this->owner('POST', 'expenses', $expense)->assertSuccessful()->json('data.id'));
        $this->assertSame(1, Expense::count());
    }

    public function test_an_order_key_used_again_with_other_dishes_is_refused(): void
    {
        $id = $this->placeOrder($this->shop, ['idempotency_key' => 'k1'])->assertCreated()->json('data.id');
        $this->assertSame($id, $this->placeOrder($this->shop, ['idempotency_key' => 'k1'])->assertSuccessful()->json('data.id'));
        $this->placeOrder($this->shop, ['idempotency_key' => 'k1'], 3)->assertConflict();
    }

    public function test_password_reset_needs_an_email_and_passwords_stay_within_72_characters(): void
    {
        $this->postJson('/api/v1/auth/reset-password/abc', ['password' => 'newsecret1'])->assertUnprocessable();
        $this->owner('POST', 'staff', ['name' => 'Long', 'email' => 'long@cafe.test', 'role' => 'cashier', 'password' => str_repeat('a', 73)])->assertUnprocessable();
    }

    public function test_forgot_password_answers_the_same_for_every_email_even_when_mail_fails(): void
    {
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('mail is down'));
        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => $this->shop['users']['cashier']->email]);
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@cafe.test']);

        $known->assertOk();
        $this->assertSame($unknown->json(), $known->json());
    }

    public function test_sign_ins_failed_sign_ins_and_resets_are_logged(): void
    {
        $cashier = $this->shop['users']['cashier'];
        $cashier->update(['password' => 'secret123']);
        $this->postJson('/api/v1/auth/login', ['email' => $cashier->email, 'password' => 'wrong-password'])->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['email' => $cashier->email, 'password' => 'secret123'])->assertOk();
        $token = Password::createToken($cashier);
        $this->postJson("/api/v1/auth/reset-password/$token", ['email' => $cashier->email, 'password' => 'newsecret1'])->assertOk();

        $this->assertSame(['sign_in_failed', 'signed_in', 'password_reset'], AuditLog::where('subject_type', 'User')->where('subject_id', $cashier->id)->orderBy('id')->pluck('action')->all());
    }

    public function test_only_roles_with_the_menu_page_mark_dishes_sold_out_and_categories_have_no_dead_switch(): void
    {
        $burger = $this->shop['burger'];
        $this->as($this->shop['users']['cashier'], 'PATCH', "menu-items/{$burger->id}/availability", ['is_available' => false])->assertForbidden();
        $this->as($this->shop['users']['manager'], 'PATCH', "menu-items/{$burger->id}/availability", ['is_available' => false])->assertOk();

        $category = MenuCategory::find($burger->menu_category_id);
        $this->owner('PUT', "menu-categories/{$category->id}", ['name' => $category->name, 'is_active' => false])->assertOk();
        $this->assertTrue($category->fresh()->is_active);
    }

    public function test_an_order_for_a_customer_deleted_meanwhile_gets_a_clear_message(): void
    {
        Customer::create(['phone_key' => Customer::phoneKey('03001234567'), 'name' => 'Ali', 'phone' => '03001234567']);
        // The customer is found before the order is placed, then removed by someone else.
        $this->app->bind(\App\Services\CustomerService::class, fn () => new class extends \App\Services\CustomerService
        {
            public function forPhone(?string $phone, ?string $name): ?Customer
            {
                $customer = parent::forPhone($phone, $name);
                Customer::whereKey($customer->id)->delete();

                return $customer;
            }
        });

        $this->placeOrder($this->shop, ['customer_phone' => '03001234567'])->assertConflict();
    }
}

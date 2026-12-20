<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    public function test_only_the_owner_can_change_settings(): void
    {
        $shop = $this->makeRestaurant();

        foreach (['cashier', 'kitchen'] as $role) {
            $this->as($shop['users'][$role], 'PUT', 'restaurants/me', ['tax_rate_percent' => 99])->assertForbidden();
            $this->as($shop['users'][$role], 'GET', 'restaurants/me')->assertOk();
        }
        $this->as($shop['users']['owner'], 'PUT', 'restaurants/me', ['tax_rate_percent' => 5])->assertOk();

        $restaurant = Restaurant::find($shop['restaurant']->id);
        $this->assertEquals(5, $restaurant->settings['taxRatePercent']);
    }

    public function test_kitchen_cooks_but_cannot_complete_or_cancel(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop)->json('data.id');
        $kitchen = $shop['users']['kitchen'];

        $this->as($kitchen, 'PATCH', "orders/$id/status", ['status' => 'cancelled'])->assertForbidden();
        foreach (['preparing', 'ready', 'served'] as $status) {
            $this->as($kitchen, 'PATCH', "orders/$id/status", ['status' => $status])->assertOk();
        }
        $this->as($kitchen, 'PATCH', "orders/$id/status", ['status' => 'completed'])->assertForbidden();
        $this->assertEquals(9, $this->stock($shop));
    }

    public function test_deactivated_staff_lose_access_at_once(): void
    {
        $shop = $this->makeRestaurant();
        $cashier = $shop['users']['cashier'];
        $token = $cashier->createToken('phone')->plainTextToken;
        $this->as($cashier, 'GET', 'orders', token: $token)->assertOk();

        $this->as($shop['users']['owner'], 'PATCH', "staff/{$cashier->id}/status", ['is_active' => false])->assertOk();

        $this->as($cashier, 'GET', 'orders', token: $token)->assertUnauthorized();
        $this->assertSame(0, $cashier->tokens()->count());
        // Even a token that survived is refused.
        $this->as($cashier, 'GET', 'orders')->assertUnauthorized();
    }

    public function test_changing_the_password_signs_out_other_devices_only(): void
    {
        $user = $this->makeRestaurant()['users']['cashier'];
        $here = $user->createToken('here')->plainTextToken;
        $elsewhere = $user->createToken('elsewhere')->plainTextToken;
        $change = fn ($new) => $this->as($user, 'PUT', 'auth/change-password', ['current_password' => 'secret123', 'new_password' => $new], $here);

        $change('short12')->assertUnprocessable();
        $change('longer-secret')->assertOk();

        $this->as($user, 'GET', 'auth/me', token: $here)->assertOk();
        $this->as($user, 'GET', 'auth/me', token: $elsewhere)->assertUnauthorized();
    }

    public function test_resetting_the_password_signs_out_every_device(): void
    {
        $user = $this->makeRestaurant()['users']['cashier'];
        $user->createToken('phone');
        $reset = Password::createToken($user);

        $this->postJson("/api/v1/auth/reset-password/$reset", ['email' => $user->email, 'password' => 'longer-secret'])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_only_the_owner_sets_a_forgotten_staff_password(): void
    {
        ['owner' => $owner, 'manager' => $manager, 'cashier' => $cashier] = $this->makeRestaurant()['users'];
        $cashier->createToken('phone');
        $login = fn ($password) => $this->postJson('/api/v1/auth/login', ['email' => $cashier->email, 'password' => $password]);

        $this->as($manager, 'PUT', "staff/{$cashier->id}", ['password' => 'longer-secret'])->assertForbidden();
        $this->as($owner, 'PUT', "staff/{$owner->id}", ['password' => 'longer-secret'])->assertNotFound();
        $this->as($owner, 'PUT', "staff/{$cashier->id}", ['password' => 'short12'])->assertUnprocessable();
        // Left empty in the form: the old one stays, and nobody is signed out.
        $this->as($owner, 'PUT', "staff/{$cashier->id}", ['name' => 'Renamed', 'password' => ''])->assertOk();
        $this->assertSame(1, $cashier->tokens()->count());
        $login('secret123')->assertOk();

        $this->as($owner, 'PUT', "staff/{$cashier->id}", ['password' => 'longer-secret'])->assertOk();
        $this->assertSame(0, $cashier->tokens()->count());
        $login('secret123')->assertUnauthorized();
        $login('longer-secret')->assertOk();
        $log = AuditLog::firstWhere('action', 'password_changed');
        $this->assertSame([$owner->id, $cashier->id], [$log->user_id, $log->subject_id]);
    }

    public function test_login_attempts_are_limited_per_account_not_per_building(): void
    {
        $shop = $this->makeRestaurant();
        $login = fn ($role, $password) => $this->postJson('/api/v1/auth/login', ['email' => $shop['users'][$role]->email, 'password' => $password]);

        for ($i = 0; $i < 5; $i++) {
            $login('cashier', 'wrong');
        }

        $login('cashier', 'secret123')->assertTooManyRequests();
        $login('owner', 'secret123')->assertOk();
    }

    public function test_sensitive_changes_are_logged_without_passwords(): void
    {
        $shop = $this->makeRestaurant();
        $owner = $shop['users']['owner'];
        $cashier = $shop['users']['cashier'];

        $this->as($owner, 'PUT', "menu-items/{$shop['burger']->id}", ['price' => 150])->assertOk();
        $this->as($owner, 'PUT', 'restaurants/me', ['tax_rate_percent' => 5])->assertOk();
        $this->as($owner, 'PUT', "staff/{$cashier->id}", ['name' => 'Renamed', 'role' => 'kitchen'])->assertOk();
        $this->as($cashier, 'PUT', 'auth/change-password', ['current_password' => 'secret123', 'new_password' => 'longer-secret'])->assertOk();

        $logs = AuditLog::get();
        $price = $logs->firstWhere('subject_type', 'MenuItem');
        $this->assertEquals([100, 150, $owner->id], [$price->before['price'], $price->after['price'], $price->user_id]);
        $this->assertNotNull($logs->firstWhere('subject_type', 'Restaurant'));
        $this->assertEquals(['role' => 'kitchen'], $logs->firstWhere('action', 'role_changed')->after);
        $this->assertNotNull($logs->firstWhere('action', 'password_changed'));
        $this->assertStringNotContainsString('longer-secret', $logs->toJson());
        $this->assertStringNotContainsString('$2y$', $logs->toJson());
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

// From the last version that still knew several restaurants.
class DropRestaurantColumnsTest extends TestCase
{
    private const UPDATE = 'database/migrations/2026_12_20_000020_drop_restaurant_columns.php';

    protected function setUp(): void
    {
        parent::setUp();
        $before = array_filter(glob(database_path('migrations/*.php')), fn ($file) => basename($file) < basename(self::UPDATE));
        Artisan::call('db:wipe'); // a MariaDB test database keeps the newest tables from the other tests
        Artisan::call('migrate', ['--path' => array_values($before), '--realpath' => true]);
        DB::table('restaurants')->insert(['id' => 1, 'name' => 'Cafe', 'slug' => 'cafe']);
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false; // the next test builds the newest tables, with its seed
        parent::tearDown();
    }

    private function user(string $email, ?int $restaurant, string $role): User
    {
        $id = DB::table('users')->insertGetId(['name' => $email, 'email' => $email, 'password' => Hash::make('secret123'), 'is_active' => true, 'restaurant_id' => $restaurant]);
        DB::table('roles')->insertOrIgnore(['name' => $role, 'guard_name' => 'sanctum']);
        DB::table('model_has_roles')->insert(['role_id' => DB::table('roles')->where('name', $role)->value('id'), 'model_type' => User::class, 'model_id' => $id]);

        return User::find($id);
    }

    public function test_the_columns_go_and_accounts_that_were_shut_out_stay_out(): void
    {
        $owner = $this->user('owner@cafe.test', 1, 'owner');
        $admin = $this->user('admin@x.test', null, 'superadmin');
        $token = $admin->createToken('old')->plainTextToken;
        DB::table('counters')->insert(['key' => 'order_number:1', 'seq' => 41]);
        DB::table('orders')->insert(['restaurant_id' => 1, 'order_number' => 41, 'order_type' => 'takeaway', 'status' => 'completed', 'subtotal_amount' => 70, 'total_amount' => 81.2]);

        (require base_path(self::UPDATE))->up();
        (require base_path(self::UPDATE))->up(); // again, as after a power cut

        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), false) as $table) { // not other databases on the same server
            $this->assertFalse(Schema::hasColumn($table, 'restaurant_id'), $table);
        }
        $this->assertFalse(Schema::hasTable('plans'));
        $this->assertTrue(Schema::hasIndex('orders', ['order_number'], 'unique'));
        $this->assertTrue(Schema::hasIndex('tables', ['branch_id', 'table_number'], 'unique'));
        $this->assertEquals([41, 81.2], [DB::table('counters')->where('key', 'order_number')->value('seq'), DB::table('orders')->value('total_amount')]);

        $login = fn (User $user) => $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'secret123']);
        $login($owner)->assertOk();
        $login($admin)->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer $token")->getJson('/api/v1/orders')->assertUnauthorized();
        $this->assertSame(2, User::count()); // switched off, not deleted
    }

    public function test_a_database_with_two_restaurants_is_refused_unchanged(): void
    {
        DB::table('restaurants')->insert(['id' => 2, 'name' => 'Other', 'slug' => 'other']);
        $before = [Schema::getColumnListing('orders'), Schema::getIndexes('orders')];
        try {
            (require base_path(self::UPDATE))->up();
            $this->fail('It should have stopped.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('2 restaurants', $e->getMessage());
        }
        $this->assertSame($before, [Schema::getColumnListing('orders'), Schema::getIndexes('orders')]);
        $this->assertTrue(Schema::hasTable('plans'));
    }
}

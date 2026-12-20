<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

// One installation serves one restaurant, so no row has to say which one it belongs to.
// Every step looks at what is left to do: after a power cut, running it again finishes it.
return new class extends Migration
{
    public function up(): void
    {
        $restaurants = DB::table('restaurants')->pluck('id');
        if ($restaurants->count() > 1) {
            throw new RuntimeException("This database holds {$restaurants->count()} restaurants. Give each its own installation first. Nothing was changed.");
        }

        if (Schema::hasColumn('users', 'restaurant_id')) {
            // Being without a restaurant is what kept these accounts out until now.
            $outsiders = DB::table('users')->whereNull('restaurant_id')->pluck('id');
            DB::table('personal_access_tokens')->where('tokenable_type', 'App\Models\User')->whereIn('tokenable_id', $outsiders)->delete();
            DB::table('users')->whereIn('id', $outsiders)->update(['is_active' => false]);
        }
        DB::table('roles')->where('name', 'superadmin')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        DB::table('counters')->where('key', 'order_number:'.$restaurants->first())->update(['key' => 'order_number']);

        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), false) as $table) {
            if (Schema::hasColumn($table, 'restaurant_id')) {
                $this->dropRestaurant($table);
            }
        }

        $old = array_filter(['slug', 'subscription_plan', 'subscription_status', 'subscription_start_date', 'subscription_end_date', 'max_branches', 'max_orders_per_month', 'is_active'],
            fn ($column) => Schema::hasColumn('restaurants', $column));
        foreach (Schema::getIndexes('restaurants') as $index) {
            if (array_intersect($index['columns'], $old)) {
                Schema::table('restaurants', fn (Blueprint $table) => $table->dropIndex($index['name']));
            }
        }
        if ($old) {
            Schema::table('restaurants', fn (Blueprint $table) => $table->dropColumn(array_values($old)));
        }
        Schema::dropIfExists('plans');
    }

    private function dropRestaurant(string $name): void
    {
        $indexes = collect(Schema::getIndexes($name));
        $old = $indexes->filter(fn ($index) => in_array('restaurant_id', $index['columns']));
        $kept = $indexes->diffKeys($old)->values()->all();

        // The new indexes first, so duplicates are refused and lists stay fast throughout.
        foreach ($old as $index) {
            $columns = array_values(array_diff($index['columns'], ['restaurant_id']));
            $covered = collect($kept)->contains(fn ($other) => $index['unique']
                ? $other['unique'] && $other['columns'] === $columns
                : array_slice($other['columns'], 0, count($columns)) === $columns);
            if (! $covered) {
                $newName = str_replace(['restaurant_id_', 'restaurant_', 'inventory_transactions_'], ['', '', 'stock_'], $index['name']);
                Schema::table($name, fn (Blueprint $table) => $index['unique'] ? $table->unique($columns, $newName) : $table->index($columns, $newName));
                $kept[] = ['columns' => $columns, 'unique' => $index['unique']];
            }
        }

        foreach (Schema::getForeignKeys($name) as $key) {
            if ($key['columns'] === ['restaurant_id']) {
                Schema::table($name, fn (Blueprint $table) => $table->dropForeign($key['name'] ?? ['restaurant_id']));
            }
        }
        Schema::table($name, function (Blueprint $table) use ($old) {
            foreach ($old as $index) {
                $index['unique'] ? $table->dropUnique($index['name']) : $table->dropIndex($index['name']);
            }
            $table->dropColumn('restaurant_id');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This update cannot be undone. Restore the backup from before it: bash deploy/release.sh --back --restore-database');
    }
};

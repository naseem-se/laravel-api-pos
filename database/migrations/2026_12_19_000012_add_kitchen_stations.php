<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->timestamps();
            $table->unique(['restaurant_id', 'name']);
        });

        // Where a category is prepared; a dish can have its own station instead.
        foreach (['menu_categories', 'menu_items'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('station_id')->nullable()->constrained()->nullOnDelete());
        }

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('station_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ready_at')->nullable();
        });

        Schema::table('orders', fn (Blueprint $table) => $table->boolean('is_priority')->default(false));

        // Orders being cooked right now: their items are as far along as the order is.
        foreach (['started_at' => ['preparing', 'ready', 'served'], 'ready_at' => ['ready', 'served']] as $column => $statuses) {
            DB::table('order_items')
                ->whereIn('order_id', fn ($query) => $query->select('id')->from('orders')->whereIn('status', $statuses))
                ->update([$column => DB::raw('(SELECT updated_at FROM orders WHERE orders.id = order_items.order_id)')]);
        }
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('is_priority'));
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('station_id');
            $table->dropColumn(['started_at', 'ready_at']);
        });
        foreach (['menu_categories', 'menu_items'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('station_id'));
        }
        Schema::dropIfExists('stations');
    }
};

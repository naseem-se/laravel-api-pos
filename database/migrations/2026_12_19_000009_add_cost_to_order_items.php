<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            // What the ingredients of the whole line cost when it was ordered. Empty without a recipe.
            $table->decimal('cost', 14, 4)->nullable()->after('subtotal');
        });

        // Past orders: the stock history already holds what each line used and at what cost.
        foreach (DB::table('restaurants')->pluck('id') as $id) {
            DB::table('order_items')
                ->whereIn('order_id', fn ($query) => $query->select('id')->from('orders')->where('restaurant_id', $id))
                ->update(['cost' => DB::raw("(SELECT NULLIF(SUM(-used.quantity_change * used.unit_cost), 0) FROM inventory_transactions used
                    WHERE used.restaurant_id = ".(int) $id." AND used.reference_type = 'order_item' AND used.reference_id = order_items.id AND used.type = 'order_use')")]);
        }
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('cost'));
    }
};

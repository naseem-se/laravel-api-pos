<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Tables and orders need a location, but nothing created the first one.
return new class extends Migration
{
    public function up(): void
    {
        $restaurantIds = DB::table('restaurants')
            ->whereNotIn('id', DB::table('branches')->select('restaurant_id'))
            ->pluck('id');

        foreach ($restaurantIds as $restaurantId) {
            $branchId = DB::table('branches')->insertGetId([
                'restaurant_id' => $restaurantId,
                'name' => 'Main location',
                'is_main_branch' => true,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('tables')->where('restaurant_id', $restaurantId)->whereNull('branch_id')->update(['branch_id' => $branchId]);
            DB::table('orders')->where('restaurant_id', $restaurantId)->whereNull('branch_id')->update(['branch_id' => $branchId]);
        }
    }

    public function down(): void
    {
        // Intentionally empty: the location may already have real tables and orders.
    }
};

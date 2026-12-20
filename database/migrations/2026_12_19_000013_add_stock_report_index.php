<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Holds every column the stock and profit reports add up, so they never read the movements themselves.
    public function up(): void
    {
        Schema::table('inventory_transactions', function (Blueprint $table) {
            $table->index(
                ['restaurant_id', 'created_at', 'type', 'inventory_item_id', 'reason', 'quantity_change', 'unit_cost'],
                'inventory_transactions_report_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('inventory_transactions', function (Blueprint $table) {
            $table->dropIndex('inventory_transactions_report_index');
        });
    }
};

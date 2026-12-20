<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            // How it is bought: a "sack" holding 25 of the stock unit.
            $table->string('purchase_unit', 30)->nullable()->after('unit');
            $table->decimal('units_per_purchase_unit', 14, 4)->nullable()->after('purchase_unit');
        });

        Schema::table('inventory_transactions', function (Blueprint $table) {
            $table->string('reason', 30)->nullable()->after('type');
            $table->date('expires_on')->nullable()->after('balance_after');
            // Of a delivery: how much has not been used yet. Empty on every other movement.
            $table->decimal('quantity_left', 14, 4)->nullable()->after('expires_on');
            $table->index(['inventory_item_id', 'quantity_left'], 'inventory_transactions_open_idx');
        });

        Schema::table('purchase_items', function (Blueprint $table) {
            // The line keeps the supplier's unit; this is the same amount in the stock unit.
            $table->decimal('stock_quantity', 14, 4)->nullable()->after('quantity');
            $table->date('expires_on')->nullable()->after('line_total');
        });

        Schema::create('modifier_option_inventory', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('modifier_option_id')->constrained('menu_item_modifier_options')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity_per_item', 14, 4); // below zero when the option uses less
            $table->timestamps();
            $table->unique(['modifier_option_id', 'inventory_item_id'], 'modifier_option_inventory_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modifier_option_inventory');
        Schema::table('purchase_items', fn (Blueprint $table) => $table->dropColumn(['stock_quantity', 'expires_on']));
        Schema::table('inventory_transactions', function (Blueprint $table) {
            // MySQL may have dropped the foreign key's own index in favour of ours; it needs one of them.
            if (! Schema::hasIndex('inventory_transactions', 'inventory_transactions_inventory_item_id_foreign')) {
                $table->index('inventory_item_id', 'inventory_transactions_inventory_item_id_foreign');
            }
            $table->dropIndex('inventory_transactions_open_idx');
            $table->dropColumn(['reason', 'expires_on', 'quantity_left']);
        });
        Schema::table('inventory_items', fn (Blueprint $table) => $table->dropColumn(['purchase_unit', 'units_per_purchase_unit']));
    }
};

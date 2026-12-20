<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->enum('order_type', ['dine-in', 'takeaway', 'delivery'])->change();
            $table->string('delivery_address', 500)->nullable();
            $table->decimal('delivery_fee', 10, 2)->default(0); // part of total_amount, without tax
            $table->string('rider_name', 100)->nullable();
        });
        Schema::table('held_orders', function (Blueprint $table) {
            $table->string('delivery_address', 500)->nullable();
            $table->decimal('delivery_fee', 10, 2)->nullable(); // empty: not a delivery
        });
    }

    public function down(): void
    {
        // Their fee is part of the total, so without these columns the bills would no longer add up.
        if (DB::table('orders')->where('order_type', 'delivery')->exists()) {
            throw new RuntimeException('There are delivery orders, so this update cannot be undone. Restore the backup instead.');
        }

        Schema::table('held_orders', fn (Blueprint $table) => $table->dropColumn(['delivery_address', 'delivery_fee']));
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['delivery_address', 'delivery_fee', 'rider_name']);
            $table->enum('order_type', ['dine-in', 'takeaway'])->change();
        });
    }
};

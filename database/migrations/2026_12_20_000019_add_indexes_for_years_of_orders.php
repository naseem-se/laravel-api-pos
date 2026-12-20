<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['restaurant_id', 'order_type', 'created_at']); // the newest deliveries
            $table->index(['restaurant_id', 'customer_name']); // search by name
            $table->index(['customer_id', 'closed_at', 'split_from_order_id']); // visits, without reading the orders
            $table->dropIndex(['customer_id', 'closed_at']);
            $table->index(['restaurant_id', 'closed_at', 'status']); // completed but never paid
            $table->dropIndex(['restaurant_id', 'closed_at']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->index(['order_id', 'amount']); // what each customer spent
            $table->index(['restaurant_id', 'created_at', 'amount', 'method']); // refunds and money received
            $table->dropIndex(['restaurant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->index(['restaurant_id', 'created_at']);
            $table->dropIndex(['restaurant_id', 'created_at', 'amount', 'method']);
            $table->dropIndex(['order_id', 'amount']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['restaurant_id', 'closed_at']);
            $table->dropIndex(['restaurant_id', 'closed_at', 'status']);
            $table->index(['customer_id', 'closed_at']);
            $table->dropIndex(['customer_id', 'closed_at', 'split_from_order_id']);
            $table->dropIndex(['restaurant_id', 'customer_name']);
            $table->dropIndex(['restaurant_id', 'order_type', 'created_at']);
        });
    }
};

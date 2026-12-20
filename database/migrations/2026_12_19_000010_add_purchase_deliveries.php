<?php

use App\Support\BusinessTime;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row each time goods come in or go back. What is owed is the sum of these less the payments.
        Schema::create('purchase_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 20); // delivery or return
            $table->date('happened_on');
            $table->decimal('amount', 12, 2); // with its share of tax and discount; below zero for a return
            $table->string('reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamps();
            $table->index(['restaurant_id', 'happened_on']);
        });

        Schema::create('purchase_delivery_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_delivery_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_item_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 14, 4); // in the supplier's unit, always above zero
            $table->date('expires_on')->nullable();
        });

        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->string('idempotency_key', 64)->nullable()->unique()->after('notes');
        });

        // Until now a purchase was received in one go. The day is the restaurant's own, not UTC.
        $receivedAt = BusinessTime::sql('received_at');
        DB::statement("INSERT INTO purchase_deliveries (restaurant_id, purchase_id, created_by_user_id, type, happened_on, amount, created_at, updated_at)
            SELECT restaurant_id, id, created_by_user_id, 'delivery', DATE(COALESCE({$receivedAt}, purchase_date)), total_amount, COALESCE(received_at, created_at), COALESCE(received_at, created_at)
            FROM purchases WHERE status = 'received'");
        DB::statement('INSERT INTO purchase_delivery_items (purchase_delivery_id, purchase_item_id, quantity, expires_on)
            SELECT purchase_deliveries.id, purchase_items.id, purchase_items.quantity, purchase_items.expires_on
            FROM purchase_items JOIN purchase_deliveries ON purchase_deliveries.purchase_id = purchase_items.purchase_id');
    }

    public function down(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn('idempotency_key');
        });
        Schema::dropIfExists('purchase_delivery_items');
        Schema::dropIfExists('purchase_deliveries');
    }
};

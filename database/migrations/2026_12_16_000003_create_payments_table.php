<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method', 20);
            $table->decimal('amount', 10, 2); // negative for a refund
            $table->decimal('tendered', 10, 2)->nullable(); // cash handed over, for the change
            // How a refund splits between sales and tax. Both stay 0 for payments,
            // and for money returned before the order became a sale.
            $table->decimal('refunded_sales', 10, 2)->default(0);
            $table->decimal('refunded_tax', 10, 2)->default(0);
            $table->string('reason')->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['order_id', 'idempotency_key']);
            $table->index(['restaurant_id', 'created_at']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable();
            $table->index(['restaurant_id', 'closed_at']);
        });

        // Until now an order counted as paid when it was completed and had a payment
        // method. Its last change was that payment, so updated_at is the payment time.
        // orders.payment_method is kept for now and is no longer read or written.
        $paid = fn () => DB::table('orders')->where('status', 'completed')->whereNotNull('payment_method');
        $paidAt = DB::raw('COALESCE(updated_at, created_at)');

        DB::table('payments')->insertUsing(
            ['restaurant_id', 'order_id', 'method', 'amount', 'created_at'],
            $paid()->where('total_amount', '>', 0)->select('restaurant_id', 'id', 'payment_method', 'total_amount', $paidAt),
        );
        $paid()->update(['closed_at' => $paidAt]);
    }

    // Keeps the payment method of each paid order, but loses refunds and split payments.
    public function down(): void
    {
        DB::table('orders')->whereNotNull('closed_at')->whereNull('payment_method')->update([
            'payment_method' => DB::raw("COALESCE((SELECT method FROM payments WHERE payments.order_id = orders.id AND amount > 0 ORDER BY id LIMIT 1), 'cash')"),
        ]);

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['restaurant_id', 'closed_at']);
            $table->dropColumn('closed_at');
        });

        Schema::dropIfExists('payments');
    }
};

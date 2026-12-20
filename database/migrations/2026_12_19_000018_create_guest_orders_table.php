<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('table_id')->constrained('tables')->cascadeOnDelete();
            $table->string('status', 10)->default('waiting'); // waiting, accepted or declined
            $table->string('customer_name', 60)->nullable();
            $table->string('notes', 300)->nullable();
            $table->json('items'); // what to order, checked against the menu again when accepted
            $table->json('lines'); // what the guest saw, for reading only
            $table->decimal('total_amount', 10, 2);
            $table->string('idempotency_key', 64);
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('handled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->string('decline_reason')->nullable();
            $table->timestamps();

            $table->unique(['restaurant_id', 'idempotency_key']);
            $table->index(['restaurant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_orders');
    }
};

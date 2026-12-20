<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A cart put aside before it is ordered. Not an order yet: no number, stock,
    // kitchen ticket or money, so it stays out of every report.
    public function up(): void
    {
        Schema::create('held_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('table_id')->nullable()->constrained()->nullOnDelete();
            $table->string('customer_name')->nullable();
            $table->string('notes', 1000)->nullable();
            $table->json('items');
            $table->string('idempotency_key', 64);
            $table->timestamps();

            $table->unique(['restaurant_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_orders');
    }
};

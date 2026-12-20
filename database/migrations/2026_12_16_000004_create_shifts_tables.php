<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('opened_at')->nullable();
            $table->decimal('opening_cash', 10, 2);
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // Fixed at closing.
            $table->decimal('expected_cash', 10, 2)->nullable();
            $table->decimal('counted_cash', 10, 2)->nullable();
            $table->decimal('difference', 10, 2)->nullable();
            $table->string('notes', 1000)->nullable();

            $table->index(['restaurant_id', 'closed_at']);
            $table->index(['user_id', 'closed_at']);
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 10);
            $table->decimal('amount', 10, 2); // negative when cash leaves the drawer
            $table->string('reason');
            $table->string('idempotency_key', 64);
            $table->timestamp('created_at')->nullable();

            $table->unique(['shift_id', 'idempotency_key']);
        });

        // Empty for payments taken before shifts existed, and for card or online
        // payments taken with no drawer open.
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('shift_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->dropConstrainedForeignId('shift_id'));
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('shifts');
    }
};

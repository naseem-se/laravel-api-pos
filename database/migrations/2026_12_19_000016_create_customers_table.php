<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone', 30);
            $table->string('phone_key', 15); // the number without spaces, leading zeros and country code
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['restaurant_id', 'phone_key']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable();
            $table->index(['customer_id', 'closed_at']);
            $table->foreign('customer_id')->references('id')->on('customers')->nullOnDelete();
        });
        Schema::table('held_orders', function (Blueprint $table) {
            $table->string('customer_phone', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('held_orders', fn (Blueprint $table) => $table->dropColumn('customer_phone'));
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
            $table->dropIndex(['customer_id', 'closed_at']);
            $table->dropColumn('customer_id');
        });
        Schema::dropIfExists('customers');
    }
};

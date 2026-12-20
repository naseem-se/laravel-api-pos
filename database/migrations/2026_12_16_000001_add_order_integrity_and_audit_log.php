<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('idempotency_key', 64)->nullable();
            $table->unique(['restaurant_id', 'idempotency_key']);
            $table->string('discount_reason')->nullable();
            $table->foreignId('discounted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });

        // No foreign keys: the order must outlive the menu option it was sold with.
        Schema::table('order_item_modifiers', function (Blueprint $table) {
            $table->unsignedBigInteger('group_id')->nullable();
            $table->unsignedBigInteger('option_id')->nullable();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 60);
            $table->string('subject_type', 60);
            $table->unsignedBigInteger('subject_id');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();

            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');

        Schema::table('order_item_modifiers', function (Blueprint $table) {
            $table->dropColumn(['group_id', 'option_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('discounted_by_user_id');
            $table->dropUnique(['restaurant_id', 'idempotency_key']);
            $table->dropColumn(['idempotency_key', 'discount_reason']);
        });
    }
};

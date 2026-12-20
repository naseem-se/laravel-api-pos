<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 100);
            $table->string('description');
            $table->string('vendor')->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('payment_method', 30);
            $table->text('notes')->nullable();
            $table->string('frequency', 20); // weekly, monthly or yearly
            $table->date('starts_on'); // dates are counted from here, so the 31st stays the 31st after February
            $table->date('next_on');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('expense_schedule_id')->nullable()->after('created_by_user_id')->constrained()->nullOnDelete();
            $table->date('scheduled_for')->nullable()->after('expense_schedule_id');
            $table->string('receipt_path')->nullable()->after('reference');
            $table->string('void_reason')->nullable()->after('voided_by_user_id');
            $table->unique(['expense_schedule_id', 'scheduled_for']);
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropForeign(['expense_schedule_id']);
            $table->dropUnique(['expense_schedule_id', 'scheduled_for']);
            $table->dropColumn(['expense_schedule_id', 'scheduled_for', 'receipt_path', 'void_reason']);
        });
        Schema::dropIfExists('expense_schedules');
    }
};

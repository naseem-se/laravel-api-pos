<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tables', function (Blueprint $table) {
            $table->enum('status', ['available', 'occupied', 'reserved', 'cleaning'])->default('available')->change();
            $table->string('reserved_for', 120)->nullable();
            $table->string('area', 60)->nullable();
            $table->unsignedTinyInteger('pos_x')->nullable();
            $table->unsignedTinyInteger('pos_y')->nullable();
            $table->foreignId('joined_to_id')->nullable()->constrained('tables')->nullOnDelete();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('split_from_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('merged_into_order_id')->nullable()->constrained('orders')->nullOnDelete();
            // Finds, and locks, only the open orders of a table and not years of old ones.
            $table->index(['table_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['table_id', 'status']);
            $table->dropConstrainedForeignId('split_from_order_id');
            $table->dropConstrainedForeignId('merged_into_order_id');
        });

        DB::table('tables')->where('status', 'cleaning')->update(['status' => 'available']);
        Schema::table('tables', function (Blueprint $table) {
            $table->dropConstrainedForeignId('joined_to_id');
            $table->dropColumn(['reserved_for', 'area', 'pos_x', 'pos_y']);
            $table->enum('status', ['available', 'occupied', 'reserved'])->default('available')->change();
        });
    }
};

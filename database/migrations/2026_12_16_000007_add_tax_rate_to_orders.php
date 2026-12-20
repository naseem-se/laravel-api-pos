<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // The rate when the order was placed. Empty on orders from before this existed.
            $table->decimal('tax_rate_percent', 7, 4)->nullable()->after('subtotal_amount');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('tax_rate_percent'));
    }
};

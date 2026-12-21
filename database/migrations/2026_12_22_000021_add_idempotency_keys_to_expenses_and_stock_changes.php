<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A double click or a retry saves an expense or a stock change once.
return new class extends Migration
{
    public function up(): void
    {
        foreach (['expenses', 'inventory_transactions'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('idempotency_key', 64)->nullable()->unique();
            });
        }
    }

    public function down(): void
    {
        foreach (['expenses', 'inventory_transactions'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['idempotency_key']);
                $table->dropColumn('idempotency_key');
            });
        }
    }
};

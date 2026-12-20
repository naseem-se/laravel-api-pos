<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['menu_categories', 'menu_items'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->json('serve_days')->nullable(); // 1 is Monday; empty: every day
                $table->string('serve_from', 5)->nullable();
                $table->string('serve_to', 5)->nullable();
            });
        }

        // A dish with rows here is a combo.
        Schema::create('combo_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('combo_id')->constrained('menu_items')->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained('menu_items')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->timestamps();
        });

        // A combo as it was sold. Its dishes are ordinary order lines that point here.
        Schema::create('order_combos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->unsignedInteger('quantity');
            $table->timestamps();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('order_combo_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('combo_item_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('combo_item_id');
            $table->dropConstrainedForeignId('order_combo_id');
        });
        Schema::dropIfExists('order_combos');
        Schema::dropIfExists('combo_items');
        foreach (['menu_categories', 'menu_items'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['serve_days', 'serve_from', 'serve_to']));
        }
    }
};

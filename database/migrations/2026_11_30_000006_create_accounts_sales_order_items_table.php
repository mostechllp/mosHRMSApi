<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('accounts_sales_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('accounts_sales_orders')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('accounts_items')->nullOnDelete();

            $table->string('item_name', 255);
            $table->text('description')->nullable();
            $table->decimal('quantity', 12, 2)->default(1.00);
            $table->decimal('rate', 15, 2)->default(0.00);
            $table->string('currency', 20)->default('INR');
            $table->decimal('gst_percent', 5, 2)->default(0.00);
            $table->decimal('gst_amount', 15, 2)->default(0.00);
            $table->decimal('amount', 15, 2)->default(0.00);
            $table->unsignedInteger('sort_order')->default(0);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_sales_order_items');
    }
};

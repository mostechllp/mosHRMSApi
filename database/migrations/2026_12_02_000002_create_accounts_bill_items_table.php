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
        Schema::create('accounts_bill_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained('accounts_bills')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('accounts_items')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();

            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->string('account', 150)->nullable();
            $table->string('customer', 255)->nullable();
            $table->decimal('qty', 15, 2)->default(1.00);
            $table->decimal('rate', 15, 2)->default(0.00);
            $table->decimal('discount', 5, 2)->default(0.00);
            $table->string('currency', 20)->default('INR');
            $table->decimal('tax', 5, 2)->default(0.00);
            $table->decimal('tax_amount', 15, 2)->default(0.00);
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
        Schema::dropIfExists('accounts_bill_items');
    }
};

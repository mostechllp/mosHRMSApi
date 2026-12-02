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
        Schema::create('accounts_expense_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->constrained('accounts_expenses')->cascadeOnDelete();

            $table->string('expense_account', 150);
            $table->text('description')->nullable();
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
        Schema::dropIfExists('accounts_expense_items');
    }
};

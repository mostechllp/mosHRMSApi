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
        Schema::create('accounts_currency_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            $table->date('adjustment_date');
            $table->string('base_currency', 10)->default('INR');
            $table->string('currency_code', 10);
            $table->string('currency_name', 100);
            $table->decimal('exchange_rate', 18, 6);
            $table->decimal('gain_loss', 15, 2)->default(0.00);
            $table->text('notes');

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'currency_code', 'adjustment_date'], 'aca_company_curr_date_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_currency_adjustments');
    }
};

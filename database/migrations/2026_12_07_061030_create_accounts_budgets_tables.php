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
        Schema::create('accounts_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            $table->string('name', 150);
            $table->string('fiscal_year', 50);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('budget_period', 20)->default('monthly'); // monthly | quarterly | half_yearly | yearly
            $table->boolean('include_balance_sheet')->default(false);
            $table->string('currency_code', 10)->default('INR');

            $table->decimal('total_income', 15, 2)->default(0.00);
            $table->decimal('total_expense', 15, 2)->default(0.00);
            $table->decimal('net_profit_loss', 15, 2)->default(0.00);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'fiscal_year'], 'ab_company_fy_idx');
            $table->index(['company_id', 'budget_period'], 'ab_company_period_idx');
        });

        Schema::create('accounts_budget_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_id')
                ->constrained('accounts_budgets')
                ->cascadeOnDelete();

            $table->foreignId('account_id')
                ->nullable()
                ->constrained('accounts_chart_of_accounts')
                ->nullOnDelete();
            $table->string('account_name', 255);
            $table->string('account_type', 100);
            $table->string('account_category', 50); // income | expense | asset | liability | equity
            $table->string('section_key', 40); // income | otherIncome | cogs | expense | otherExpense | asset | liability | equity

            $table->json('period_amounts');
            $table->decimal('total_amount', 15, 2)->default(0.00);
            $table->timestamps();

            $table->index(['budget_id', 'section_key'], 'abl_budget_section_idx');
            $table->index('account_id', 'abl_account_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_budget_lines');
        Schema::dropIfExists('accounts_budgets');
    }
};

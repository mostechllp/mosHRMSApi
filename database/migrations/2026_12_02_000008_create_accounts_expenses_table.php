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
        Schema::create('accounts_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Relations
            $table->foreignId('vendor_id')->nullable()->constrained('accounts_vendors')->nullOnDelete();
            $table->string('vendor_name', 255)->nullable();
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();
            $table->string('customer_name', 255)->nullable();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('employee_name', 255)->nullable();

            // Core Expense Fields
            $table->string('expense_type', 30)->default('standard'); // standard | mileage
            $table->date('expense_date');
            $table->string('expense_account', 150);
            $table->string('paid_through', 150)->nullable();
            $table->decimal('amount', 15, 2)->default(0.00);
            $table->string('currency', 20)->default('INR');
            $table->string('invoice_number', 100)->nullable();
            $table->string('project', 255)->nullable();
            $table->boolean('is_billable')->default(false);
            $table->string('status', 50)->default('Paid'); // Paid | Draft | Unbilled | Invoiced
            $table->text('notes')->nullable();

            // Mileage-specific Fields
            $table->string('mileage_calculation_method', 30)->nullable(); // distance | odometer
            $table->decimal('distance', 10, 2)->nullable();
            $table->decimal('rate_per_km', 10, 2)->nullable();

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'expense_date']);
            $table->index(['company_id', 'is_billable']);
            $table->index(['company_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_expenses');
    }
};

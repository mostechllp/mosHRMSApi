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
        Schema::create('accounts_recurring_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Relations
            $table->foreignId('vendor_id')->nullable()->constrained('accounts_vendors')->nullOnDelete();
            $table->string('vendor_name', 255)->nullable();
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();
            $table->string('customer_name', 255)->nullable();

            // Profile & Schedule
            $table->string('profile_name', 255);
            $table->string('repeat_every', 50)->default('Week'); // Day, Week, Month, Year
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->boolean('never_expires')->default(true);
            $table->date('next_expense_date')->nullable();
            $table->timestamp('last_generated_at')->nullable();

            // Expense Details
            $table->string('expense_account', 150);
            $table->string('paid_through', 150)->nullable();
            $table->decimal('amount', 15, 2)->default(0.00);
            $table->string('currency', 20)->default('INR');
            $table->boolean('is_billable')->default(false);
            $table->string('status', 50)->default('Active'); // Active, Stopped, Draft
            $table->text('notes')->nullable();

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'next_expense_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_recurring_expenses');
    }
};

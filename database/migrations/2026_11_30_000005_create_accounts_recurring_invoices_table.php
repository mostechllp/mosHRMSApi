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
        Schema::create('accounts_recurring_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Customer & Profile
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();
            $table->string('customer_name', 255);
            $table->string('customer_email', 255)->nullable();
            $table->string('profile_name', 255);
            $table->string('order_number', 100)->nullable();
            $table->text('subject')->nullable();

            // Schedule
            $table->string('repeat_every', 30)->default('Week'); // Week, Month, Year
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->boolean('never_expires')->default(true);
            $table->date('next_invoice_date')->nullable();
            $table->timestamp('last_generated_at')->nullable();

            // Terms & Salesperson
            $table->string('payment_terms', 100)->default('Due on Receipt');
            $table->string('accounts_receivable', 150)->default('Accounts Receivable');
            $table->foreignId('salesperson_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('salesperson', 255)->nullable();

            // Status & Currency
            $table->string('status', 50)->default('Active'); // Active, Stopped, Expired, Draft
            $table->string('currency', 20)->default('INR');

            // Totals & Discounts
            $table->decimal('subtotal', 15, 2)->default(0.00);
            $table->decimal('discount', 15, 2)->default(0.00);
            $table->string('discount_type', 20)->default('percentage'); // percentage | amount
            $table->decimal('discount_amount', 15, 2)->default(0.00);
            $table->decimal('tax_total', 15, 2)->default(0.00);
            $table->decimal('adjustment', 15, 2)->default(0.00);
            $table->decimal('total', 15, 2)->default(0.00);

            // Notes & Terms
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'next_invoice_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_recurring_invoices');
    }
};

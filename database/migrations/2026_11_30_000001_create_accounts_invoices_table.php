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
        Schema::create('accounts_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Customer & Details
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();
            $table->string('customer_name', 255);
            $table->string('customer_email', 255)->nullable();
            $table->string('invoice_number', 100);
            $table->string('order_number', 100)->nullable();
            $table->text('subject')->nullable();

            // Dates & Terms
            $table->date('invoice_date');
            $table->date('due_date')->nullable();
            $table->string('payment_terms', 100)->default('Due on Receipt');
            $table->string('accounts_receivable', 150)->default('Accounts Receivable');

            // Salesperson
            $table->foreignId('salesperson_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('salesperson', 255)->nullable();

            // Status & Currency
            $table->string('status', 50)->default('Draft'); // Draft, Sent, Unpaid, Overdue, Partially Paid, Paid
            $table->string('currency', 20)->default('INR');

            // Totals & Discounts
            $table->decimal('subtotal', 15, 2)->default(0.00);
            $table->decimal('discount', 15, 2)->default(0.00);
            $table->string('discount_type', 20)->default('percentage'); // percentage | amount
            $table->decimal('discount_amount', 15, 2)->default(0.00);
            $table->decimal('tax_total', 15, 2)->default(0.00);
            $table->decimal('adjustment', 15, 2)->default(0.00);
            $table->decimal('total', 15, 2)->default(0.00);
            $table->decimal('amount_paid', 15, 2)->default(0.00);
            $table->decimal('balance_due', 15, 2)->default(0.00);

            // Notes & Terms
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();

            // Tracking & Audit
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'invoice_number']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'invoice_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_invoices');
    }
};

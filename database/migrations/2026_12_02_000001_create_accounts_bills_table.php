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
        Schema::create('accounts_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Vendor & Details
            $table->foreignId('vendor_id')->nullable()->constrained('accounts_vendors')->nullOnDelete();
            $table->string('vendor_name', 255);
            $table->string('vendor_email', 255)->nullable();
            $table->string('bill_number', 100);
            $table->string('order_number', 100)->nullable();
            $table->string('subject', 250)->nullable();

            // Dates & Terms
            $table->date('bill_date');
            $table->date('due_date')->nullable();
            $table->string('payment_terms', 100)->default('Due on Receipt');
            $table->string('accounts_payable', 150)->default('Accounts Payable');

            // Status & Currency
            $table->string('status', 50)->default('Draft'); // Draft, Open, Partially Paid, Paid, Overdue, Closed
            $table->string('currency', 20)->default('INR');

            // Totals, Tax (TDS/TCS) & Adjustment
            $table->decimal('subtotal', 15, 2)->default(0.00);
            $table->decimal('discount', 15, 2)->default(0.00);
            $table->string('discount_type', 20)->default('percentage'); // percentage | amount
            $table->decimal('discount_amount', 15, 2)->default(0.00);
            $table->string('tax_type', 10)->nullable(); // TDS | TCS
            $table->string('tax_name', 100)->nullable();
            $table->decimal('tax_rate', 5, 2)->default(0.00);
            $table->decimal('tax_total', 15, 2)->default(0.00);
            $table->decimal('adjustment', 15, 2)->default(0.00);
            $table->decimal('total', 15, 2)->default(0.00);
            $table->decimal('amount_paid', 15, 2)->default(0.00);
            $table->decimal('balance_due', 15, 2)->default(0.00);

            // Notes & Terms
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'bill_number']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'bill_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_bills');
    }
};

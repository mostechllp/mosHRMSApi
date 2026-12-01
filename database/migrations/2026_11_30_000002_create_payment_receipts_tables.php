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
        Schema::create('payment_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Customer details
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();
            $table->string('customer_name', 255)->nullable();

            // Payment details
            $table->string('payment_number', 100); // Payment # * e.g. 5140
            $table->date('payment_date'); // Payment date * e.g. 30/11/2026
            $table->decimal('amount_received', 15, 2)->default(0.00); // Amount received *
            $table->string('currency', 20)->default('INR');
            $table->decimal('bank_charges', 15, 2)->default(0.00);
            $table->string('payment_mode', 100)->default('Cash'); // Cash, Cheque, Credit Card, Bank Transfer, UPI, Net Banking
            $table->string('deposit_to', 150)->default('Petty cash'); // Petty cash, Undeposited Funds, Bank accounts
            $table->string('reference_number', 150)->nullable(); // Reference # (e.g. cheque # or transaction id)
            $table->boolean('is_tds_deducted')->default(false); // TDS deducted? No / Yes, income TDS
            $table->decimal('tds_amount', 15, 2)->default(0.00);

            // Summary calculations
            $table->decimal('applied_amount', 15, 2)->default(0.00); // Applied to invoices
            $table->decimal('refunded_amount', 15, 2)->default(0.00); // Refunded
            $table->decimal('excess_amount', 15, 2)->default(0.00); // Amount in excess (unused credits)

            // Notes & attachments
            $table->text('internal_notes')->nullable(); // Internal use. Not visible to the customer.
            $table->json('attachments')->nullable(); // File paths or urls

            // Metadata & status
            $table->string('status', 50)->default('received'); // received, partially_applied, refunded, void
            $table->string('source', 50)->default('user'); // user | import

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('payment_receipt_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_receipt_id')->constrained('payment_receipts')->cascadeOnDelete();
            $table->string('invoice_number', 100); // Invoice #
            $table->date('invoice_date')->nullable(); // Date
            $table->decimal('invoice_amount', 15, 2)->default(0.00); // Invoice amount
            $table->decimal('amount_due', 15, 2)->default(0.00); // Amount due
            $table->decimal('applied_amount', 15, 2)->default(0.00); // Applied
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_receipt_invoices');
        Schema::dropIfExists('payment_receipts');
    }
};

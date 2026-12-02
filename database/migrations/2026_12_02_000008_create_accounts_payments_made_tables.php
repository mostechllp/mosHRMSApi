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
        Schema::create('accounts_payments_made', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Vendor & Payment Header
            $table->foreignId('vendor_id')->nullable()->constrained('accounts_vendors')->nullOnDelete();
            $table->string('vendor_name', 255);
            $table->string('vendor_email', 255)->nullable();

            $table->string('payment_type', 30)->default('bill_payment'); // bill_payment | vendor_advance
            $table->string('payment_number', 100);
            $table->date('payment_date');
            $table->string('reference_number', 150)->nullable();
            $table->string('currency', 20)->default('INR');
            $table->decimal('amount_paid', 15, 2)->default(0.00);
            $table->string('payment_mode', 100)->default('Cash');
            $table->string('paid_through', 150)->default('Petty cash');

            // Vendor Advance specific fields
            $table->string('tds_tax_name', 100)->nullable();
            $table->decimal('tds_rate', 5, 2)->default(0.00);
            $table->decimal('tds_amount', 15, 2)->default(0.00);
            $table->string('deposit_to', 150)->nullable();

            // Summary calculations
            $table->decimal('applied_amount', 15, 2)->default(0.00);
            $table->decimal('refunded_amount', 15, 2)->default(0.00);
            $table->decimal('excess_amount', 15, 2)->default(0.00);

            // Notes, Status & Metadata
            $table->text('internal_notes')->nullable();
            $table->string('status', 30)->default('Draft'); // Draft | Paid
            $table->string('source', 30)->default('user'); // user | import

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'payment_date']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'payment_number']);
        });

        Schema::create('accounts_payment_made_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_made_id')->constrained('accounts_payments_made')->cascadeOnDelete();
            $table->foreignId('bill_id')->nullable()->constrained('accounts_bills')->nullOnDelete();

            $table->string('bill_number', 100);
            $table->string('po_number', 100)->nullable();
            $table->date('bill_date')->nullable();
            $table->decimal('bill_amount', 15, 2)->default(0.00);
            $table->decimal('amount_due', 15, 2)->default(0.00);
            $table->date('payment_made_on')->nullable();
            $table->decimal('applied_amount', 15, 2)->default(0.00);

            $table->timestamps();

            $table->index(['payment_made_id', 'bill_id']);
        });

        Schema::create('accounts_payment_made_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_made_id')->constrained('accounts_payments_made')->cascadeOnDelete();

            $table->string('file_name', 255);
            $table->string('file_path', 500);
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);

            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_payment_made_attachments');
        Schema::dropIfExists('accounts_payment_made_bills');
        Schema::dropIfExists('accounts_payments_made');
    }
};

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
        Schema::create('accounts_vendor_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Vendor snapshot for historical resilience
            $table->foreignId('vendor_id')->nullable()->constrained('accounts_vendors')->nullOnDelete();
            $table->string('vendor_name', 255);
            $table->string('vendor_email', 255)->nullable();

            // Header details
            $table->string('credit_note_number', 100);
            $table->string('order_number', 100)->nullable();
            $table->string('subject', 250)->nullable();
            $table->date('vendor_credit_date');
            $table->string('accounts_payable', 150)->default('Accounts Payable');

            // Status & Currency
            $table->string('status', 30)->default('Draft'); // Draft | Open | Closed
            $table->string('currency', 20)->default('INR');

            // Financial Summary
            $table->decimal('subtotal', 15, 2)->default(0.00);
            $table->decimal('discount', 15, 2)->default(0.00);
            $table->string('discount_type', 20)->default('percentage'); // percentage | amount
            $table->decimal('discount_amount', 15, 2)->default(0.00);
            $table->string('tax_type', 10)->nullable(); // TDS | TCS
            $table->string('tax_name', 100)->nullable();
            $table->decimal('tax_rate', 5, 2)->default(0.00);
            $table->decimal('tax_amount', 15, 2)->default(0.00);
            $table->decimal('adjustment', 15, 2)->default(0.00);
            $table->decimal('total', 15, 2)->default(0.00);
            $table->decimal('credits_used', 15, 2)->default(0.00);
            $table->decimal('credits_remaining', 15, 2)->default(0.00);

            // Notes & Metadata
            $table->text('internal_notes')->nullable();
            $table->string('source', 30)->default('user'); // user | import

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'credit_note_number'], 'avc_company_cn_number_idx');
            $table->index(['company_id', 'status'], 'avc_company_status_idx');
            $table->index(['company_id', 'vendor_credit_date'], 'avc_company_date_idx');
            $table->index(['company_id', 'vendor_id'], 'avc_company_vendor_idx');
        });

        Schema::create('accounts_vendor_credit_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_credit_id')->constrained('accounts_vendor_credits')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('accounts_items')->nullOnDelete();

            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->string('account', 150)->nullable();
            $table->decimal('qty', 15, 2)->default(1.00);
            $table->decimal('rate', 15, 2)->default(0.00);
            $table->string('currency', 20)->default('INR');
            $table->decimal('amount', 15, 2)->default(0.00);
            $table->unsignedInteger('sort_order')->default(0);

            $table->timestamps();
        });

        Schema::create('accounts_vendor_credit_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_credit_id')->constrained('accounts_vendor_credits')->cascadeOnDelete();

            $table->string('file_name', 255);
            $table->string('file_path', 500);
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);

            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('accounts_vendor_credit_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('vendor_credit_id')->constrained('accounts_vendor_credits')->cascadeOnDelete();
            $table->foreignId('bill_id')->nullable()->constrained('accounts_bills')->nullOnDelete();

            $table->string('bill_number', 100);
            $table->date('bill_date')->nullable();
            $table->date('applied_date');
            $table->decimal('amount_applied', 15, 2)->default(0.00);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['vendor_credit_id', 'bill_id'], 'avcb_credit_bill_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_vendor_credit_bills');
        Schema::dropIfExists('accounts_vendor_credit_attachments');
        Schema::dropIfExists('accounts_vendor_credit_items');
        Schema::dropIfExists('accounts_vendor_credits');
    }
};

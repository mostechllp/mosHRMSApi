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
        Schema::create('accounts_credit_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Customer link + snapshot for historical resilience
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();
            $table->string('customer_name', 255);

            // Credit Note header fields
            $table->string('credit_note_number', 50);
            $table->string('reference_number', 100)->nullable();
            $table->string('subject', 500)->nullable();
            $table->date('credit_note_date');
            $table->string('accounts_receivable', 100)->default('Accounts Receivable');

            // Salesperson (employee link + free-text fallback snapshot)
            $table->foreignId('salesperson_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('salesperson_name', 255)->nullable();

            $table->string('currency', 20)->default('INR');

            // Financial summary
            $table->decimal('subtotal', 15, 2)->default(0.00);
            $table->string('discount_type', 20)->default('percent'); // percent | fixed
            $table->decimal('discount_value', 15, 2)->default(0.00);
            $table->decimal('discount_amount', 15, 2)->default(0.00);
            $table->decimal('gst_total', 15, 2)->default(0.00);
            $table->decimal('adjustment', 15, 2)->default(0.00); // signed (+ or -)
            $table->decimal('total', 15, 2)->default(0.00);
            $table->decimal('credits_used', 15, 2)->default(0.00);
            $table->decimal('credits_remaining', 15, 2)->default(0.00);

            // Status & Notes
            $table->string('status', 30)->default('draft'); // draft | open | closed | void
            $table->text('customer_notes')->nullable();
            $table->text('terms_and_conditions')->nullable();
            $table->string('source', 50)->default('user'); // user | import

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // Application-layer uniqueness handles deleted rows via whereNull('deleted_at').
            $table->index(['company_id', 'credit_note_number'], 'acn_company_cn_number_idx');
            $table->index(['company_id', 'status'], 'acn_company_status_idx');
            $table->index(['company_id', 'credit_note_date'], 'acn_company_date_idx');
            $table->index(['company_id', 'total'], 'acn_company_total_idx');
            $table->index(['company_id', 'credits_remaining'], 'acn_company_remaining_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_credit_notes');
    }
};

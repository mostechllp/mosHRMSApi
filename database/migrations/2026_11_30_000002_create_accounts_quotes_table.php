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
        Schema::create('accounts_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Customer link + snapshot for historical resilience
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();
            $table->string('customer_name', 255);

            // Quote header fields
            $table->string('quote_number', 50);
            $table->string('reference_number', 100)->nullable();
            $table->date('quote_date');
            $table->date('expiry_date')->nullable();
            $table->string('currency', 20)->default('INR');

            // Financial summary
            $table->decimal('subtotal', 15, 2)->default(0.00);
            $table->string('discount_type', 20)->default('fixed'); // fixed | percent
            $table->decimal('discount_value', 15, 2)->default(0.00);
            $table->decimal('discount_amount', 15, 2)->default(0.00);
            $table->decimal('gst_total', 15, 2)->default(0.00);
            $table->decimal('adjustment', 15, 2)->default(0.00); // signed (+ or -)
            $table->decimal('total', 15, 2)->default(0.00);

            // Status & Notes
            $table->string('status', 30)->default('draft'); // draft | sent | accepted | declined | expired
            $table->text('customer_notes')->nullable();
            $table->text('terms_and_conditions')->nullable();
            $table->string('source', 50)->default('user'); // user | import

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // Application-layer uniqueness handles deleted rows via whereNull('deleted_at').
            $table->index(['company_id', 'quote_number'], 'aq_company_quote_number_idx');
            $table->index(['company_id', 'status'], 'aq_company_status_idx');
            $table->index(['company_id', 'quote_date'], 'aq_company_date_idx');
            $table->index(['company_id', 'total'], 'aq_company_total_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_quotes');
    }
};

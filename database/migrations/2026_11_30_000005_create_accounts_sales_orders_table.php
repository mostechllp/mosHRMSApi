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
        Schema::create('accounts_sales_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Customer link + snapshot for historical resilience
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();
            $table->string('customer_name', 255);

            // Optional link back to a Quote
            $table->foreignId('quote_id')->nullable()->constrained('accounts_quotes')->nullOnDelete();

            // Sales Order header fields
            $table->string('sales_order_number', 50);
            $table->string('reference_number', 100)->nullable();
            $table->date('order_date');
            $table->date('shipment_date')->nullable();
            $table->string('payment_terms', 100)->default('Due on receipt');
            $table->string('delivery_method', 150)->nullable();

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

            // Status & Notes
            $table->string('status', 30)->default('draft'); // draft | confirmed | invoiced
            $table->text('customer_notes')->nullable();
            $table->text('terms_and_conditions')->nullable();
            $table->string('source', 50)->default('user'); // user | import

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'sales_order_number'], 'aso_company_so_number_unique');
            $table->index(['company_id', 'status'], 'aso_company_status_idx');
            $table->index(['company_id', 'order_date'], 'aso_company_order_date_idx');
            $table->index(['company_id', 'shipment_date'], 'aso_company_shipment_date_idx');
            $table->index(['company_id', 'total'], 'aso_company_total_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_sales_orders');
    }
};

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
        Schema::create('accounts_purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Vendor & Details
            $table->foreignId('vendor_id')->nullable()->constrained('accounts_vendors')->nullOnDelete();
            $table->string('vendor_name', 255);
            $table->string('vendor_email', 255)->nullable();
            $table->text('delivery_address');
            $table->string('po_number', 100);
            $table->string('reference_number', 100)->nullable();

            // Dates, Terms & Shipment
            $table->date('po_date');
            $table->date('delivery_date')->nullable();
            $table->string('payment_terms', 100)->default('Due on receipt');
            $table->string('shipment_preference', 150)->nullable();

            // Status, Source & Currency
            $table->string('status', 50)->default('Draft'); // Draft, Issued, Received, Billed, Closed, Cancelled
            $table->string('currency', 20)->default('INR');
            $table->string('source', 50)->default('user'); // user | import

            // Totals, Discount, Tax (TDS/TCS) & Adjustment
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

            // Notes & Terms
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'po_number']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'po_date']);
        });

        Schema::create('accounts_purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('accounts_purchase_orders')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('accounts_items')->nullOnDelete();

            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->string('account', 150)->nullable();
            $table->decimal('qty', 15, 2)->default(1.00);
            $table->decimal('rate', 15, 2)->default(0.00);
            $table->decimal('discount', 5, 2)->default(0.00);
            $table->string('currency', 20)->default('INR');
            $table->decimal('tax', 5, 2)->default(0.00);
            $table->decimal('tax_amount', 15, 2)->default(0.00);
            $table->decimal('amount', 15, 2)->default(0.00);
            $table->unsignedInteger('sort_order')->default(0);

            $table->timestamps();
        });

        Schema::create('accounts_purchase_order_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('accounts_purchase_orders')->cascadeOnDelete();
            $table->string('file_name', 255);
            $table->string('file_path', 500);
            $table->string('mime_type', 100)->nullable();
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
        Schema::dropIfExists('accounts_purchase_order_attachments');
        Schema::dropIfExists('accounts_purchase_order_items');
        Schema::dropIfExists('accounts_purchase_orders');
    }
};

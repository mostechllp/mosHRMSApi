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
        Schema::create('delivery_challans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Customer & details
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();
            $table->string('customer_name', 255)->nullable(); // Fallback / snapshot
            $table->string('challan_number', 100); // Challan # * e.g. DC-5486
            $table->date('challan_date'); // Challan date *
            $table->string('challan_type', 100)->default('Job work'); // Job work, Supply on approval, Others, etc.
            $table->text('subject')->nullable(); // Subject

            // Notes & terms
            $table->text('customer_notes')->nullable(); // Thanks for your business.
            $table->text('terms_and_conditions')->nullable(); // Goods once sold will not be taken back.

            // Summary
            $table->decimal('subtotal', 15, 2)->default(0.00);
            $table->decimal('gst_amount', 15, 2)->default(0.00);
            $table->decimal('total', 15, 2)->default(0.00);
            $table->string('currency', 20)->default('INR');

            // Metadata & Status
            $table->string('status', 50)->default('draft'); // draft, sent, delivered, cancelled
            $table->string('source', 50)->default('user'); // user | import

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('delivery_challan_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_challan_id')->constrained('delivery_challans')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('accounts_items')->nullOnDelete();
            $table->string('item_name', 255);
            $table->text('description')->nullable();
            $table->decimal('quantity', 15, 2)->default(1.00);
            $table->decimal('rate', 15, 2)->default(0.00);
            $table->string('currency', 20)->default('INR');
            $table->decimal('gst_rate', 5, 2)->default(0.00); // e.g. 18, 12, 5, 0 (%)
            $table->decimal('gst_amount', 15, 2)->default(0.00);
            $table->decimal('amount', 15, 2)->default(0.00); // (qty * rate) + gst_amount
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_challan_items');
        Schema::dropIfExists('delivery_challans');
    }
};

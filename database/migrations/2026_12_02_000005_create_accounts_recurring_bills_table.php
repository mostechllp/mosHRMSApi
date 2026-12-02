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
        Schema::create('accounts_recurring_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Vendor & Profile
            $table->foreignId('vendor_id')->nullable()->constrained('accounts_vendors')->nullOnDelete();
            $table->string('vendor_name', 255);
            $table->string('vendor_email', 255)->nullable();
            $table->string('profile_name', 255);

            // Schedule
            $table->string('repeat_every', 50)->default('Week'); // Day, Week, Month, Year
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->boolean('never_expires')->default(true);
            $table->date('next_bill_date')->nullable();
            $table->timestamp('last_generated_at')->nullable();

            // Accounting & Terms
            $table->string('accounts_payable', 150)->default('Accounts Payable');
            $table->string('payment_terms', 100)->default('Due on Receipt');
            $table->string('status', 50)->default('Active'); // Active, Stopped, Draft
            $table->string('currency', 20)->default('INR');

            // Totals
            $table->decimal('subtotal', 15, 2)->default(0.00);
            $table->decimal('discount', 15, 2)->default(0.00);
            $table->string('discount_type', 20)->default('percentage');
            $table->decimal('discount_amount', 15, 2)->default(0.00);
            $table->decimal('tax_total', 15, 2)->default(0.00);
            $table->decimal('adjustment', 15, 2)->default(0.00);
            $table->decimal('total', 15, 2)->default(0.00);

            // Notes
            $table->text('notes')->nullable();

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'next_bill_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_recurring_bills');
    }
};

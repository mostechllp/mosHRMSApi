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
        Schema::create('accounts_renewal_failures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('recurring_invoice_id')->nullable()->constrained('accounts_recurring_invoices')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();

            $table->string('customer_name', 255);
            $table->string('customer_email', 255)->nullable();
            $table->string('profile_name', 255);
            $table->text('error_message');
            $table->string('error_code', 100)->nullable();
            $table->timestamp('user_notified_on')->nullable();
            $table->date('renewal_date');
            $table->decimal('amount', 15, 2)->default(0.00);
            $table->string('currency', 20)->default('INR');
            $table->string('status', 30)->default('unresolved'); // unresolved | retrying | resolved
            $table->timestamp('resolved_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'renewal_date'], 'arf_company_renewal_idx');
            $table->index(['company_id', 'status'], 'arf_company_status_idx');
            $table->index(['recurring_invoice_id', 'renewal_date', 'status'], 'arf_profile_renewal_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_renewal_failures');
    }
};

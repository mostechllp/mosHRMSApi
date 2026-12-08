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
        Schema::create('accounts_payments_received', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            $table->string('payment_number', 60);
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();
            $table->string('customer_name', 255);
            $table->string('customer_email', 255)->nullable();

            $table->date('payment_date');
            $table->string('payment_mode', 60)->default('Cash'); // Cash | Bank Transfer | Cheque | Credit Card | UPI | Online
            $table->foreignId('deposit_account_id')->nullable()->constrained('accounts_chart_of_accounts')->nullOnDelete();
            $table->string('deposit_to', 150)->default('Petty Cash');

            $table->string('reference_number', 100)->nullable();
            $table->string('invoice_number', 100)->nullable();

            $table->string('currency_code', 10)->default('INR');
            $table->decimal('exchange_rate', 18, 6)->default(1.000000);
            $table->decimal('amount_received', 15, 2)->default(0.00);
            $table->decimal('base_amount', 15, 2)->default(0.00);
            $table->decimal('unused_amount', 15, 2)->default(0.00);
            $table->decimal('bank_charges', 15, 2)->default(0.00);

            $table->boolean('tds_deducted')->default(false);
            $table->decimal('tds_amount', 15, 2)->default(0.00);

            $table->string('status', 20)->default('paid'); // draft | paid | void
            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'payment_date'], 'apr_company_date_idx');
            $table->index(['company_id', 'customer_id'], 'apr_company_customer_idx');
            $table->index(['company_id', 'payment_mode'], 'apr_company_mode_idx');
            $table->index(['company_id', 'status'], 'apr_company_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_payments_received');
    }
};

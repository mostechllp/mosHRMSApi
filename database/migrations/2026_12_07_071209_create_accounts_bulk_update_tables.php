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
        Schema::create('accounts_bulk_update_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            $table->foreignId('source_account_id')
                ->nullable()
                ->constrained('accounts_chart_of_accounts')
                ->nullOnDelete();
            $table->string('source_account_name', 255);

            $table->foreignId('destination_account_id')
                ->nullable()
                ->constrained('accounts_chart_of_accounts')
                ->nullOnDelete();
            $table->string('destination_account_name', 255);

            $table->json('filters')->nullable();
            $table->unsignedInteger('affected_count')->default(0);
            $table->decimal('total_amount', 15, 2)->default(0.00);
            $table->string('status', 20)->default('completed');

            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'created_at'], 'abul_company_created_idx');
        });

        Schema::create('accounts_bulk_update_log_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bulk_update_log_id')
                ->constrained('accounts_bulk_update_logs')
                ->cascadeOnDelete();

            $table->string('transaction_type', 40); // manual_journal | invoice | bill | expense | credit_note | vendor_credit | purchase_order
            $table->unsignedBigInteger('transaction_id');
            $table->unsignedBigInteger('line_id')->nullable();
            $table->string('transaction_number', 80)->nullable();
            $table->date('transaction_date')->nullable();
            $table->string('contact_name', 255)->nullable();
            $table->decimal('amount', 15, 2)->default(0.00);
            $table->decimal('base_debit', 15, 2)->default(0.00);
            $table->decimal('base_credit', 15, 2)->default(0.00);
            $table->timestamps();

            $table->index(['bulk_update_log_id', 'transaction_type'], 'abuli_log_type_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_bulk_update_log_items');
        Schema::dropIfExists('accounts_bulk_update_logs');
    }
};

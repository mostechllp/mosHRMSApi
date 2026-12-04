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
        Schema::create('accounts_bank_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('bank_account_id')->constrained('accounts_bank_accounts')->cascadeOnDelete();
            $table->foreignId('document_id')->nullable()->constrained('accounts_documents')->nullOnDelete();

            $table->date('transaction_date');
            $table->string('description', 500)->nullable();
            $table->string('reference_number', 100)->nullable();
            $table->string('transaction_type', 20)->default('debit'); // debit | credit
            $table->decimal('amount', 15, 2);
            $table->decimal('running_balance', 15, 2)->nullable();
            $table->string('currency', 20)->default('INR');
            $table->string('status', 30)->default('uncategorized'); // uncategorized | matched | categorized | excluded

            $table->string('matched_type', 150)->nullable();
            $table->unsignedBigInteger('matched_id')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'bank_account_id', 'transaction_date'], 'accounts_bank_txn_lookup_idx');
            $table->index(['document_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_bank_transactions');
    }
};

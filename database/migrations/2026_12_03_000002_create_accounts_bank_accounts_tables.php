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
        Schema::create('accounts_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Account details
            $table->string('account_type', 30)->default('bank'); // bank | credit_card
            $table->string('account_name', 255);
            $table->string('account_code', 100)->nullable();
            $table->string('currency', 20)->default('INR');
            $table->string('account_number', 100)->nullable();

            // Bank information
            $table->string('bank_name', 255)->nullable();
            $table->string('ifsc', 20)->nullable();

            // Access & notes
            $table->string('description', 500)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_active')->default(true);

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'account_type']);
            $table->index(['company_id', 'is_primary']);
        });

        Schema::create('accounts_bank_account_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained('accounts_bank_accounts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['bank_account_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_bank_account_users');
        Schema::dropIfExists('accounts_bank_accounts');
    }
};

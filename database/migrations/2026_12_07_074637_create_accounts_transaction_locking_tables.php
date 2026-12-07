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
        Schema::create('accounts_transaction_locks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            $table->string('module', 30); // sales | purchases | banking | accountant
            $table->boolean('is_locked')->default(false);
            $table->date('lock_date')->nullable();
            $table->text('reason')->nullable();

            // Partial unlock window within a locked period
            $table->date('partial_unlock_from')->nullable();
            $table->date('partial_unlock_to')->nullable();
            $table->text('partial_unlock_reason')->nullable();

            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'module'], 'atl_company_module_unique');
        });

        Schema::create('accounts_transaction_lock_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            $table->string('lock_mode', 20)->default('individual'); // individual | all
            $table->boolean('restrict_negative_stock')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('company_id', 'atls_company_unique');
        });

        Schema::create('accounts_transaction_lock_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            $table->string('module', 30); // all | sales | purchases | banking | accountant
            $table->string('action', 40); // locked | edited | unlocked | partial_unlocked | partial_unlock_cancelled | settings_updated
            $table->date('lock_date')->nullable();
            $table->date('previous_lock_date')->nullable();
            $table->date('partial_unlock_from')->nullable();
            $table->date('partial_unlock_to')->nullable();
            $table->text('reason')->nullable();

            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'created_at'], 'atll_company_created_idx');
            $table->index(['company_id', 'module'], 'atll_company_module_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_transaction_lock_logs');
        Schema::dropIfExists('accounts_transaction_lock_settings');
        Schema::dropIfExists('accounts_transaction_locks');
    }
};

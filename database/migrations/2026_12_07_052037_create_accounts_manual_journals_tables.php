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
        Schema::create('accounts_manual_journals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            $table->string('journal_number', 60);
            $table->date('journal_date');
            $table->date('reverse_date')->nullable();
            $table->boolean('publish_reverse_only')->default(false);

            $table->foreignId('reversed_from_id')
                ->nullable()
                ->constrained('accounts_manual_journals')
                ->nullOnDelete();
            $table->foreignId('reverse_journal_id')
                ->nullable()
                ->constrained('accounts_manual_journals')
                ->nullOnDelete();

            $table->string('reference_number', 100)->nullable();
            $table->text('notes');
            $table->string('reporting_method', 40)->default('Accrual and Cash'); // Accrual and Cash | Accrual Only | Cash Only

            $table->string('currency_code', 10)->default('INR');
            $table->string('currency_label', 100)->default('INR- Indian Rupee');
            $table->decimal('exchange_rate', 18, 6)->default(1.000000);

            $table->decimal('sub_total', 15, 2)->default(0.00);
            $table->decimal('total_debit', 15, 2)->default(0.00);
            $table->decimal('total_credit', 15, 2)->default(0.00);
            $table->decimal('total', 15, 2)->default(0.00);
            $table->decimal('base_total', 15, 2)->default(0.00);

            $table->string('status', 20)->default('draft'); // draft | published
            $table->timestamp('published_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'journal_date'], 'amj_company_date_idx');
            $table->index(['company_id', 'status'], 'amj_company_status_idx');
            $table->index(['company_id', 'journal_number'], 'amj_company_number_idx');
        });

        Schema::create('accounts_manual_journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_id')
                ->constrained('accounts_manual_journals')
                ->cascadeOnDelete();

            $table->unsignedSmallInteger('line_order')->default(0);
            $table->foreignId('account_id')
                ->nullable()
                ->constrained('accounts_chart_of_accounts')
                ->nullOnDelete();
            $table->string('account_name', 255);
            $table->text('description')->nullable();

            $table->string('contact_type', 20)->nullable(); // customer | vendor | other
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('contact_name', 255)->nullable();

            $table->decimal('debit', 15, 2)->default(0.00);
            $table->decimal('credit', 15, 2)->default(0.00);
            $table->decimal('base_debit', 15, 2)->default(0.00);
            $table->decimal('base_credit', 15, 2)->default(0.00);

            $table->timestamps();

            $table->index(['journal_id', 'line_order'], 'amjl_journal_order_idx');
            $table->index('account_id', 'amjl_account_idx');
        });

        Schema::create('accounts_manual_journal_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_id')
                ->constrained('accounts_manual_journals')
                ->cascadeOnDelete();

            $table->string('file_name', 255);
            $table->string('file_path', 500);
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('journal_id', 'amja_journal_idx');
        });

        Schema::create('accounts_manual_journal_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_id')
                ->constrained('accounts_manual_journals')
                ->cascadeOnDelete();

            $table->string('action', 40);
            $table->string('description', 500);
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['journal_id', 'created_at'], 'amjal_journal_created_idx');
        });

        Schema::create('accounts_manual_journal_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            $table->boolean('auto_generate')->default(true);
            $table->string('prefix', 30)->default('');
            $table->unsignedBigInteger('next_number')->default(1);
            $table->unsignedTinyInteger('padding')->default(0);
            $table->boolean('restart_fiscal_year')->default(false);

            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('company_id', 'amjs_company_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_manual_journal_settings');
        Schema::dropIfExists('accounts_manual_journal_activity_logs');
        Schema::dropIfExists('accounts_manual_journal_attachments');
        Schema::dropIfExists('accounts_manual_journal_lines');
        Schema::dropIfExists('accounts_manual_journals');
    }
};

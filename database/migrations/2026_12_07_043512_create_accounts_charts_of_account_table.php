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
        Schema::create('accounts_chart_of_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            $table->string('account_name', 255);
            $table->string('account_code', 50)->nullable();
            $table->string('account_type', 100);
            $table->string('account_category', 50); // asset | liability | equity | income | expense
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('accounts_chart_of_accounts')
                ->nullOnDelete();

            $table->text('description')->nullable();
            $table->string('currency', 10)->default('INR');
            $table->decimal('balance', 15, 2)->default(0.00);
            $table->boolean('watchlist')->default(false);
            $table->boolean('is_system')->default(false);
            $table->string('status', 20)->default('active'); // active | inactive

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'account_category'], 'acoa_company_category_idx');
            $table->index(['company_id', 'account_type'], 'acoa_company_type_idx');
            $table->index(['company_id', 'status'], 'acoa_company_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_chart_of_accounts');
    }
};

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
        Schema::create('accounts_quote_number_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            $table->boolean('is_auto_generate')->default(true);
            $table->string('prefix', 30)->default('QT-');
            $table->unsignedBigInteger('next_number')->default(1);
            $table->boolean('restart_fiscal_year')->default(false);
            $table->unsignedTinyInteger('fiscal_year_start_month')->default(4); // 4 = April
            $table->string('last_fiscal_year', 10)->nullable(); // e.g. 2026-2027

            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('company_id', 'aq_num_pref_company_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_quote_number_preferences');
    }
};

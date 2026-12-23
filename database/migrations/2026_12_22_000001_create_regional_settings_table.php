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
        Schema::create('regional_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->unique();
            $table->string('country', 120)->default('United Arab Emirates');
            $table->string('default_currency', 10)->default('AED');
            $table->string('previous_currency', 10)->nullable();
            $table->decimal('last_exchange_rate', 18, 8)->nullable();
            $table->string('rate_source', 100)->nullable();
            $table->timestamp('currency_updated_at')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        if (Schema::hasTable('companies') && !Schema::hasColumn('companies', 'default_currency')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->string('default_currency', 10)->nullable()->after('country');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('regional_settings');

        if (Schema::hasTable('companies') && Schema::hasColumn('companies', 'default_currency')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->dropColumn('default_currency');
            });
        }
    }
};

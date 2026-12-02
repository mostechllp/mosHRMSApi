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
        Schema::table('accounts_invoices', function (Blueprint $table) {
            $table->foreignId('quote_id')
                ->nullable()
                ->after('customer_id')
                ->constrained('accounts_quotes')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('accounts_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('quote_id');
        });
    }
};

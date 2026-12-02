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
        Schema::table('accounts_bills', function (Blueprint $table) {
            $table->foreignId('recurring_bill_id')
                ->nullable()
                ->after('vendor_id')
                ->constrained('accounts_recurring_bills')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('accounts_bills', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recurring_bill_id');
        });
    }
};

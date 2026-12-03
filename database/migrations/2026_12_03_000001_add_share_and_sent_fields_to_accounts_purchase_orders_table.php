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
        Schema::table('accounts_purchase_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('accounts_purchase_orders', 'share_token')) {
                $table->string('share_token', 100)->nullable()->unique()->after('source');
            }
            if (!Schema::hasColumn('accounts_purchase_orders', 'share_expires_at')) {
                $table->timestamp('share_expires_at')->nullable()->after('share_token');
            }
            if (!Schema::hasColumn('accounts_purchase_orders', 'sent_at')) {
                $table->timestamp('sent_at')->nullable()->after('share_expires_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('accounts_purchase_orders', function (Blueprint $table) {
            foreach (['share_token', 'share_expires_at', 'sent_at'] as $col) {
                if (Schema::hasColumn('accounts_purchase_orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('accounts_vendors', function (Blueprint $table) {
            if (!Schema::hasColumn('accounts_vendors', 'salutation')) {
                $table->string('salutation', 20)->nullable()->after('company_id');
            }
            if (!Schema::hasColumn('accounts_vendors', 'first_name')) {
                $table->string('first_name', 100)->nullable()->after('salutation');
            }
            if (!Schema::hasColumn('accounts_vendors', 'last_name')) {
                $table->string('last_name', 100)->nullable()->after('first_name');
            }
            if (!Schema::hasColumn('accounts_vendors', 'display_name')) {
                $table->string('display_name', 255)->nullable()->after('company_name');
            }
            if (!Schema::hasColumn('accounts_vendors', 'country')) {
                $table->string('country', 100)->default('India')->after('email');
            }
            if (!Schema::hasColumn('accounts_vendors', 'work_phone')) {
                $table->string('work_phone', 50)->nullable()->after('country');
            }
            if (!Schema::hasColumn('accounts_vendors', 'vendor_language')) {
                $table->string('vendor_language', 50)->default('English')->after('mobile');
            }
            if (!Schema::hasColumn('accounts_vendors', 'source')) {
                $table->string('source', 50)->default('user')->after('remarks'); // user | import
            }
        });

        // Backfill display_name and work_phone from existing name/phone columns
        DB::table('accounts_vendors')
            ->whereNull('display_name')
            ->update(['display_name' => DB::raw('name')]);

        DB::table('accounts_vendors')
            ->whereNull('work_phone')
            ->whereNotNull('phone')
            ->update(['work_phone' => DB::raw('phone')]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('accounts_vendors', function (Blueprint $table) {
            $columns = [
                'salutation',
                'first_name',
                'last_name',
                'display_name',
                'country',
                'work_phone',
                'vendor_language',
                'source',
            ];

            foreach ($columns as $col) {
                if (Schema::hasColumn('accounts_vendors', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

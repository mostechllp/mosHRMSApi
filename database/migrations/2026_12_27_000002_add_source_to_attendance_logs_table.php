<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The app already writes this column, but no earlier migration creates it.
        if (!Schema::hasColumn('attendance_logs', 'timezone')) {
            Schema::table('attendance_logs', function (Blueprint $table) {
                $table->string('timezone', 64)->nullable();
            });
        }

        if (!Schema::hasColumn('attendance_logs', 'source')) {
            Schema::table('attendance_logs', function (Blueprint $table) {
                $table->string('source', 20)->nullable(); // null = recorded before sources were tracked
            });
        }
    }

    public function down(): void
    {
        // "timezone" is kept: it may have existed before this migration and hold live data.
        if (Schema::hasColumn('attendance_logs', 'source')) {
            Schema::table('attendance_logs', function (Blueprint $table) {
                $table->dropColumn('source');
            });
        }
    }
};

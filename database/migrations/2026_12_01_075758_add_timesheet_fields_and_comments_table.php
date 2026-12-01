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
        Schema::table('accounts_project_time_logs', function (Blueprint $table) {
            // Fallback task name when no task_id is selected
            $table->string('task_name', 255)->nullable()->after('task_id');
            // Billing status displayed on Timesheet badges: unbilled | billed | non_billable
            $table->string('status', 30)->default('unbilled')->after('billed');
        });

        Schema::create('accounts_timesheet_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('time_log_id')
                ->constrained('accounts_project_time_logs')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 255)->nullable();
            $table->text('comment');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_timesheet_comments');

        Schema::table('accounts_project_time_logs', function (Blueprint $table) {
            $table->dropColumn(['task_name', 'status']);
        });
    }
};
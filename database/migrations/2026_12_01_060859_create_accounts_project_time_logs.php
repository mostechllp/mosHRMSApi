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
        Schema::create('accounts_project_time_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('project_id')->constrained('accounts_projects')->cascadeOnDelete();
            $table->foreignId('task_id')->nullable()->constrained('accounts_project_tasks')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 255)->nullable();
            $table->date('date');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->boolean('is_running')->default(false);
            $table->boolean('billable')->default(true);
            $table->boolean('billed')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('accounts_project_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->string('default_billing_method', 100)->default('Hourly Rate Per Project');
            $table->decimal('default_rate_per_hour', 15, 2)->default(0.00);
            $table->boolean('default_billable')->default(true);
            $table->unsignedSmallInteger('round_time_to_minutes')->default(0); // 0 = exact, 5, 15, 30, 60
            $table->boolean('auto_add_to_watchlist')->default(true);
            $table->string('time_format', 20)->default('HH:MM'); // HH:MM | decimal
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_project_preferences');
        Schema::dropIfExists('accounts_project_time_logs');
    }
};


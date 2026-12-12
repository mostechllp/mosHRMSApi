<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts_report_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('name', 150);
            $table->string('category', 100)->index();
            $table->string('category_slug', 100)->index();
            $table->text('description')->nullable();
            $table->string('route_path', 255);
            $table->string('form_options_path', 255)->nullable();
            $table->string('export_path', 255)->nullable();
            $table->string('controller_class', 255);
            $table->string('run_action', 100);
            $table->string('export_action', 100)->nullable();
            $table->string('service_class', 255)->nullable();
            $table->json('default_filters')->nullable();
            $table->json('available_columns')->nullable();
            $table->boolean('supports_scheduling')->default(true);
            $table->boolean('supports_custom_clone')->default(true);
            $table->boolean('employee_accessible')->default(false);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('accounts_custom_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->unsignedBigInteger('company_scope_id')->default(0)->index();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->enum('creation_mode', ['from_existing', 'from_scratch']);
            $table->foreignId('parent_report_id')->nullable()->constrained('accounts_report_definitions')->nullOnDelete();
            $table->string('base_module', 80)->nullable()->index();
            $table->string('name', 150);
            $table->string('category', 100)->index();
            $table->text('description')->nullable();
            $table->json('report_config');
            $table->enum('share_scope', ['only_me', 'specific_users', 'specific_roles', 'everyone'])->default('only_me');
            $table->boolean('is_archived')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_scope_id', 'created_by', 'deleted_at'], 'idx_custom_rep_company_owner');
            $table->index(['company_scope_id', 'parent_report_id'], 'idx_custom_rep_company_parent');
        });

        Schema::create('accounts_custom_report_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->unsignedBigInteger('company_scope_id')->default(0)->index();
            $table->foreignId('custom_report_id')->constrained('accounts_custom_reports')->cascadeOnDelete();
            $table->foreignId('shared_by')->constrained('users')->cascadeOnDelete();
            $table->enum('target_type', ['user', 'role', 'everyone']);
            $table->unsignedBigInteger('target_id')->default(0);
            $table->enum('permission_level', ['view_only', 'view_and_export', 'view_export_and_edit'])->default('view_only');
            $table->timestamps();

            $table->unique(['custom_report_id', 'target_type', 'target_id'], 'uniq_custom_report_share_target');
            $table->index(['company_scope_id', 'target_type', 'target_id'], 'idx_share_company_target');
        });

        Schema::create('accounts_report_favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->unsignedBigInteger('company_scope_id')->default(0);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('report_type', ['system', 'custom']);
            $table->foreignId('report_definition_id')->nullable()->constrained('accounts_report_definitions')->cascadeOnDelete();
            $table->foreignId('custom_report_id')->nullable()->constrained('accounts_custom_reports')->cascadeOnDelete();
            $table->string('target_key', 64);
            $table->timestamps();

            $table->unique(['user_id', 'company_scope_id', 'target_key'], 'uniq_fav_user_company_target');
            $table->index(['user_id', 'company_scope_id'], 'idx_fav_user_company');
        });

        Schema::create('accounts_report_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->unsignedBigInteger('company_scope_id')->default(0);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('report_type', ['system', 'custom']);
            $table->foreignId('report_definition_id')->nullable()->constrained('accounts_report_definitions')->cascadeOnDelete();
            $table->foreignId('custom_report_id')->nullable()->constrained('accounts_custom_reports')->cascadeOnDelete();
            $table->string('target_key', 64);
            $table->timestamp('last_visited_at')->index();
            $table->unsignedInteger('visit_count')->default(1);
            $table->timestamps();

            $table->unique(['user_id', 'company_scope_id', 'target_key'], 'uniq_visit_user_company_target');
        });

        Schema::create('accounts_report_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->unsignedBigInteger('company_scope_id')->default(0)->index();
            $table->foreignId('scheduled_by')->constrained('users')->cascadeOnDelete();
            $table->enum('report_type', ['system', 'custom']);
            $table->foreignId('report_definition_id')->nullable()->constrained('accounts_report_definitions')->cascadeOnDelete();
            $table->foreignId('custom_report_id')->nullable()->constrained('accounts_custom_reports')->cascadeOnDelete();
            $table->string('schedule_name', 150)->nullable();
            $table->enum('frequency', ['hourly', 'daily', 'weekly', 'monthly', 'quarterly', 'yearly']);
            $table->json('recurrence_config')->nullable();
            $table->string('timezone', 64)->default('Asia/Kolkata');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->json('recipient_user_ids')->nullable();
            $table->json('external_emails')->nullable();
            $table->string('email_subject', 255)->nullable();
            $table->text('email_body')->nullable();
            $table->enum('file_format', ['pdf', 'xlsx', 'csv'])->default('pdf');
            $table->json('report_filters')->nullable();
            $table->enum('status', ['active', 'paused', 'completed'])->default('active');
            $table->unsignedTinyInteger('consecutive_failures')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'next_run_at'], 'idx_schedule_due');
            $table->index(['company_scope_id', 'status'], 'idx_schedule_company_status');
        });

        Schema::create('accounts_report_schedule_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained('accounts_report_schedules')->cascadeOnDelete();
            $table->enum('triggered_by', ['scheduler', 'manual'])->default('scheduler');
            $table->foreignId('triggered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('status', ['queued', 'processing', 'sent', 'failed'])->default('queued');
            $table->json('recipient_emails');
            $table->string('file_format', 10);
            $table->unsignedBigInteger('file_size_bytes')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['schedule_id', 'created_at'], 'idx_schedule_log_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts_report_schedule_logs');
        Schema::dropIfExists('accounts_report_schedules');
        Schema::dropIfExists('accounts_report_visits');
        Schema::dropIfExists('accounts_report_favorites');
        Schema::dropIfExists('accounts_custom_report_shares');
        Schema::dropIfExists('accounts_custom_reports');
        Schema::dropIfExists('accounts_report_definitions');
    }
};

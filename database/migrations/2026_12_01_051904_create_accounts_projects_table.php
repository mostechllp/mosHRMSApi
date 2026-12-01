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
        Schema::create('accounts_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();

            // Basic details
            $table->string('project_name', 255);
            $table->string('project_code', 100)->nullable();
            $table->foreignId('customer_id')->nullable()->constrained('accounts_customers')->nullOnDelete();
            $table->string('customer_name', 255)->nullable(); // fallback string if customer is not linked by ID
            $table->string('billing_method', 100)->default('Hourly Rate Per Project');
            $table->decimal('rate_per_hour', 15, 2)->default(0.00);
            $table->text('description')->nullable();

            // Budget
            $table->decimal('cost_budget', 15, 2)->nullable();
            $table->decimal('revenue_budget', 15, 2)->nullable();
            $table->decimal('budget_hours', 10, 2)->nullable();

            // Settings & status
            $table->boolean('watchlist')->default(true);
            $table->string('status', 20)->default('active'); // active | inactive | completed

            // Audit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('accounts_project_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('accounts_projects')->cascadeOnDelete();
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->boolean('billable')->default(true);
            $table->decimal('rate_per_hour', 15, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('accounts_project_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('accounts_projects')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 255);
            $table->string('email', 255)->nullable();
            $table->string('role', 100)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_project_users');
        Schema::dropIfExists('accounts_project_tasks');
        Schema::dropIfExists('accounts_projects');
    }
};


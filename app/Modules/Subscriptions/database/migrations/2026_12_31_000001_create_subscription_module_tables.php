<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_clients', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('contact_person')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('domain')->nullable()->unique();
            $table->timestamp('suspended_at')->nullable();
            $table->date('last_reminded_on')->nullable();
            $table->timestamps();
        });

        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('billing_cycle', 10); // monthly, yearly
            $table->decimal('price', 12, 2);
            $table->unsignedInteger('employee_limit');
            $table->string('status', 10)->default('active'); // active, inactive
            $table->timestamps();
            $table->unique(['name', 'billing_cycle']);
        });

        // One row per validity period. Plan details are copied so later plan edits
        // never change what a client already bought.
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('subscription_clients')->restrictOnDelete();
            $table->foreignId('plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->string('plan_name', 120);
            $table->string('billing_cycle', 10);
            $table->unsignedInteger('employee_limit');
            $table->decimal('plan_price', 12, 2);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('final_amount', 12, 2);
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedSmallInteger('grace_days');
            $table->string('status', 10); // draft, pending, active, rejected
            $table->text('notes')->nullable();
            $table->boolean('notify_client')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['client_id', 'status', 'end_date']);
        });

        // Payment submissions. Plan and period are copied to keep renewal history fixed.
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('subscription_clients')->restrictOnDelete();
            $table->string('plan_name', 120);
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('amount', 12, 2);
            $table->string('method', 20)->nullable();
            $table->string('reference', 100)->nullable()->index();
            $table->string('screenshot_path')->nullable();
            $table->string('status', 10); // draft, pending, approved, rejected
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('remarks', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'reviewed_at']);
        });

        Schema::create('subscription_settings', function (Blueprint $table) {
            $table->id();
            $table->string('upi_id')->nullable();
            $table->string('payee_name')->nullable();
            $table->string('qr_code_path')->nullable();
            $table->unsignedSmallInteger('grace_days');
            $table->json('reminder_days');
            $table->boolean('block_employee_login');
            $table->boolean('keep_admin_billing_access');
            $table->boolean('allow_read_only');
            $table->boolean('disable_payroll');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_settings');
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('subscription_plans');
        Schema::dropIfExists('subscription_clients');
    }
};

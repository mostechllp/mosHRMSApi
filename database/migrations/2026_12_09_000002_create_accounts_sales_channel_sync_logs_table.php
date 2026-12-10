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
        Schema::create('accounts_sales_channel_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')
                ->nullable()
                ->constrained('companies', 'id', 'ascl_company_fk')
                ->nullOnDelete();
            $table->foreignId('integration_id')
                ->constrained('accounts_sales_channel_integrations', 'id', 'ascl_integration_fk')
                ->cascadeOnDelete();

            $table->timestamp('sync_started_at')->nullable();
            $table->timestamp('sync_completed_at')->nullable();
            $table->string('sync_type', 30)->default('scheduled'); // manual, scheduled, webhook
            $table->string('status', 30)->default('success'); // success, partial, failed, in_progress

            $table->unsignedInteger('orders_synced')->default(0);
            $table->unsignedInteger('invoices_synced')->default(0);
            $table->unsignedInteger('items_synced')->default(0);
            $table->unsignedInteger('customers_synced')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->text('error_message')->nullable();

            $table->timestamps();

            $table->index(['company_id', 'sync_started_at'], 'ascl_company_started_idx');
            $table->index(['integration_id', 'sync_started_at'], 'ascl_int_started_idx');
            $table->index(['integration_id', 'status'], 'ascl_int_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_sales_channel_sync_logs');
    }
};

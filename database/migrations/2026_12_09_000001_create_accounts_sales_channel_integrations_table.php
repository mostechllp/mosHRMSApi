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
        Schema::create('accounts_sales_channel_integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')
                ->nullable()
                ->constrained('companies', 'id', 'asci_company_fk')
                ->nullOnDelete();

            $table->string('channel_name', 150);
            $table->string('channel_type', 50); // shopify, amazon, woocommerce, flipkart, custom
            $table->string('store_name', 255)->nullable();
            $table->string('store_url', 500)->nullable();
            $table->string('status', 30)->default('active'); // active, inactive, disconnected, error
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_sync_status', 30)->nullable(); // success, partial, failed, in_progress
            $table->string('sync_frequency', 50)->nullable();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users', 'id', 'asci_created_by_fk')
                ->nullOnDelete();
            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users', 'id', 'asci_updated_by_fk')
                ->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status'], 'asci_company_status_idx');
            $table->index(['company_id', 'channel_type'], 'asci_company_type_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_sales_channel_integrations');
    }
};

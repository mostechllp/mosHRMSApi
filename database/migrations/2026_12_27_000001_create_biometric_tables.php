<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biometric_servers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->string('name');
            $table->string('base_url');
            $table->string('auth_type', 10)->default('jwt'); // jwt | token
            $table->string('username');
            $table->text('password'); // encrypted by the model
            $table->string('timezone', 64)->default('Asia/Dubai');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_sync_status', 20)->nullable();
            $table->text('last_sync_error')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('biometric_employee_maps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('biometric_server_id')->constrained('biometric_servers')->cascadeOnDelete();
            $table->string('emp_code', 50);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['biometric_server_id', 'emp_code'], 'bio_map_server_code_unique');
        });

        Schema::create('biometric_punches', function (Blueprint $table) {
            $table->id();
            // Raw punches are payroll evidence, so a server that has any cannot be hard deleted.
            $table->foreignId('biometric_server_id')->constrained('biometric_servers')->restrictOnDelete();
            $table->unsignedBigInteger('transaction_id');
            $table->string('emp_code', 50);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Device wall-clock time in the server's timezone, like attendance_logs.punch_in.
            $table->dateTime('punch_time');
            $table->string('punch_state', 20)->nullable();
            $table->string('verify_type', 20)->nullable();
            $table->string('terminal_sn', 100)->nullable();
            $table->string('terminal_alias')->nullable();
            $table->dateTime('upload_time')->nullable();
            $table->json('raw')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['biometric_server_id', 'transaction_id'], 'bio_punch_server_txn_unique');
            $table->index(['biometric_server_id', 'emp_code', 'punch_time'], 'bio_punch_server_code_time_idx');
            $table->index(['user_id', 'punch_time'], 'bio_punch_user_time_idx');
            $table->index('processed_at', 'bio_punch_processed_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_punches');
        Schema::dropIfExists('biometric_employee_maps');
        Schema::dropIfExists('biometric_servers');
    }
};

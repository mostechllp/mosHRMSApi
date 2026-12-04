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
        Schema::create('accounts_document_folders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->string('name', 255);
            $table->string('permission_type', 30)->default('all_users'); // all_users | custom
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'permission_type']);
        });

        Schema::create('accounts_document_folder_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('folder_id')->constrained('accounts_document_folders')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['folder_id', 'user_id']);
        });

        Schema::create('accounts_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->string('inbox_type', 30)->default('files'); // files | bank_statements | folder
            $table->foreignId('folder_id')->nullable()->constrained('accounts_document_folders')->nullOnDelete();

            $table->string('file_name', 255);
            $table->string('file_path', 500);
            $table->string('file_extension', 20)->nullable();
            $table->string('file_category', 30)->default('other'); // image | pdf | document | spreadsheet | other
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('source', 30)->default('upload'); // upload | mobile

            $table->foreignId('bank_account_id')->nullable()->constrained('accounts_bank_accounts')->nullOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'inbox_type']);
            $table->index(['company_id', 'folder_id']);
            $table->index(['company_id', 'file_category']);
        });

        Schema::create('accounts_document_associations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('accounts_documents')->cascadeOnDelete();
            $table->string('associable_type', 150);
            $table->unsignedBigInteger('associable_id');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['document_id', 'associable_type', 'associable_id'], 'accounts_doc_assoc_unique');
            $table->index(['associable_type', 'associable_id'], 'accounts_doc_assoc_morph_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts_document_associations');
        Schema::dropIfExists('accounts_documents');
        Schema::dropIfExists('accounts_document_folder_users');
        Schema::dropIfExists('accounts_document_folders');
    }
};

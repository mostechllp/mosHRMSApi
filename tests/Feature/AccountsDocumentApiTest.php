<?php

namespace Tests\Feature;

use App\Models\AccountsBankAccount;
use App\Models\AccountsBankTransaction;
use App\Models\AccountsBill;
use App\Models\AccountsDocument;
use App\Models\AccountsDocumentAssociation;
use App\Models\AccountsDocumentFolder;
use App\Models\AccountsExpense;
use App\Models\Company;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountsDocumentApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $adminUser;
    protected User $staffUser;
    protected User $restrictedUser;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->organization = Organization::create(['name' => 'Mos Org']);
        $this->company = Company::create([
            'organization_id' => $this->organization->id,
            'name' => 'Mos Tech',
        ]);

        $adminRole = Role::create(['name' => 'Admin']);
        $staffRole = Role::create(['name' => 'Staff']);

        $this->adminUser = User::factory()->create([
            'company_id' => $this->company->id,
            'role_id' => $adminRole->id,
            'type' => 'admin',
        ]);

        $this->staffUser = User::factory()->create([
            'company_id' => $this->company->id,
            'role_id' => $staffRole->id,
            'type' => 'employee',
        ]);

        $this->restrictedUser = User::factory()->create([
            'company_id' => $this->company->id,
            'role_id' => $staffRole->id,
            'type' => 'employee',
        ]);
    }

    public function test_folder_crud_and_custom_permissions_visibility(): void
    {
        $createRes = $this->actingAs($this->adminUser, 'api')
            ->postJson('/api/admin/accounts/documents/folders', [
                'name' => 'Tax Documents',
                'permission_type' => 'custom',
                'user_ids' => [$this->staffUser->id],
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.name', 'Tax Documents')
            ->assertJsonPath('data.permission_type', 'custom');

        $folderId = $createRes->json('data.id');

        // Allowed staff user can see it
        $this->actingAs($this->staffUser, 'api')
            ->getJson('/api/accounts/documents/folders')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Restricted user cannot see it
        $this->actingAs($this->restrictedUser, 'api')
            ->getJson('/api/accounts/documents/folders')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Upload a file into the folder, then delete the folder -> file moves back to Files inbox
        $this->actingAs($this->adminUser, 'api')
            ->post('/api/admin/accounts/documents/upload', [
                'files' => [UploadedFile::fake()->create('gst.pdf', 100, 'application/pdf')],
                'folder_id' => $folderId,
            ])
            ->assertCreated();

        $this->actingAs($this->adminUser, 'api')
            ->deleteJson("/api/admin/accounts/documents/folders/{$folderId}")
            ->assertOk();

        $doc = AccountsDocument::first();
        $this->assertNotNull($doc);
        $this->assertNull($doc->folder_id);
        $this->assertEquals('files', $doc->inbox_type);
    }

    public function test_upload_list_filters_summary_and_bulk_operations(): void
    {
        $folder = AccountsDocumentFolder::create([
            'company_id' => $this->company->id,
            'name' => 'Receipts',
            'permission_type' => 'all_users',
            'created_by' => $this->adminUser->id,
        ]);

        $uploadRes = $this->actingAs($this->adminUser, 'api')
            ->post('/api/admin/accounts/documents/upload', [
                'files' => [
                    UploadedFile::fake()->image('receipt.png'),
                    UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf'),
                ],
                'inbox_type' => 'files',
            ]);

        $uploadRes->assertCreated()->assertJsonCount(2, 'data');

        // Summary counts
        $this->actingAs($this->adminUser, 'api')
            ->getJson('/api/admin/accounts/documents/summary')
            ->assertOk()
            ->assertJsonPath('data.all_count', 2)
            ->assertJsonPath('data.files_inbox_count', 2)
            ->assertJsonPath('data.bank_statements_count', 0);

        // Filter by file_type=image
        $this->actingAs($this->adminUser, 'api')
            ->getJson('/api/admin/accounts/documents?view=all&file_type=image')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.file_name', 'receipt.png');

        $ids = collect($uploadRes->json('data'))->pluck('id')->all();

        // Bulk move to folder
        $this->actingAs($this->adminUser, 'api')
            ->postJson('/api/admin/accounts/documents/bulk-move', [
                'document_ids' => $ids,
                'folder_id' => $folder->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.moved_count', 2);

        $this->assertEquals(2, AccountsDocument::where('folder_id', $folder->id)->count());

        // Bulk delete
        $this->actingAs($this->adminUser, 'api')
            ->postJson('/api/admin/accounts/documents/bulk-delete', [
                'document_ids' => [$ids[0]],
            ])
            ->assertOk()
            ->assertJsonPath('data.deleted_count', 1);

        $this->assertSoftDeleted('accounts_documents', ['id' => $ids[0]]);
    }

    public function test_associate_and_convert_document_to_expense_and_bill(): void
    {
        $doc = AccountsDocument::create([
            'company_id' => $this->company->id,
            'inbox_type' => 'files',
            'file_name' => 'vendor_bill.pdf',
            'file_path' => 'accounts/documents/test.pdf',
            'file_extension' => 'pdf',
            'file_category' => 'pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
            'uploaded_by' => $this->adminUser->id,
        ]);

        $expense = AccountsExpense::create([
            'company_id' => $this->company->id,
            'expense_type' => 'standard',
            'expense_date' => '2026-12-01',
            'expense_account' => 'Office Supplies',
            'amount' => 500,
            'currency' => 'INR',
            'status' => 'recorded',
        ]);

        // Associate
        $this->actingAs($this->adminUser, 'api')
            ->postJson("/api/admin/accounts/documents/{$doc->id}/associate", [
                'entity_type' => 'expense',
                'entity_id' => $expense->id,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('accounts_document_associations', [
            'document_id' => $doc->id,
            'associable_type' => AccountsExpense::class,
            'associable_id' => $expense->id,
        ]);

        // Unassociate
        $this->actingAs($this->adminUser, 'api')
            ->deleteJson("/api/admin/accounts/documents/{$doc->id}/associate", [
                'entity_type' => 'expense',
                'entity_id' => $expense->id,
            ])
            ->assertOk();

        // Convert to Bill
        $billRes = $this->actingAs($this->adminUser, 'api')
            ->postJson("/api/admin/accounts/documents/{$doc->id}/convert", [
                'target_type' => 'bill',
                'vendor_name' => 'Acme Supplies',
                'bill_date' => '2026-12-03',
                'items' => [
                    [
                        'item_name' => 'Printer Paper',
                        'quantity' => 2,
                        'rate' => 250,
                        'tax_rate' => 18,
                    ],
                ],
            ]);

        $billRes->assertCreated();
        $billId = $billRes->json('data.id');

        $this->assertDatabaseHas('accounts_bills', ['id' => $billId, 'vendor_name' => 'Acme Supplies']);
        $this->assertDatabaseHas('accounts_document_associations', [
            'document_id' => $doc->id,
            'associable_type' => AccountsBill::class,
            'associable_id' => $billId,
        ]);
    }

    public function test_add_to_bank_links_statement_and_imports_transactions(): void
    {
        $bank = AccountsBankAccount::create([
            'company_id' => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'HDFC Current',
            'currency' => 'INR',
            'bank_name' => 'HDFC Bank',
        ]);

        $statement = AccountsDocument::create([
            'company_id' => $this->company->id,
            'inbox_type' => 'bank_statements',
            'file_name' => 'dec_statement.csv',
            'file_path' => 'accounts/documents/dec_statement.csv',
            'file_extension' => 'csv',
            'file_category' => 'spreadsheet',
            'mime_type' => 'text/csv',
            'file_size' => 512,
            'uploaded_by' => $this->adminUser->id,
        ]);

        $res = $this->actingAs($this->adminUser, 'api')
            ->postJson("/api/admin/accounts/documents/{$statement->id}/add-to-bank", [
                'bank_account_id' => $bank->id,
                'transactions' => [
                    [
                        'transaction_date' => '2026-12-01',
                        'description' => 'NEFT Vendor Payment',
                        'reference_number' => 'REF001',
                        'transaction_type' => 'debit',
                        'amount' => 1500.00,
                        'running_balance' => 48500.00,
                    ],
                    [
                        'transaction_date' => '2026-12-02',
                        'description' => 'Customer Receipt',
                        'reference_number' => 'REF002',
                        'transaction_type' => 'credit',
                        'amount' => 5000.00,
                        'running_balance' => 53500.00,
                    ],
                ],
            ]);

        $res->assertOk()
            ->assertJsonPath('data.imported_count', 2)
            ->assertJsonPath('data.document.bank_account_id', $bank->id);

        $this->assertEquals(2, AccountsBankTransaction::where('document_id', $statement->id)->count());
    }
}

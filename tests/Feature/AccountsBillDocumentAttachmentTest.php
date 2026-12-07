<?php

namespace Tests\Feature;

use App\Models\AccountsDocument;
use App\Models\AccountsVendor;
use App\Models\Company;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountsBillDocumentAttachmentTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected User $adminUser;
    protected AccountsVendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $organization = Organization::create(['name' => 'Mos Org']);
        $this->company = Company::create([
            'organization_id' => $organization->id,
            'name' => 'Mos Tech',
        ]);

        $adminRole = Role::create(['name' => 'Admin']);
        $this->adminUser = User::factory()->create([
            'company_id' => $this->company->id,
            'role_id' => $adminRole->id,
            'type' => 'admin',
        ]);

        $this->vendor = AccountsVendor::create([
            'company_id' => $this->company->id,
            'name' => 'Mr. abdul nizamuddin',
            'email' => 'nizamuk1234@gmail.com',
        ]);
    }

    public function test_bill_create_show_update_and_unlink_with_attachment_document_id(): void
    {
        $doc1 = AccountsDocument::create([
            'company_id' => $this->company->id,
            'inbox_type' => 'files',
            'file_name' => 'vendor-bill.pdf',
            'file_path' => 'accounts/documents/vendor-bill.pdf',
            'file_extension' => 'pdf',
            'file_category' => 'pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 10240,
            'source' => 'upload',
            'uploaded_by' => $this->adminUser->id,
            'created_by' => $this->adminUser->id,
            'updated_by' => $this->adminUser->id,
        ]);

        $doc2 = AccountsDocument::create([
            'company_id' => $this->company->id,
            'inbox_type' => 'files',
            'file_name' => 'revised-bill.pdf',
            'file_path' => 'accounts/documents/revised-bill.pdf',
            'file_extension' => 'pdf',
            'file_category' => 'pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 20480,
            'source' => 'upload',
            'uploaded_by' => $this->adminUser->id,
            'created_by' => $this->adminUser->id,
            'updated_by' => $this->adminUser->id,
        ]);

        $createRes = $this->actingAs($this->adminUser, 'api')
            ->postJson('/api/admin/accounts/purchases/bills', [
                'vendor_id' => $this->vendor->id,
                'bill_number' => 'BILL-000005',
                'date' => '2026-12-07',
                'due_date' => '2026-12-07',
                'attachment_document_id' => $doc1->id,
                'items' => [
                    [
                        'name' => 'ERP Solutions',
                        'qty' => 1,
                        'rate' => 31000,
                    ],
                ],
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.attachments.0.id', $doc1->id)
            ->assertJsonPath('data.attachments.0.document_id', $doc1->id)
            ->assertJsonPath('data.attachments.0.file_name', 'vendor-bill.pdf')
            ->assertJsonPath('data.attachments.0.type', 'document');

        $billId = $createRes->json('data.id');

        $showRes = $this->actingAs($this->adminUser, 'api')
            ->getJson("/api/admin/accounts/purchases/bills/{$billId}");

        $showRes->assertOk()
            ->assertJsonPath('data.attachments.0.document_id', $doc1->id);

        $updateRes = $this->actingAs($this->adminUser, 'api')
            ->putJson("/api/admin/accounts/purchases/bills/{$billId}", [
                'attachment_document_id' => $doc2->id,
            ]);

        $updateRes->assertOk()
            ->assertJsonCount(1, 'data.attachments')
            ->assertJsonPath('data.attachments.0.document_id', $doc2->id)
            ->assertJsonPath('data.attachments.0.file_name', 'revised-bill.pdf');

        $deleteRes = $this->actingAs($this->adminUser, 'api')
            ->deleteJson("/api/admin/accounts/purchases/bills/{$billId}/attachments/{$doc2->id}");

        $deleteRes->assertOk();
        $this->assertDatabaseHas('accounts_documents', ['id' => $doc2->id, 'deleted_at' => null]);
    }
}

<?php

namespace Tests\Feature;

use App\Mail\AccountsCreditNoteMail;
use App\Models\AccountsCreditNote;
use App\Models\AccountsCreditNoteNumberPreference;
use App\Models\AccountsCustomer;
use App\Models\AccountsItem;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AccountsCreditNoteApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected User $user;
    protected Company $company;
    protected Employee $salesperson;
    protected AccountsCustomer $customer;
    protected AccountsItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::create(['name' => 'Mos Org']);
        $this->company = Company::create([
            'organization_id' => $this->organization->id,
            'name'            => 'Mos Tech',
        ]);

        $this->user = User::factory()->create([
            'company_id' => $this->company->id,
        ]);

        $this->salesperson = Employee::create([
            'user_id'       => $this->user->id,
            'first_name'    => 'Rahul',
            'last_name'     => 'Varma',
            'employee_id'   => 'EMP-1001',
            'company_email' => 'rahul@mostech.com',
            'status'        => 'active',
        ]);

        $this->customer = AccountsCustomer::create([
            'company_id'         => $this->company->id,
            'customer_type'      => 'Business',
            'display_name'       => 'Acme Corp',
            'company_name'       => 'Acme Corp Pvt Ltd',
            'email'              => 'billing@acmecorp.com',
            'base_currency'      => 'INR',
            'receivable_account' => 'Accounts Receivable',
            'status'             => 'active',
            'created_by'         => $this->user->id,
        ]);

        $this->item = AccountsItem::create([
            'company_id'       => $this->company->id,
            'name'             => 'Cloud License',
            'type'             => 'Service',
            'selling_price'    => 1000.00,
            'selling_currency' => 'INR',
            'sales_account'    => 'General Income',
            'status'           => 'active',
            'created_by'       => $this->user->id,
        ]);
    }

    public function test_form_options_and_sequential_auto_numbering(): void
    {
        $this->actingAs($this->user, 'api');

        $options = $this->getJson('/api/admin/accounts/revenue/credit-notes/form-options');
        $options->assertOk()
            ->assertJsonPath('data.next_credit_note_number', 'CN-000001')
            ->assertJsonPath('data.defaults.accounts_receivable', 'Accounts Receivable')
            ->assertJsonPath('data.defaults.item_account', 'Sales')
            ->assertJsonPath('data.defaults.discount_type', 'percent')
            ->assertJsonPath('data.items.0.sales_account', 'General Income');

        $payload = [
            'customer_id'         => $this->customer->id,
            'subject'             => 'Damaged license credit',
            'reference_number'    => 'INV-2026-01',
            'credit_note_date'    => '30/11/2026',
            'accounts_receivable' => 'Accounts Receivable',
            'salesperson_id'      => $this->salesperson->id,
            'currency'            => 'INR',
            'discount_type'       => 'percent',
            'discount_value'      => 10,
            'adjustment'          => 20,
            'status'              => 'open',
            'items'               => [
                [
                    'item_id'     => $this->item->id,
                    'item_name'   => 'Cloud License',
                    'quantity'    => 2,
                    'rate'        => 1000,
                    'currency'    => 'INR',
                    'gst_percent' => 18,
                ],
            ],
        ];

        // Subtotal = 2000, Discount 10% = 200, GST 18% = 360, Adj = 20 => Total = 2180
        $first = $this->postJson('/api/admin/accounts/revenue/credit-notes', $payload);
        $first->assertStatus(201)
            ->assertJsonPath('data.credit_note_number', 'CN-000001')
            ->assertJsonPath('data.credit_note_date', '2026-11-30')
            ->assertJsonPath('data.salesperson_name', 'Rahul Varma')
            ->assertJsonPath('data.subtotal', '2000.00')
            ->assertJsonPath('data.discount_amount', '200.00')
            ->assertJsonPath('data.gst_total', '360.00')
            ->assertJsonPath('data.total', '2180.00')
            ->assertJsonPath('data.credits_remaining', '2180.00')
            ->assertJsonPath('data.items.0.account', 'General Income');

        $this->assertEquals('2180.00', $this->customer->fresh()->unused_credits);

        $draftPayload = array_merge($payload, ['status' => 'draft']);
        $second = $this->postJson('/api/admin/accounts/revenue/credit-notes', $draftPayload);
        $second->assertStatus(201)
            ->assertJsonPath('data.credit_note_number', 'CN-000002')
            ->assertJsonPath('data.credits_remaining', '2180.00');

        // Draft does not add to customer unused_credits
        $this->assertEquals('2180.00', $this->customer->fresh()->unused_credits);
    }

    public function test_camel_case_payload_fixed_discount_and_negative_total_guard(): void
    {
        $this->actingAs($this->user, 'api');

        $negative = $this->postJson('/api/admin/accounts/revenue/credit-notes', [
            'customerId' => $this->customer->id,
            'adjustment' => -5000,
            'items'      => [['itemName' => 'Consulting', 'qty' => 1, 'rate' => 100]],
        ]);
        $negative->assertStatus(422);

        $created = $this->postJson('/api/admin/accounts/revenue/credit-notes', [
            'customerId'         => $this->customer->id,
            'creditNoteDate'     => '30/11/2026',
            'accountsReceivable' => 'Accounts Receivable',
            'salespersonName'    => 'External Rep',
            'discountType'       => 'fixed',
            'discountValue'      => 150,
            'adjustment'         => -50,
            'items'              => [
                ['itemName' => 'Consulting', 'account' => 'Other Charges', 'qty' => 2, 'rate' => 500, 'gstPercent' => 10],
            ],
        ]);

        // Subtotal = 1000, Discount = 150, GST = 100, Adj = -50 => Total = 900
        $created->assertStatus(201)
            ->assertJsonPath('data.salesperson_name', 'External Rep')
            ->assertJsonPath('data.discount_type', 'fixed')
            ->assertJsonPath('data.total', '900.00')
            ->assertJsonPath('data.items.0.account', 'Other Charges');
    }

    public function test_number_preferences_update_manual_mode_and_fiscal_year_reset(): void
    {
        $this->actingAs($this->user, 'api');

        $update = $this->putJson('/api/accounts/revenue/credit-notes/number-preferences', [
            'is_auto_generate' => false,
            'prefix'           => 'CN-26-',
            'next_number'      => '000050',
        ]);

        $update->assertOk()
            ->assertJsonPath('data.is_auto_generate', false)
            ->assertJsonPath('data.prefix', 'CN-26-')
            ->assertJsonPath('data.next_number', '000050')
            ->assertJsonPath('data.next_credit_note_number', '');

        $missingNumber = $this->postJson('/api/accounts/revenue/credit-notes', [
            'customer_id' => $this->customer->id,
            'items'       => [['item_name' => 'Setup Fee', 'quantity' => 1, 'rate' => 500]],
        ]);
        $missingNumber->assertStatus(422);

        $manualCn = $this->postJson('/api/accounts/revenue/credit-notes', [
            'customer_id'        => $this->customer->id,
            'credit_note_number' => 'MAN-CN-100',
            'items'              => [['item_name' => 'Setup Fee', 'quantity' => 1, 'rate' => 500]],
        ]);
        $manualCn->assertStatus(201)
            ->assertJsonPath('data.credit_note_number', 'MAN-CN-100');

        $this->putJson('/api/accounts/revenue/credit-notes/number-preferences', [
            'is_auto_generate'        => true,
            'prefix'                  => 'CN-',
            'next_number'             => '000001',
            'restart_fiscal_year'     => true,
            'fiscal_year_start_month' => 4,
        ])->assertOk();

        $fy26 = $this->postJson('/api/accounts/revenue/credit-notes', [
            'customer_id'      => $this->customer->id,
            'credit_note_date' => '2026-11-30',
            'items'            => [['item_name' => 'FY26 Item', 'quantity' => 1, 'rate' => 100]],
        ]);
        $fy26->assertStatus(201)->assertJsonPath('data.credit_note_number', 'CN-000001');

        $pref = AccountsCreditNoteNumberPreference::where('company_id', $this->company->id)->first();
        $pref->update(['prefix' => 'CN-FY27-']);

        $fy27 = $this->postJson('/api/accounts/revenue/credit-notes', [
            'customer_id'      => $this->customer->id,
            'credit_note_date' => '2027-04-05',
            'items'            => [['item_name' => 'FY27 Item', 'quantity' => 1, 'rate' => 100]],
        ]);
        $fy27->assertStatus(201)->assertJsonPath('data.credit_note_number', 'CN-FY27-000001');
    }

    public function test_list_search_status_filter_sorting_and_kpi_summary(): void
    {
        $this->actingAs($this->user, 'api');

        AccountsCreditNote::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Acme Corp',
            'credit_note_number' => 'CN-000001',
            'subject'            => 'Return item A',
            'credit_note_date'   => '2026-10-29',
            'currency'           => 'INR',
            'subtotal'           => 333,
            'total'              => 333,
            'credits_remaining'  => 333,
            'status'             => AccountsCreditNote::STATUS_DRAFT,
        ]);

        AccountsCreditNote::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Beta Traders',
            'credit_note_number' => 'CN-000002',
            'subject'            => 'Refund B',
            'credit_note_date'   => '2026-11-15',
            'currency'           => 'INR',
            'subtotal'           => 1500,
            'total'              => 1500,
            'credits_remaining'  => 1500,
            'status'             => AccountsCreditNote::STATUS_OPEN,
        ]);

        AccountsCreditNote::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Gamma Ltd',
            'credit_note_number' => 'CN-000003',
            'credit_note_date'   => '2026-11-20',
            'currency'           => 'INR',
            'subtotal'           => 5000,
            'total'              => 5000,
            'credits_remaining'  => 0,
            'status'             => AccountsCreditNote::STATUS_CLOSED,
        ]);

        $res = $this->getJson('/api/admin/accounts/revenue/credit-notes?sort=highest_amount');
        $res->assertOk()
            ->assertJsonPath('data.summary.total_credit_notes', 3)
            ->assertJsonPath('data.summary.drafts', 1)
            ->assertJsonPath('data.summary.open', 1)
            ->assertJsonPath('data.summary.closed', 1)
            ->assertJsonPath('data.summary.void', 0)
            ->assertJsonPath('data.data.0.credit_note_number', 'CN-000003')
            ->assertJsonPath('data.data.2.credit_note_number', 'CN-000001');

        $byNumberAsc = $this->getJson('/api/admin/accounts/revenue/credit-notes?sort_by=credit_note_number&sort_dir=asc');
        $byNumberAsc->assertOk()
            ->assertJsonPath('data.data.0.credit_note_number', 'CN-000001');

        $filtered = $this->getJson('/api/admin/accounts/revenue/credit-notes?status=open&search=Refund');
        $filtered->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.credit_note_number', 'CN-000002');
    }

    public function test_status_transitions_unused_credits_sync_and_guards(): void
    {
        $this->actingAs($this->user, 'api');

        $cn = AccountsCreditNote::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Acme Corp',
            'credit_note_number' => 'CN-000010',
            'credit_note_date'   => '2026-11-30',
            'currency'           => 'INR',
            'total'              => 1000,
            'credits_used'       => 0,
            'credits_remaining'  => 1000,
            'status'             => AccountsCreditNote::STATUS_DRAFT,
        ]);

        $this->patchJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}/status", [
            'status' => 'open',
        ])->assertOk()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.credits_remaining', '1000.00');
        $this->assertEquals('1000.00', $this->customer->fresh()->unused_credits);

        $this->patchJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}/status", [
            'status' => 'closed',
        ])->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.credits_remaining', '0.00');
        $this->assertEquals('0.00', $this->customer->fresh()->unused_credits);

        // Closed cannot be edited directly
        $this->putJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}", [
            'subject' => 'Should fail',
        ])->assertStatus(422);

        // Reopen unapplied closed note -> open
        $this->patchJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}/status", [
            'status' => 'open',
        ])->assertOk()
            ->assertJsonPath('data.credits_remaining', '1000.00');
        $this->assertEquals('1000.00', $this->customer->fresh()->unused_credits);

        // Void -> terminal
        $this->patchJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}/status", [
            'status' => 'void',
        ])->assertOk()
            ->assertJsonPath('data.status', 'void')
            ->assertJsonPath('data.credits_remaining', '0.00');
        $this->assertEquals('0.00', $this->customer->fresh()->unused_credits);

        $this->patchJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}/status", [
            'status' => 'open',
        ])->assertStatus(422);

        // Credit note with credits_used > 0 cannot be deleted
        $usedCn = AccountsCreditNote::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Acme Corp',
            'credit_note_number' => 'CN-000011',
            'credit_note_date'   => '2026-11-30',
            'currency'           => 'INR',
            'total'              => 500,
            'credits_used'       => 200,
            'credits_remaining'  => 300,
            'status'             => AccountsCreditNote::STATUS_OPEN,
        ]);

        $this->deleteJson("/api/admin/accounts/revenue/credit-notes/{$usedCn->id}")->assertStatus(422);
    }

    public function test_company_isolation_and_soft_delete_number_reuse(): void
    {
        $otherCompany = Company::create([
            'organization_id' => $this->organization->id,
            'name'            => 'Other Co',
        ]);
        $otherUser = User::factory()->create(['company_id' => $otherCompany->id]);
        $otherItem = AccountsItem::create([
            'company_id'       => $otherCompany->id,
            'name'             => 'Secret Item',
            'type'             => 'Goods',
            'selling_price'    => 200,
            'selling_currency' => 'INR',
            'status'           => 'active',
        ]);

        $cn = AccountsCreditNote::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Acme Corp',
            'credit_note_number' => 'CN-000099',
            'credit_note_date'   => '2026-11-30',
            'currency'           => 'INR',
            'total'              => 1000,
            'credits_remaining'  => 1000,
            'status'             => AccountsCreditNote::STATUS_DRAFT,
        ]);

        $this->actingAs($otherUser, 'api');
        $this->getJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}")->assertStatus(404);
        $this->deleteJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}")->assertStatus(404);

        $this->actingAs($this->user, 'api');
        $this->postJson('/api/admin/accounts/revenue/credit-notes', [
            'customer_id' => $this->customer->id,
            'items'       => [
                ['item_id' => $otherItem->id, 'item_name' => 'Secret Item', 'quantity' => 1, 'rate' => 200],
            ],
        ])->assertStatus(422);

        // Soft delete allows reusing CN-000099
        $this->deleteJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}")->assertOk();
        $this->assertSoftDeleted('accounts_credit_notes', ['id' => $cn->id]);

        $reused = $this->postJson('/api/admin/accounts/revenue/credit-notes', [
            'customer_id'        => $this->customer->id,
            'credit_note_number' => 'CN-000099',
            'items'              => [['item_name' => 'Reused CN Item', 'quantity' => 1, 'rate' => 250]],
        ]);
        $reused->assertStatus(201)->assertJsonPath('data.credit_note_number', 'CN-000099');
    }

    public function test_export_pdf_and_import(): void
    {
        $this->actingAs($this->user, 'api');

        $cn = AccountsCreditNote::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Acme Corp',
            'credit_note_number' => 'CN-000020',
            'credit_note_date'   => '2026-11-30',
            'currency'           => 'INR',
            'total'              => 1000,
            'credits_remaining'  => 1000,
            'status'             => AccountsCreditNote::STATUS_OPEN,
        ]);

        $this->get("/api/admin/accounts/revenue/credit-notes/{$cn->id}/pdf")->assertOk();
        $this->get('/api/admin/accounts/revenue/credit-notes/export?format=csv')->assertOk();
        $this->get('/api/admin/accounts/revenue/credit-notes/export/pdf?columns[]=Credit+Note+%23&columns[]=Customer&columns[]=Amount&columns[]=Credits+Remaining')->assertOk();

        $csv = "Customer,Date,Item,Account,Qty,Rate,GST %,Status\nAcme Corp,2026-11-30,Cloud License,Sales,2,500,18,open\n";
        $importFile = UploadedFile::fake()->createWithContent('credit_notes.csv', $csv);
        $this->post('/api/admin/accounts/revenue/credit-notes/import', [
            'file' => $importFile,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported_count', 1)
            ->assertJsonPath('data.skipped_count', 0);
    }

    public function test_email_preview_and_send_email(): void
    {
        Mail::fake();
        $this->actingAs($this->user, 'api');

        $cn = AccountsCreditNote::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Acme Corp',
            'credit_note_number' => 'CN-000030',
            'credit_note_date'   => '2026-12-01',
            'currency'           => 'INR',
            'total'              => 1500,
            'credits_remaining'  => 0,
            'status'             => AccountsCreditNote::STATUS_DRAFT,
        ]);

        $preview = $this->getJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}/email-preview");
        $preview->assertOk()
            ->assertJsonPath('data.credit_note_number', 'CN-000030')
            ->assertJsonPath('data.attach_pdf', true);

        $invalid = $this->postJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}/send-email", [
            'to'      => 'not-an-email',
            'subject' => 'Credit Note CN-000030',
            'message' => 'Please find attached.',
        ]);
        $invalid->assertStatus(422);

        $sent = $this->postJson("/api/admin/accounts/revenue/credit-notes/{$cn->id}/send-email", [
            'to'         => 'client@example.com',
            'cc'         => 'accounts@example.com',
            'subject'    => 'Credit Note CN-000030',
            'message'    => 'Please find attached your credit note.',
            'attach_pdf' => true,
        ]);

        $sent->assertOk()
            ->assertJsonPath('data.status', AccountsCreditNote::STATUS_OPEN)
            ->assertJsonPath('data.credits_remaining', 1500)
            ->assertJsonPath('data.to.0', 'client@example.com')
            ->assertJsonPath('data.cc.0', 'accounts@example.com');

        Mail::assertSent(AccountsCreditNoteMail::class, function (AccountsCreditNoteMail $mail) {
            return $mail->hasTo('client@example.com')
                && $mail->hasCc('accounts@example.com')
                && !empty($mail->pdfContent);
        });

        $this->assertEquals(1500.00, (float) $this->customer->fresh()->unused_credits);
    }
}

<?php

namespace Tests\Feature;

use App\Mail\AccountsQuoteMail;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsItem;
use App\Models\AccountsQuote;
use App\Models\AccountsQuoteItem;
use App\Models\AccountsSalesOrder;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AccountsQuoteApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;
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

        $this->customer = AccountsCustomer::create([
            'company_id'    => $this->company->id,
            'customer_type' => 'Business',
            'display_name'  => 'Acme Corp',
            'company_name'  => 'Acme Corp Pvt Ltd',
            'email'         => 'billing@acmecorp.com',
            'base_currency' => 'INR',
            'payment_terms' => 'Net 30',
            'status'        => 'active',
        ]);

        $this->item = AccountsItem::create([
            'company_id'    => $this->company->id,
            'name'          => 'Web Development',
            'type'          => 'Service',
            'selling_price' => 1000,
            'status'        => 'active',
        ]);
    }

    public function test_import_stores_user_typed_customer_and_formatted_values(): void
    {
        $csv = implode("\n", [
            'Quote #,Customer,Quote Date,Expiry Date,Item,Qty,Rate,GST %,Total',
            'QT-9001,Typed New Customer,30/11/2026,30/12/2026,Custom Service,1,"1,250.00",0,"1,250.00"',
        ]);

        $file = UploadedFile::fake()->createWithContent('quotes.csv', $csv);

        $response = $this->actingAs($this->user, 'api')
            ->post('/api/admin/accounts/revenue/quotes/import', ['file' => $file]);

        $response->assertStatus(200)
            ->assertJsonPath('data.imported_count', 1)
            ->assertJsonPath('data.skipped_count', 0);

        $this->assertDatabaseHas('accounts_quotes', [
            'company_id'    => $this->company->id,
            'quote_number'  => 'QT-9001',
            'customer_id'   => null,
            'customer_name' => 'Typed New Customer',
            'quote_date'    => '2026-11-30',
            'expiry_date'   => '2026-12-30',
            'total'         => 1250.00,
        ]);
    }

    public function test_import_returns_422_when_zero_rows_imported(): void
    {
        $csv = "Quote #,Customer,Quote Date,Total\n";
        $file = UploadedFile::fake()->createWithContent('empty_quotes.csv', $csv);

        $response = $this->actingAs($this->user, 'api')
            ->post('/api/admin/accounts/revenue/quotes/import', ['file' => $file]);

        $response->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    public function test_convert_quote_to_sales_order_and_prevent_duplicate(): void
    {
        $quote = AccountsQuote::create([
            'company_id'    => $this->company->id,
            'customer_id'   => $this->customer->id,
            'customer_name' => $this->customer->display_name,
            'quote_number'  => 'QT-000101',
            'quote_date'    => '2026-11-30',
            'expiry_date'   => '2026-12-30',
            'currency'      => 'INR',
            'subtotal'      => 2000.00,
            'gst_total'     => 360.00,
            'total'         => 2360.00,
            'status'        => AccountsQuote::STATUS_SENT,
        ]);

        AccountsQuoteItem::create([
            'quote_id'    => $quote->id,
            'item_id'     => $this->item->id,
            'item_name'   => $this->item->name,
            'quantity'    => 2,
            'rate'        => 1000,
            'currency'    => 'INR',
            'gst_percent' => 18,
            'gst_amount'  => 360,
            'amount'      => 2000,
            'sort_order'  => 0,
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->postJson("/api/admin/accounts/revenue/quotes/{$quote->id}/convert-to-sales-order");

        $response->assertStatus(201)
            ->assertJsonPath('data.quote_id', $quote->id)
            ->assertJsonPath('data.total', '2360.00');

        $this->assertDatabaseHas('accounts_sales_orders', [
            'quote_id'    => $quote->id,
            'customer_id' => $this->customer->id,
            'source'      => 'quote',
        ]);

        $this->assertDatabaseHas('accounts_quotes', [
            'id'     => $quote->id,
            'status' => AccountsQuote::STATUS_ACCEPTED,
        ]);

        $dupResponse = $this->actingAs($this->user, 'api')
            ->postJson("/api/admin/accounts/revenue/quotes/{$quote->id}/convert-to-sales-order");

        $dupResponse->assertStatus(422);

        $showResponse = $this->actingAs($this->user, 'api')
            ->getJson("/api/admin/accounts/revenue/quotes/{$quote->id}");

        $showResponse->assertStatus(200)
            ->assertJsonPath('data.is_converted_to_sales_order', true)
            ->assertJsonPath('data.is_converted_to_invoice', false);

        $indexResponse = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/revenue/quotes');

        $indexResponse->assertStatus(200)
            ->assertJsonPath('data.data.0.is_converted_to_sales_order', true);
    }

    public function test_convert_quote_to_invoice_and_prevent_duplicate(): void
    {
        $quote = AccountsQuote::create([
            'company_id'     => $this->company->id,
            'customer_id'    => $this->customer->id,
            'customer_name'  => $this->customer->display_name,
            'quote_number'   => 'QT-000102',
            'quote_date'     => '2026-11-30',
            'expiry_date'    => '2026-12-30',
            'currency'       => 'INR',
            'subtotal'       => 2000.00,
            'gst_total'      => 360.00,
            'total'          => 2360.00,
            'status'         => AccountsQuote::STATUS_SENT,
        ]);

        AccountsQuoteItem::create([
            'quote_id'    => $quote->id,
            'item_id'     => $this->item->id,
            'item_name'   => $this->item->name,
            'quantity'    => 2,
            'rate'        => 1000,
            'currency'    => 'INR',
            'gst_percent' => 18,
            'gst_amount'  => 360,
            'amount'      => 2000,
            'sort_order'  => 0,
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->postJson("/api/admin/accounts/revenue/quotes/{$quote->id}/convert-to-invoice");

        $response->assertStatus(201)
            ->assertJsonPath('data.quote_id', $quote->id)
            ->assertJsonPath('data.total', '2360.00')
            ->assertJsonPath('data.balance_due', '2360.00');

        $this->assertDatabaseHas('accounts_invoices', [
            'quote_id'    => $quote->id,
            'customer_id' => $this->customer->id,
        ]);

        $this->assertDatabaseHas('accounts_quotes', [
            'id'     => $quote->id,
            'status' => AccountsQuote::STATUS_ACCEPTED,
        ]);

        $dupResponse = $this->actingAs($this->user, 'api')
            ->postJson("/api/admin/accounts/revenue/quotes/{$quote->id}/convert-to-invoice");

        $dupResponse->assertStatus(422);

        $showResponse = $this->actingAs($this->user, 'api')
            ->getJson("/api/admin/accounts/revenue/quotes/{$quote->id}");

        $showResponse->assertStatus(200)
            ->assertJsonPath('data.is_converted_to_invoice', true)
            ->assertJsonPath('data.is_converted_to_sales_order', false);
    }

    public function test_email_preview_and_send_quote_email(): void
    {
        Mail::fake();

        $quote = AccountsQuote::create([
            'company_id'    => $this->company->id,
            'customer_id'   => $this->customer->id,
            'customer_name' => $this->customer->display_name,
            'quote_number'  => 'QT-000202',
            'quote_date'    => '2026-11-30',
            'expiry_date'   => '2026-12-30',
            'currency'      => 'INR',
            'subtotal'      => 1000.00,
            'total'         => 1000.00,
            'status'        => AccountsQuote::STATUS_DRAFT,
        ]);

        AccountsQuoteItem::create([
            'quote_id'    => $quote->id,
            'item_id'     => $this->item->id,
            'item_name'   => $this->item->name,
            'quantity'    => 1,
            'rate'        => 1000,
            'currency'    => 'INR',
            'gst_percent' => 0,
            'gst_amount'  => 0,
            'amount'      => 1000,
            'sort_order'  => 0,
        ]);

        $preview = $this->actingAs($this->user, 'api')
            ->getJson("/api/admin/accounts/revenue/quotes/{$quote->id}/email-preview");

        $preview->assertStatus(200)
            ->assertJsonPath('data.to', 'billing@acmecorp.com')
            ->assertJsonPath('data.quote_number', 'QT-000202');

        $send = $this->actingAs($this->user, 'api')
            ->postJson("/api/admin/accounts/revenue/quotes/{$quote->id}/send-email", [
                'to'         => 'billing@acmecorp.com',
                'subject'    => 'Quote QT-000202',
                'message'    => 'Please find attached quote.',
                'attach_pdf' => true,
            ]);

        $send->assertStatus(200)
            ->assertJsonPath('data.status', AccountsQuote::STATUS_SENT);

        Mail::assertSent(AccountsQuoteMail::class, function (AccountsQuoteMail $mail) {
            return $mail->hasTo('billing@acmecorp.com') && !empty($mail->pdfContent);
        });

        $this->assertDatabaseHas('accounts_quotes', [
            'id'     => $quote->id,
            'status' => AccountsQuote::STATUS_SENT,
        ]);
    }
}

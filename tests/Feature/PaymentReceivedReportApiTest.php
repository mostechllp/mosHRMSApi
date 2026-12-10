<?php

namespace Tests\Feature;

use App\Models\AccountsCreditNote;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoicePayment;
use App\Models\Company;
use App\Models\Organization;
use App\Models\PaymentReceipt;
use App\Models\PaymentReceiptInvoice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentReceivedReportApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;
    protected AccountsCustomer $inrCustomer;
    protected AccountsCustomer $usdCustomer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-09'));

        $this->organization = Organization::create(['name' => 'Mos Org']);
        $this->company = Company::create([
            'organization_id' => $this->organization->id,
            'name'            => 'Mos Tech',
        ]);
        $this->user = User::factory()->create([
            'company_id' => $this->company->id,
        ]);

        $this->inrCustomer = AccountsCustomer::create([
            'company_id'    => $this->company->id,
            'display_name'  => 'Acme India',
            'company_name'  => 'Acme India Pvt Ltd',
            'base_currency' => 'INR',
        ]);

        $this->usdCustomer = AccountsCustomer::create([
            'company_id'     => $this->company->id,
            'display_name'   => 'Global US Corp',
            'company_name'   => 'Global US Corp',
            'base_currency'  => 'USD',
            'exchange_rates' => ['USD' => 80.0],
        ]);

        // Paid Invoice 1 (paid in 10 days -> 0-15 bucket)
        $inv1 = AccountsInvoice::create([
            'company_id'     => $this->company->id,
            'customer_id'    => $this->inrCustomer->id,
            'customer_name'  => 'Acme India',
            'invoice_number' => 'INV-201',
            'invoice_date'   => '2026-11-20',
            'due_date'       => '2026-12-20',
            'status'         => 'paid',
            'currency'       => 'INR',
            'subtotal'       => 5000.00,
            'total'          => 5000.00,
            'amount_paid'    => 5000.00,
            'balance_due'    => 0.00,
        ]);

        AccountsInvoicePayment::create([
            'company_id'       => $this->company->id,
            'invoice_id'       => $inv1->id,
            'customer_id'      => $this->inrCustomer->id,
            'payment_number'   => 'PAY-1001',
            'payment_date'     => '2026-11-30',
            'amount'           => 5000.00,
            'payment_mode'     => 'Bank Transfer',
            'reference_number' => 'UTR-001',
            'deposit_to'       => 'HDFC Bank',
        ]);

        // Paid Invoice 2 (USD, paid in 25 days -> 16-30 bucket via PaymentReceipt)
        $inv2 = AccountsInvoice::create([
            'company_id'     => $this->company->id,
            'customer_id'    => $this->usdCustomer->id,
            'customer_name'  => 'Global US Corp',
            'invoice_number' => 'INV-202',
            'invoice_date'   => '2026-11-10',
            'due_date'       => '2026-12-10',
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal'       => 100.00,
            'total'          => 100.00,
            'amount_paid'    => 100.00,
            'balance_due'    => 0.00,
        ]);

        $receipt = PaymentReceipt::create([
            'company_id'      => $this->company->id,
            'customer_id'     => $this->usdCustomer->id,
            'customer_name'   => 'Global US Corp',
            'payment_number'  => 'PR-2001',
            'payment_date'    => '2026-12-05',
            'amount_received' => 150.00,
            'currency'        => 'USD',
            'payment_mode'    => 'Online',
            'deposit_to'      => 'Stripe Clearing',
            'reference_number' => 'STR-999',
            'applied_amount'  => 100.00,
            'refunded_amount' => 20.00,
            'excess_amount'   => 30.00,
            'status'          => 'partially_applied',
        ]);

        PaymentReceiptInvoice::create([
            'payment_receipt_id' => $receipt->id,
            'invoice_number'     => 'INV-202',
            'invoice_date'       => '2026-11-10',
            'invoice_amount'     => 100.00,
            'amount_due'         => 0.00,
            'applied_amount'     => 100.00,
        ]);

        // Credit Note
        AccountsCreditNote::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->inrCustomer->id,
            'customer_name'      => 'Acme India',
            'credit_note_number' => 'CN-3001',
            'credit_note_date'   => '2026-12-01',
            'currency'           => 'INR',
            'subtotal'           => 1000.00,
            'gst_total'          => 180.00,
            'total'              => 1180.00,
            'credits_used'       => 500.00,
            'credits_remaining'  => 680.00,
            'status'             => 'open',
        ]);
    }

    public function test_form_options_returns_filters_group_by_and_columns(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/payments-received/form-options');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'date_ranges',
                    'payment_modes',
                    'statuses',
                    'credit_note_statuses',
                    'transaction_types',
                    'customers',
                    'deposit_accounts',
                    'salespersons',
                    'currencies',
                    'group_by_options',
                    'report_columns',
                ],
            ]);
    }

    public function test_payments_received_report_with_group_by_and_custom_columns(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->postJson('/api/accounts/reports/payments-received', [
                'date_range' => 'all',
                'group_by'   => 'payment_mode',
                'columns'    => 'payment_number,customer_name,base_amount',
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.summary.total_payments', 2)
            // 5000 INR + (150 USD * 80 = 12000 INR) = 17000 INR
            ->assertJsonPath('data.summary.total_amount_received', 17000)
            ->assertJsonCount(3, 'data.columns')
            ->assertJsonCount(2, 'data.groups');
    }

    public function test_time_to_get_paid_report_with_invoice_drilldown(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/time-to-get-paid?date_range=all&include_invoices=1');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.summary.total_paid_invoices', 2)
            ->assertJsonPath('data.summary.bucket_0_15_pct', 50)
            ->assertJsonPath('data.summary.bucket_16_30_pct', 50);
    }

    public function test_credit_note_details_report_and_employee_route(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/credit-note-details?date_range=all&only_open_balance=1&group_by=status');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.summary.total_credit_notes', 1)
            ->assertJsonPath('data.summary.total_credits_remaining', 680)
            ->assertJsonCount(1, 'data.groups');
    }

    public function test_refund_history_report_and_exports(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/refund-history?date_range=all');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.summary.total_refunds', 1)
            // 20 USD * 80 = 1600 INR
            ->assertJsonPath('data.summary.total_refunded_amount', 1600);

        $csv = $this->actingAs($this->user, 'api')
            ->get('/api/accounts/reports/refund-history/export?date_range=all');
        $csv->assertOk();

        $excel = $this->actingAs($this->user, 'api')
            ->get('/api/accounts/reports/payments-received/export/excel?date_range=all');
        $excel->assertOk();

        $pdf = $this->actingAs($this->user, 'api')
            ->get('/api/accounts/reports/credit-note-details/export/pdf?date_range=all');
        $pdf->assertOk();
    }
}

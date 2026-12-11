<?php

namespace Tests\Feature;

use App\Models\AccountsBill;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsCustomer;
use App\Models\AccountsManualJournal;
use App\Models\AccountsManualJournalLine;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsVendor;
use App\Models\AccountsVendorCredit;
use App\Models\Company;
use App\Models\Organization;
use App\Models\PaymentReceipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaxReportApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;
    protected AccountsVendor $vendor;
    protected AccountsCustomer $customer;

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

        $this->vendor = AccountsVendor::create([
            'company_id'   => $this->company->id,
            'display_name' => 'Alpha Consultants',
            'company_name' => 'Alpha Consultants',
            'gstin_pan'    => 'ABCDE1234F',
        ]);

        $this->customer = AccountsCustomer::create([
            'company_id'   => $this->company->id,
            'display_name' => 'Beta Enterprises',
            'company_name' => 'Beta Enterprises',
            'gstin_pan'    => 'XYZAB5678K',
        ]);

        // 1. Bill with TDS (194J 10%): subtotal 10000, TDS 1000, total 9000
        AccountsBill::create([
            'company_id'  => $this->company->id,
            'vendor_id'   => $this->vendor->id,
            'vendor_name' => 'Alpha Consultants',
            'bill_number' => 'BILL-TDS-1',
            'bill_date'   => '2026-12-05',
            'status'      => 'Open',
            'currency'    => 'INR',
            'subtotal'    => 10000.00,
            'tax_type'    => 'TDS',
            'tax_name'    => '194J - Professional Fees (10%)',
            'tax_rate'    => 10.00,
            'tax_total'   => 1000.00,
            'total'       => 9000.00,
        ]);

        // 2. Payment Made with TDS (194C 2%): amount_paid 5000, tds_amount 100
        AccountsPaymentMade::create([
            'company_id'   => $this->company->id,
            'vendor_id'    => $this->vendor->id,
            'vendor_name'  => 'Alpha Consultants',
            'payment_type' => 'vendor_advance',
            'payment_number' => 'PM-TDS-1',
            'payment_date' => '2026-12-06',
            'currency'     => 'INR',
            'amount_paid'  => 5000.00,
            'tds_tax_name' => '194C - Others (2%)',
            'tds_rate'     => 2.00,
            'tds_amount'   => 100.00,
            'status'       => 'Paid',
        ]);

        // 3. Vendor Credit with TDS (194J 10%): subtracted (-200 TDS)
        AccountsVendorCredit::create([
            'company_id'         => $this->company->id,
            'vendor_id'          => $this->vendor->id,
            'vendor_name'        => 'Alpha Consultants',
            'credit_note_number' => 'VC-TDS-1',
            'vendor_credit_date' => '2026-12-07',
            'status'             => 'Open',
            'currency'           => 'INR',
            'subtotal'           => 2000.00,
            'tax_type'           => 'TDS',
            'tax_name'           => '194J - Professional Fees (10%)',
            'tax_rate'           => 10.00,
            'tax_amount'         => 200.00,
            'total'              => 1800.00,
        ]);

        // 4. Customer Payment Receipt with TDS deducted: received 9000, tds 1000 -> gross 10000
        PaymentReceipt::create([
            'company_id'      => $this->company->id,
            'customer_id'     => $this->customer->id,
            'customer_name'   => 'Beta Enterprises',
            'payment_number'  => 'PR-TDS-1',
            'payment_date'    => '2026-12-08',
            'amount_received' => 9000.00,
            'currency'        => 'INR',
            'is_tds_deducted' => true,
            'tds_amount'      => 1000.00,
            'status'          => 'Paid',
        ]);

        // 5. Published Manual Journal for TCS Payable
        $tcsAccount = AccountsChartOfAccount::create([
            'company_id'       => $this->company->id,
            'account_name'     => 'TCS Payable',
            'account_type'     => 'Other Current Liability',
            'account_category' => 'liability',
            'status'           => 'active',
        ]);

        $journal = AccountsManualJournal::create([
            'company_id'     => $this->company->id,
            'journal_number' => 'MJ-TCS-1',
            'journal_date'   => '2026-12-09',
            'currency_code'  => 'INR',
            'status'         => 'published',
            'total_debit'    => 250.00,
            'total_credit'   => 250.00,
            'total'          => 250.00,
            'base_total'     => 250.00,
        ]);

        AccountsManualJournalLine::create([
            'journal_id'   => $journal->id,
            'line_order'   => 1,
            'account_id'   => $tcsAccount->id,
            'account_name' => 'TCS Payable',
            'contact_type' => 'customer',
            'contact_id'   => $this->customer->id,
            'contact_name' => 'Beta Enterprises',
            'debit'        => 0.00,
            'credit'       => 250.00,
            'base_debit'   => 0.00,
            'base_credit'  => 250.00,
        ]);
    }

    public function test_tax_form_options_returns_expected_structure(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/taxes/form-options');

        $res->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'date_ranges',
                    'tds_group_by_options',
                    'tds_receivable_group_by_options',
                    'report_basis_options',
                    'tds_sections',
                    'vendors',
                    'customers',
                    'currencies',
                ],
            ]);
    }

    public function test_tds_summary_groups_by_section_and_vendor(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/tds-summary?date_range=custom&date_from=2026-12-01&date_to=2026-12-31');

        $res->assertOk();
        $rows = collect($res->json('data.rows'));

        // 194J: 1000 - 200 = 800; 194C: 100 -> Total TDS = 900
        $row194J = $rows->firstWhere('tds_section', '194J - Professional Fees (10%)');
        $this->assertNotNull($row194J);
        $this->assertEquals(800.00, $row194J['tds_amount']);
        $this->assertEquals(900.00, $res->json('data.summary.total_tds_amount'));

        $vendorRes = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/tds-summary?date_range=custom&date_from=2026-12-01&date_to=2026-12-31&group_by=vendor');
        $vendorRes->assertOk();
        $this->assertEquals(900.00, $vendorRes->json('data.summary.total_tds_amount'));
    }

    public function test_tds_receivable_summary_supports_transaction_and_customer_views(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/tds-receivable-summary?date_range=custom&date_from=2026-12-01&date_to=2026-12-31');

        $res->assertOk();
        $this->assertEquals(1000.00, $res->json('data.summary.total_tds_amount'));
        $this->assertEquals(10000.00, $res->json('data.summary.total_gross_amount'));

        $custRes = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/tds-receivable-summary?date_range=custom&date_from=2026-12-01&date_to=2026-12-31&group_by=customer');
        $custRes->assertOk();
        $row = collect($custRes->json('data.rows'))->firstWhere('customer_name', 'Beta Enterprises');
        $this->assertNotNull($row);
        $this->assertSame('XYZAB5678K', $row['pan_gstin']);
        $this->assertEquals(1000.00, $row['tds_amount']);
    }

    public function test_tcs_payable_summary_returns_journal_tcs_entries(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/tcs-payable-summary?date_range=custom&date_from=2026-12-01&date_to=2026-12-31&report_basis=cash');

        $res->assertOk();
        $this->assertEquals(250.00, $res->json('data.summary.total_tcs_amount'));
        $row = collect($res->json('data.rows'))->firstWhere('customer_name', 'Beta Enterprises');
        $this->assertNotNull($row);
        $this->assertEquals(250.00, $row['tcs_amount']);
    }

    public function test_tax_report_exports_return_ok(): void
    {
        foreach ([
            'tds-summary',
            'tds-receivable-summary',
            'tcs-payable-summary',
        ] as $slug) {
            $this->actingAs($this->user, 'api')
                ->get("/api/admin/accounts/reports/{$slug}/export?date_range=this_quarter")
                ->assertOk();

            $this->actingAs($this->user, 'api')
                ->get("/api/admin/accounts/reports/{$slug}/export/excel?date_range=this_quarter")
                ->assertOk();

            $this->actingAs($this->user, 'api')
                ->get("/api/admin/accounts/reports/{$slug}/export/pdf?date_range=this_quarter")
                ->assertOk();
        }
    }
}

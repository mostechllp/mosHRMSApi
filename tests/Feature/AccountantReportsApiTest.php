<?php

namespace Tests\Feature;

use App\Models\AccountsChartOfAccount;
use App\Models\AccountsExpense;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoiceItem;
use App\Models\AccountsManualJournal;
use App\Models\AccountsManualJournalLine;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountantReportsApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;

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

        $this->seedAccounts();
        $this->seedTransactions();
    }

    private function seedAccounts(): void
    {
        $accounts = [
            ['account_name' => 'Accounts Receivable', 'account_type' => 'Accounts Receivable', 'account_category' => 'asset'],
            ['account_name' => 'Petty Cash', 'account_type' => 'Cash', 'account_category' => 'asset'],
            ['account_name' => 'Tax Payable', 'account_type' => 'Other Current Liability', 'account_category' => 'liability'],
            ['account_name' => 'Owner\'s Equity', 'account_type' => 'Equity', 'account_category' => 'equity'],
            ['account_name' => 'Sales', 'account_type' => 'Income', 'account_category' => 'income'],
            ['account_name' => 'Office Supplies', 'account_type' => 'Expense', 'account_category' => 'expense'],
        ];

        foreach ($accounts as $acc) {
            AccountsChartOfAccount::create([
                'company_id'       => $this->company->id,
                'account_name'     => $acc['account_name'],
                'account_type'     => $acc['account_type'],
                'account_category' => $acc['account_category'],
                'status'           => 'active',
                'created_by'       => $this->user->id,
                'updated_by'       => $this->user->id,
            ]);
        }
    }

    private function seedTransactions(): void
    {
        // 1. Published Manual Journal: Dr Petty Cash 5000 / Cr Owner's Equity 5000
        $journal = AccountsManualJournal::create([
            'company_id'       => $this->company->id,
            'journal_number'   => 'MJ-001',
            'journal_date'     => '2026-12-02',
            'notes'            => 'Initial capital',
            'reporting_method' => 'Accrual and Cash',
            'total_debit'      => 5000,
            'total_credit'     => 5000,
            'total'            => 5000,
            'base_total'       => 5000,
            'status'           => 'published',
            'created_by'       => $this->user->id,
            'updated_by'       => $this->user->id,
        ]);

        $cash = AccountsChartOfAccount::where('account_name', 'Petty Cash')->first();
        $equity = AccountsChartOfAccount::where('account_name', "Owner's Equity")->first();

        AccountsManualJournalLine::create([
            'journal_id'   => $journal->id,
            'line_order'   => 0,
            'account_id'   => $cash->id,
            'account_name' => 'Petty Cash',
            'debit'        => 5000,
            'credit'       => 0,
            'base_debit'   => 5000,
            'base_credit'  => 0,
        ]);

        AccountsManualJournalLine::create([
            'journal_id'   => $journal->id,
            'line_order'   => 1,
            'account_id'   => $equity->id,
            'account_name' => "Owner's Equity",
            'debit'        => 0,
            'credit'       => 5000,
            'base_debit'   => 0,
            'base_credit'  => 5000,
        ]);

        // 2. Invoice: Dr Accounts Receivable 1180 / Cr Sales 1000, Cr Tax Payable 180
        $invoice = AccountsInvoice::create([
            'company_id'     => $this->company->id,
            'customer_name'  => 'Acme Corp',
            'invoice_number' => 'INV-1001',
            'invoice_date'   => '2026-12-05',
            'status'         => 'sent',
            'subtotal'       => 1000,
            'tax_total'      => 180,
            'total'          => 1180,
            'created_by'     => $this->user->id,
            'updated_by'     => $this->user->id,
        ]);

        AccountsInvoiceItem::create([
            'invoice_id' => $invoice->id,
            'name'       => 'Consulting',
            'qty'        => 1,
            'rate'       => 1000,
            'amount'     => 1000,
            'sort_order' => 0,
        ]);

        // 3. Paid Expense: Dr Office Supplies 300 / Cr Petty Cash 300
        AccountsExpense::create([
            'company_id'      => $this->company->id,
            'vendor_name'     => 'Stationery Mart',
            'expense_date'    => '2026-12-06',
            'expense_account' => 'Office Supplies',
            'paid_through'    => 'Petty Cash',
            'amount'          => 300,
            'status'          => 'paid',
            'created_by'      => $this->user->id,
            'updated_by'      => $this->user->id,
        ]);
    }

    public function test_accountant_form_options_returns_accounts_and_filters(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/accountant/form-options');

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonStructure([
                'data' => [
                    'date_ranges',
                    'report_basis_options',
                    'account_types',
                    'account_categories',
                    'transaction_types',
                    'accounts',
                    'base_currency',
                ],
            ]);
    }

    public function test_account_type_summary_aggregates_debits_and_credits(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/account-type-summary?date_range=custom&start_date=2026-12-01&end_date=2026-12-31&show_zero_rows=0');

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.report_name', 'Account Type Summary')
            ->assertJsonPath('data.summary.total_debit', 6480)
            ->assertJsonPath('data.summary.total_credit', 6480);

        $rows = collect($response->json('data.rows'));
        $cashRow = $rows->firstWhere('accountType', 'Cash');
        $this->assertNotNull($cashRow);
        $this->assertEquals(5000, $cashRow['debit']);
        $this->assertEquals(300, $cashRow['credit']);
    }

    public function test_general_ledger_computes_balances_per_account(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/general-ledger?date_range=custom&start_date=2026-12-01&end_date=2026-12-31&show_zero_rows=0');

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.report_name', 'General Ledger')
            ->assertJsonPath('data.summary.total_debit', 6480)
            ->assertJsonPath('data.summary.total_credit', 6480);

        $rows = collect($response->json('data.rows'));
        $pettyCash = $rows->firstWhere('account', 'Petty Cash');
        $this->assertEquals(5000, $pettyCash['debit']);
        $this->assertEquals(300, $pettyCash['credit']);
        $this->assertEquals(4700, $pettyCash['balance']);
    }

    public function test_detailed_general_ledger_and_alias_return_chronological_lines_and_support_cash_basis(): void
    {
        $accrual = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/detailed-general-ledger?date_range=custom&start_date=2026-12-01&end_date=2026-12-31');

        $accrual->assertStatus(200)
            ->assertJsonPath('data.report_name', 'Detailed General Ledger')
            ->assertJsonPath('data.summary.total_debit', 6480)
            ->assertJsonPath('data.summary.total_credit', 6480);

        // Cash basis excludes accrual-only Invoice (1180), keeping Journal (5000) + Paid Expense (300)
        $cash = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/detailed-ledger?date_range=custom&start_date=2026-12-01&end_date=2026-12-31&report_basis=cash');

        $cash->assertStatus(200)
            ->assertJsonPath('data.basis', 'Cash')
            ->assertJsonPath('data.summary.total_debit', 5300)
            ->assertJsonPath('data.summary.total_credit', 5300);
    }

    public function test_trial_balance_is_balanced_as_of_date(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/trial-balance?as_of=2026-12-31');

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.report_name', 'Trial Balance')
            ->assertJsonPath('data.summary.is_balanced', true)
            ->assertJsonPath('data.summary.total_debit', 6180)
            ->assertJsonPath('data.summary.total_credit', 6180);

        $rows = collect($response->json('data.rows'));
        $totalRow = $rows->firstWhere('account', 'Total for Trial Balance');
        $this->assertNotNull($totalRow);
        $this->assertTrue($totalRow['isTotal']);
        $this->assertEquals(6180, $totalRow['netDebit']);
        $this->assertEquals(6180, $totalRow['netCredit']);
    }
}

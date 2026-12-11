<?php

namespace Tests\Feature;

use App\Models\AccountsBankAccount;
use App\Models\AccountsBankTransaction;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BankingReportApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;
    protected AccountsBankAccount $bankAccount;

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

        $this->bankAccount = AccountsBankAccount::create([
            'company_id'     => $this->company->id,
            'account_type'   => 'Bank',
            'account_name'   => 'HDFC Current',
            'bank_name'      => 'HDFC Bank',
            'account_number' => '1234567890',
            'currency'       => 'INR',
            'is_primary'     => true,
            'is_active'      => true,
        ]);

        // 1. Matched credit (+10000)
        AccountsBankTransaction::create([
            'company_id'       => $this->company->id,
            'bank_account_id'  => $this->bankAccount->id,
            'transaction_date' => '2026-12-05',
            'description'      => 'Client Payment',
            'reference_number' => 'UTR001',
            'transaction_type' => 'credit',
            'amount'           => 10000.00,
            'running_balance'  => 10000.00,
            'currency'         => 'INR',
            'status'           => 'matched',
        ]);

        // 2. Categorized debit (-2000)
        AccountsBankTransaction::create([
            'company_id'       => $this->company->id,
            'bank_account_id'  => $this->bankAccount->id,
            'transaction_date' => '2026-12-06',
            'description'      => 'Office Rent',
            'reference_number' => 'UTR002',
            'transaction_type' => 'debit',
            'amount'           => 2000.00,
            'running_balance'  => 8000.00,
            'currency'         => 'INR',
            'status'           => 'categorized',
        ]);

        // 3. Uncategorized debit (-1500)
        AccountsBankTransaction::create([
            'company_id'       => $this->company->id,
            'bank_account_id'  => $this->bankAccount->id,
            'transaction_date' => '2026-12-07',
            'description'      => 'Unknown Transfer',
            'reference_number' => 'UTR003',
            'transaction_type' => 'debit',
            'amount'           => 1500.00,
            'running_balance'  => 6500.00,
            'currency'         => 'INR',
            'status'           => 'uncategorized',
        ]);

        // 4. Excluded debit (-500)
        AccountsBankTransaction::create([
            'company_id'       => $this->company->id,
            'bank_account_id'  => $this->bankAccount->id,
            'transaction_date' => '2026-12-08',
            'description'      => 'Duplicate Entry',
            'reference_number' => 'UTR004',
            'transaction_type' => 'debit',
            'amount'           => 500.00,
            'running_balance'  => 6500.00,
            'currency'         => 'INR',
            'status'           => 'excluded',
        ]);
    }

    public function test_banking_form_options_returns_expected_structure(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/banking/form-options');

        $res->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'date_ranges',
                    'view_options',
                    'status_options',
                    'transaction_type_options',
                    'bank_accounts',
                    'currencies',
                ],
            ]);
    }

    public function test_reconciliation_status_summary_calculates_counts_and_balances(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/reconciliation-status?date_range=custom&date_from=2026-12-01&date_to=2026-12-31');

        $res->assertOk();
        $row = collect($res->json('data.rows'))->firstWhere('account_name', 'HDFC Current');
        $this->assertNotNull($row);
        $this->assertSame(4, $row['total_transactions']);
        $this->assertSame(1, $row['matched_count']);
        $this->assertSame(1, $row['categorized_count']);
        $this->assertSame(1, $row['uncategorized_count']);
        $this->assertSame(1, $row['excluded_count']);
        $this->assertEquals(8000.00, $row['reconciled_amount']);
        $this->assertEquals(-1500.00, $row['unreconciled_amount']);
        $this->assertEquals(6500.00, $row['closing_balance']);
        $this->assertEquals(66.67, $row['reconciliation_percent']);
        $this->assertSame('Partially Reconciled', $row['status']);
    }

    public function test_reconciliation_status_transactions_view_and_exports(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/reconciliation-status?view=transactions&date_range=custom&date_from=2026-12-01&date_to=2026-12-31');

        $res->assertOk();
        $this->assertCount(4, $res->json('data.rows'));
        $this->assertSame(1, $res->json('data.meta.sections.matched.count'));
        $this->assertSame(1, $res->json('data.meta.sections.uncategorized.count'));

        $this->actingAs($this->user, 'api')
            ->get('/api/admin/accounts/reports/reconciliation-status/export?date_range=this_month')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/admin/accounts/reports/reconciliation-status/export/excel?date_range=this_month')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/admin/accounts/reports/reconciliation-status/export/pdf?date_range=this_month')
            ->assertOk();
    }
}

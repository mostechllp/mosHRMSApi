<?php

namespace Tests\Feature;

use App\Models\AccountsBill;
use App\Models\AccountsBillItem;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsExpense;
use App\Models\AccountsExpenseItem;
use App\Models\AccountsItem;
use App\Models\AccountsManualJournal;
use App\Models\AccountsManualJournalLine;
use App\Models\AccountsVendor;
use App\Models\AccountsVendorCredit;
use App\Models\AccountsVendorCreditItem;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchasesExpensesReportApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;
    protected AccountsVendor $vendor;
    protected AccountsItem $item;
    protected AccountsChartOfAccount $expenseAccount;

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
            'display_name' => 'Hello Supplies',
            'company_name' => 'Hello Supplies',
        ]);

        $this->item = AccountsItem::create([
            'company_id' => $this->company->id,
            'name'       => 'Office Laptop',
            'type'       => 'Goods',
            'usage_unit' => 'pcs',
            'cost_price' => 500.00,
        ]);

        $this->expenseAccount = AccountsChartOfAccount::create([
            'company_id'       => $this->company->id,
            'account_name'     => 'Office Supplies',
            'account_type'     => 'Expense',
            'account_category' => 'expense',
            'status'           => 'active',
        ]);

        // 1. Vendor expense (2026-12-05): 1000.00
        AccountsExpense::create([
            'company_id'      => $this->company->id,
            'vendor_id'       => $this->vendor->id,
            'vendor_name'     => 'Hello Supplies',
            'expense_date'    => '2026-12-05',
            'expense_account' => 'Office Supplies',
            'paid_through'    => 'Bank Account',
            'amount'          => 1000.00,
            'currency'        => 'INR',
            'is_billable'     => true,
            'status'          => 'Paid',
        ]);

        // 2. Vendorless expense -> grouped under "Others", itemized
        $otherExp = AccountsExpense::create([
            'company_id'      => $this->company->id,
            'vendor_id'       => null,
            'expense_type'    => 'itemized',
            'expense_date'    => '2026-12-06',
            'expense_account' => 'Travel Expense',
            'paid_through'    => 'Petty Cash',
            'amount'          => 500.00,
            'currency'        => 'INR',
            'is_billable'     => false,
            'status'          => 'Paid',
        ]);
        AccountsExpenseItem::create([
            'expense_id'      => $otherExp->id,
            'expense_account' => 'Travel Expense',
            'description'     => 'Cab',
            'amount'          => 300.00,
            'sort_order'      => 1,
        ]);
        AccountsExpenseItem::create([
            'expense_id'      => $otherExp->id,
            'expense_account' => 'Meals',
            'description'     => 'Lunch',
            'amount'          => 200.00,
            'sort_order'      => 2,
        ]);

        // 3. Draft expense (must be excluded by default)
        AccountsExpense::create([
            'company_id'      => $this->company->id,
            'vendor_id'       => $this->vendor->id,
            'expense_date'    => '2026-12-06',
            'expense_account' => 'Office Supplies',
            'amount'          => 9999.00,
            'currency'        => 'INR',
            'status'          => 'Draft',
        ]);

        // 4. Open Bill: subtotal 2000, discount 200, tax 180, total 1980 -> net = 1800
        $bill = AccountsBill::create([
            'company_id'      => $this->company->id,
            'vendor_id'       => $this->vendor->id,
            'vendor_name'     => 'Hello Supplies',
            'bill_number'     => 'BILL-001',
            'bill_date'       => '2026-12-07',
            'status'          => 'Open',
            'currency'        => 'INR',
            'subtotal'        => 2000.00,
            'discount'        => 200.00,
            'discount_type'   => 'amount',
            'discount_amount' => 200.00,
            'tax_total'       => 180.00,
            'total'           => 1980.00,
        ]);
        AccountsBillItem::create([
            'bill_id'    => $bill->id,
            'item_id'    => $this->item->id,
            'name'       => 'Office Laptop',
            'account'    => 'Office Supplies',
            'qty'        => 4.00,
            'rate'       => 500.00,
            'tax_amount' => 180.00,
            'amount'     => 2000.00,
        ]);

        // 5. Draft Bill (excluded)
        AccountsBill::create([
            'company_id'  => $this->company->id,
            'vendor_id'   => $this->vendor->id,
            'bill_number' => 'BILL-DRAFT',
            'bill_date'   => '2026-12-07',
            'status'      => 'Draft',
            'currency'    => 'INR',
            'subtotal'    => 5000.00,
            'total'       => 5000.00,
        ]);

        // 6. Open Vendor Credit: subtotal 500, tax 45, total 545 (subtracted)
        $vc = AccountsVendorCredit::create([
            'company_id'         => $this->company->id,
            'vendor_id'          => $this->vendor->id,
            'vendor_name'        => 'Hello Supplies',
            'credit_note_number' => 'VC-001',
            'vendor_credit_date' => '2026-12-08',
            'status'             => 'Open',
            'currency'           => 'INR',
            'subtotal'           => 500.00,
            'tax_amount'         => 45.00,
            'total'              => 545.00,
        ]);
        AccountsVendorCreditItem::create([
            'vendor_credit_id' => $vc->id,
            'item_id'          => $this->item->id,
            'name'             => 'Office Laptop',
            'account'          => 'Office Supplies',
            'qty'              => 1.00,
            'rate'             => 500.00,
            'amount'           => 500.00,
        ]);

        // 7. Published Manual Journal (lowercase 'published', vendor contact): +300
        $journal = AccountsManualJournal::create([
            'company_id'    => $this->company->id,
            'journal_number'=> 'MJ-001',
            'journal_date'  => '2026-12-09',
            'currency_code' => 'INR',
            'status'        => 'published',
            'total_debit'   => 300.00,
            'total_credit'  => 300.00,
            'total'         => 300.00,
            'base_total'    => 300.00,
        ]);
        AccountsManualJournalLine::create([
            'journal_id'   => $journal->id,
            'line_order'   => 1,
            'account_id'   => $this->expenseAccount->id,
            'account_name' => 'Office Supplies',
            'contact_type' => 'vendor',
            'contact_id'   => $this->vendor->id,
            'contact_name' => 'Hello Supplies',
            'debit'        => 300.00,
            'credit'       => 0.00,
            'base_debit'   => 300.00,
            'base_credit'  => 0.00,
        ]);

        // 8. Previous period expense (2026-11-10): 400.00 for compare_with test
        AccountsExpense::create([
            'company_id'      => $this->company->id,
            'vendor_id'       => $this->vendor->id,
            'vendor_name'     => 'Hello Supplies',
            'expense_date'    => '2026-11-10',
            'expense_account' => 'Office Supplies',
            'amount'          => 400.00,
            'currency'        => 'INR',
            'status'          => 'Paid',
        ]);
    }

    public function test_form_options_returns_expected_structure(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/purchases-and-expenses/form-options');

        $res->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'date_ranges',
                    'compare_with_options',
                    'expense_statuses',
                    'category_filter_options',
                    'vendors',
                    'customers',
                    'items',
                    'expense_accounts',
                    'paid_through_accounts',
                    'currencies',
                ],
            ]);
    }

    public function test_purchases_by_vendor_aggregates_all_sources_and_compares_period(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/purchases-by-vendor?date_range=custom&date_from=2026-12-01&date_to=2026-12-31&compare_with=previous_period');

        $res->assertOk();
        $rows = collect($res->json('data.rows'));

        // Hello Supplies: 1000 (exp) + 1800 (bill) - 500 (vc) + 300 (journal) = 2600.00
        // With tax: 1000 + 1980 - 545 + 300 = 2735.00
        $hello = $rows->firstWhere('vendor_name', 'Hello Supplies');
        $this->assertNotNull($hello);
        $this->assertSame(1, $hello['expense_count']);
        $this->assertSame(1, $hello['bill_count']);
        $this->assertSame(1, $hello['vendor_credit_count']);
        $this->assertSame(1, $hello['journal_count']);
        $this->assertEquals(2600.00, $hello['amount']);
        $this->assertEquals(2735.00, $hello['amount_with_tax']);
        $this->assertEquals(400.00, $hello['previous_amount']);
        $this->assertEquals(2200.00, $hello['variance']);

        // Vendorless expense -> "Others": 500.00
        $others = $rows->firstWhere('vendor_name', 'Others');
        $this->assertNotNull($others);
        $this->assertEquals(500.00, $others['amount']);
    }

    public function test_purchases_by_item_calculates_quantity_net_amount_and_avg_price(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/purchases-by-item?date_range=custom&date_from=2026-12-01&date_to=2026-12-31');

        $res->assertOk();
        $row = collect($res->json('data.rows'))->firstWhere('item_name', 'Office Laptop');
        $this->assertNotNull($row);
        // Qty: 4 - 1 = 3; Amount: (2000 - 200) - 500 = 1300; With Tax: (1800 + 180) - 545 = 1435
        $this->assertEquals(3.0, $row['quantity_purchased']);
        $this->assertEquals(1300.00, $row['amount']);
        $this->assertEquals(1435.00, $row['amount_with_tax']);
        $this->assertEquals(433.33, $row['average_price']);
    }

    public function test_expense_details_expands_itemized_lines_and_filters_billable_status(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/expense-details?date_range=custom&date_from=2026-12-01&date_to=2026-12-31');

        $res->assertOk();
        $rows = collect($res->json('data.rows'));
        // 1 non-itemized + 2 itemized lines = 3 rows (Draft excluded)
        $this->assertCount(3, $rows);
        $this->assertEquals(1500.00, $res->json('data.summary.total_amount'));

        $billableRes = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/expense-details?date_range=custom&date_from=2026-12-01&date_to=2026-12-31&status=Billable');
        $billableRes->assertOk();
        $this->assertCount(1, $billableRes->json('data.rows'));
    }

    public function test_expenses_by_category_groups_correctly_and_supports_all_transactions(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/expenses-by-category?date_range=custom&date_from=2026-12-01&date_to=2026-12-31');

        $res->assertOk();
        $rows = collect($res->json('data.rows'));
        $this->assertEquals(1500.00, $res->json('data.summary.total_amount'));
        $office = $rows->firstWhere('category_name', 'Office Supplies');
        $this->assertEquals(1000.00, $office['amount']);

        // With all_transactions: Office Supplies adds 1800 (bill) + 300 (journal) = 3100
        $allRes = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/expenses-by-category?date_range=custom&date_from=2026-12-01&date_to=2026-12-31&filter_by=all_transactions');
        $allRes->assertOk();
        $officeAll = collect($allRes->json('data.rows'))->firstWhere('category_name', 'Office Supplies');
        $this->assertEquals(3100.00, $officeAll['amount']);
    }

    public function test_export_endpoints_return_ok(): void
    {
        foreach ([
            'purchases-by-vendor',
            'purchases-by-item',
            'expense-details',
            'expenses-by-category',
        ] as $slug) {
            $this->actingAs($this->user, 'api')
                ->get("/api/admin/accounts/reports/{$slug}/export?date_range=this_month")
                ->assertOk();

            $this->actingAs($this->user, 'api')
                ->get("/api/admin/accounts/reports/{$slug}/export/excel?date_range=this_month")
                ->assertOk();

            $this->actingAs($this->user, 'api')
                ->get("/api/admin/accounts/reports/{$slug}/export/pdf?date_range=this_month")
                ->assertOk();
        }
    }
}

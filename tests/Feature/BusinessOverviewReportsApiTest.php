<?php

namespace Tests\Feature;

use App\Models\AccountsBankAccount;
use App\Models\AccountsBankTransaction;
use App\Models\AccountsBill;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsExpense;
use App\Models\AccountsInvoice;
use App\Models\AccountsManualJournal;
use App\Models\AccountsManualJournalLine;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BusinessOverviewReportsApiTest extends TestCase
{
    protected Organization $organization;
    protected Company $company;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMinimalSqliteSchema();

        $this->organization = Organization::create(['name' => 'Mos Org']);
        $this->company = Company::create([
            'organization_id' => $this->organization->id,
            'name'            => 'Mos Tech',
        ]);
        $this->user = User::create([
            'company_id' => $this->company->id,
            'name'       => 'Test User',
            'email'      => 'test@example.com',
            'password'   => bcrypt('password'),
        ]);

        $bank = AccountsBankAccount::create([
            'company_id'   => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'HDFC Operating',
            'currency'     => 'INR',
            'is_active'    => true,
        ]);

        AccountsBankTransaction::create([
            'company_id'       => $this->company->id,
            'bank_account_id'  => $bank->id,
            'transaction_date' => now()->format('Y-m-d'),
            'transaction_type' => 'deposit',
            'amount'           => 50000,
            'status'           => 'cleared',
        ]);

        AccountsChartOfAccount::create([
            'company_id'   => $this->company->id,
            'account_name' => "Owner's Equity",
            'account_type' => 'Equity',
            'balance'      => 50000,
            'status'       => 'active',
        ]);

        AccountsInvoice::create([
            'company_id'     => $this->company->id,
            'customer_name'  => 'Acme Corp',
            'invoice_number' => 'INV-001',
            'invoice_date'   => now()->format('Y-m-d'),
            'due_date'       => now()->addDays(15)->format('Y-m-d'),
            'status'         => 'sent',
            'subtotal'       => 10000,
            'total'          => 10000,
            'balance_due'    => 10000,
        ]);

        AccountsBill::create([
            'company_id'  => $this->company->id,
            'vendor_name' => 'Vendor One',
            'bill_number' => 'BILL-001',
            'bill_date'   => now()->format('Y-m-d'),
            'due_date'    => now()->addDays(20)->format('Y-m-d'),
            'status'      => 'open',
            'subtotal'    => 3000,
            'total'       => 3000,
            'balance_due' => 3000,
        ]);

        AccountsExpense::create([
            'company_id'      => $this->company->id,
            'expense_date'    => now()->format('Y-m-d'),
            'expense_account' => 'Consultant Expense',
            'amount'          => 2000,
            'status'          => 'paid',
        ]);
    }

    private function createMinimalSqliteSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('organizations', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id')->nullable();
            $t->string('name')->nullable();
            $t->string('company_name')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('notifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->morphs('notifiable');
            $t->text('data');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });

        Schema::create('accounts_customers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('display_name')->nullable();
            $t->string('company_name')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_vendors', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('name')->nullable();
            $t->string('display_name')->nullable();
            $t->string('company_name')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_bank_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('account_type')->default('bank');
            $t->string('account_name');
            $t->string('bank_name')->nullable();
            $t->string('currency')->default('INR');
            $t->boolean('is_active')->default(true);
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_bank_transactions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('bank_account_id');
            $t->date('transaction_date');
            $t->string('transaction_type');
            $t->decimal('amount', 15, 2)->default(0);
            $t->string('status')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_chart_of_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('account_name');
            $t->string('account_type');
            $t->string('account_category')->default('equity');
            $t->text('description')->nullable();
            $t->decimal('balance', 15, 2)->default(0);
            $t->string('status')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_manual_journals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('journal_number');
            $t->date('journal_date');
            $t->string('reporting_method')->default('Accrual and Cash');
            $t->string('status')->default('published');
            $t->text('notes')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_manual_journal_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('journal_id');
            $t->unsignedSmallInteger('line_order')->default(0);
            $t->unsignedBigInteger('account_id')->nullable();
            $t->string('account_name');
            $t->text('description')->nullable();
            $t->decimal('debit', 15, 2)->default(0);
            $t->decimal('credit', 15, 2)->default(0);
            $t->decimal('base_debit', 15, 2)->default(0);
            $t->decimal('base_credit', 15, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('accounts_invoices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('customer_name')->nullable();
            $t->string('invoice_number')->nullable();
            $t->date('invoice_date');
            $t->date('due_date')->nullable();
            $t->string('status')->default('sent');
            $t->decimal('subtotal', 15, 2)->default(0);
            $t->decimal('discount_amount', 15, 2)->default(0);
            $t->decimal('tax_total', 15, 2)->default(0);
            $t->decimal('adjustment', 15, 2)->default(0);
            $t->decimal('total', 15, 2)->default(0);
            $t->decimal('balance_due', 15, 2)->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_invoice_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('invoice_id');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->decimal('amount', 15, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('accounts_bills', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('vendor_id')->nullable();
            $t->string('vendor_name')->nullable();
            $t->string('bill_number')->nullable();
            $t->date('bill_date');
            $t->date('due_date')->nullable();
            $t->string('status')->default('open');
            $t->decimal('subtotal', 15, 2)->default(0);
            $t->decimal('discount_amount', 15, 2)->default(0);
            $t->decimal('tax_total', 15, 2)->default(0);
            $t->decimal('total', 15, 2)->default(0);
            $t->decimal('balance_due', 15, 2)->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_bill_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('bill_id');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('account')->nullable();
            $t->decimal('amount', 15, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('accounts_expenses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('vendor_id')->nullable();
            $t->string('project')->nullable();
            $t->date('expense_date');
            $t->string('expense_account')->nullable();
            $t->decimal('amount', 15, 2)->default(0);
            $t->string('status')->default('paid');
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_expense_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('expense_id');
            $t->string('expense_account')->nullable();
            $t->decimal('amount', 15, 2)->default(0);
            $t->timestamps();
        });
    }

    public function test_profit_and_loss_schedule_iii_endpoint_and_exports(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/profit-and-loss-schedule-iii?date_range=this_month');

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.type', 'schedule_iii')
            ->assertJsonPath('data.summary.revenue_from_operations', 10000)
            ->assertJsonCount(4, 'data.columns')
            ->assertJsonCount(24, 'data.rows');

        $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/profit-and-loss-schedule-iii/form-options')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/profit-and-loss-schedule-iii/export?format=pdf')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/profit-and-loss-schedule-iii/export?format=xlsx')
            ->assertOk();
    }

    public function test_cash_flow_statement_endpoint_and_exports(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/cash-flow-statement?date_range=this_month');

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.type', 'vertical_statement')
            ->assertJsonStructure([
                'data' => [
                    'flatRows',
                    'summary' => [
                        'beginning_cash',
                        'operating_cash_flow',
                        'investing_cash_flow',
                        'financing_cash_flow',
                        'net_change_in_cash',
                        'ending_cash',
                    ],
                ],
            ]);

        $summary = $res->json('data.summary');
        $this->assertEquals(
            round($summary['beginning_cash'] + $summary['net_change_in_cash'], 2),
            round($summary['ending_cash'], 2)
        );

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/cash-flow-statement/export?format=pdf')
            ->assertOk();
    }

    public function test_balance_sheet_endpoints_and_exports(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/balance-sheet');

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.type', 'vertical_statement')
            ->assertJsonPath('data.summary.cash_and_equivalents', 50000)
            ->assertJsonPath('data.summary.accounts_receivable', 10000)
            ->assertJsonPath('data.summary.accounts_payable', 3000)
            ->assertJsonStructure(['data' => ['flatRows', 'summary']]);

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/balance-sheet/export?format=pdf')
            ->assertOk();
    }

    public function test_horizontal_balance_sheet_endpoint_and_exports(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/horizontal-balance-sheet');

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.type', 'horizontal_t')
            ->assertJsonPath('data.leftHeader', 'Liabilities & Equities')
            ->assertJsonPath('data.rightHeader', 'Assets')
            ->assertJsonStructure(['data' => ['leftRows', 'rightRows', 'leftTotal', 'rightTotal']]);

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/horizontal-balance-sheet/export?format=pdf')
            ->assertOk();
    }

    public function test_balance_sheet_schedule_iii_endpoint_and_exports(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/balance-sheet-schedule-iii');

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.type', 'schedule_iii')
            ->assertJsonCount(4, 'data.columns')
            ->assertJsonPath('data.summary.trade_receivables', 10000)
            ->assertJsonPath('data.summary.trade_payables', 3000)
            ->assertJsonPath('data.summary.cash_and_equivalents', 50000);

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/balance-sheet-schedule-iii/export?format=pdf')
            ->assertOk();
    }

    public function test_cash_flow_forecasting_endpoint_and_exports(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/cash-flow-forecasting?forecast_period=next_3_months&interval=monthly');

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.type', 'forecast')
            ->assertJsonCount(3, 'data.periods')
            ->assertJsonCount(4, 'data.summaryStats')
            ->assertJsonPath('data.summary.total_money_in', 10000)
            ->assertJsonPath('data.summary.total_money_out', 3000);

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/cash-flow-forecasting/export?format=pdf')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/cash-flow-forecasting/export?format=csv')
            ->assertOk();
    }

    public function test_admin_prefix_routes_work_for_all_six_reports(): void
    {
        $slugs = [
            'profit-and-loss-schedule-iii',
            'cash-flow-statement',
            'balance-sheet',
            'horizontal-balance-sheet',
            'balance-sheet-schedule-iii',
            'cash-flow-forecasting',
        ];

        foreach ($slugs as $slug) {
            $this->actingAs($this->user, 'api')
                ->getJson("/api/admin/accounts/reports/{$slug}")
                ->assertOk()
                ->assertJsonPath('status', 'success');
        }
    }

    public function test_horizontal_profit_and_loss_endpoint_and_exports(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/horizontal-profit-and-loss?date_range=this_month');

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.id', 'r3')
            ->assertJsonPath('data.type', 'horizontal_t')
            ->assertJsonPath('data.leftHeader', 'Expense')
            ->assertJsonPath('data.rightHeader', 'Income')
            ->assertJsonPath('data.summary.operating_income', 10000)
            ->assertJsonPath('data.summary.cost_of_goods_sold', 3000)
            ->assertJsonPath('data.summary.operating_expense', 2000)
            ->assertJsonPath('data.summary.net_profit_loss', 5000)
            ->assertJsonStructure(['data' => ['leftRows', 'rightRows', 'leftTotal', 'rightTotal', 'summary']]);

        $this->assertEquals(
            round($res->json('data.leftTotal'), 2),
            round($res->json('data.rightTotal'), 2)
        );

        $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/horizontal-profit-and-loss/form-options')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/horizontal-profit-and-loss/export?format=pdf')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/horizontal-profit-and-loss/export?format=xlsx')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/horizontal-profit-and-loss/export?format=csv')
            ->assertOk();
    }

    public function test_business_performance_ratios_endpoint_and_exports(): void
    {
        $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/business-performance-ratios/form-options')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonStructure(['data' => ['ratio_types', 'month_ranges', 'report_basis_options']]);

        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/business-performance-ratios?ratio_type=current_ratio&month_range=this_year');

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.id', 'r8')
            ->assertJsonPath('data.type', 'tabular_report')
            ->assertJsonPath('data.ratio_type', 'current_ratio')
            ->assertJsonCount(5, 'data.summaryStats')
            ->assertJsonCount(12, 'data.rows');

        foreach (['quick_ratio', 'gross_profit_margin', 'net_profit_margin', 'debt_to_equity'] as $ratio) {
            $this->actingAs($this->user, 'api')
                ->getJson("/api/employee/accounts/reports/business-performance-ratios?ratio_type={$ratio}&month_range=last_6_months")
                ->assertOk()
                ->assertJsonPath('data.ratio_type', $ratio);
        }

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/business-performance-ratios/export?format=pdf')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/business-performance-ratios/export?format=xlsx')
            ->assertOk();
    }

    public function test_movement_of_equity_endpoint_and_exports(): void
    {
        $equityCoa = AccountsChartOfAccount::where('company_id', $this->company->id)
            ->where('account_name', "Owner's Equity")
            ->first();
        $equityCoa->update(['balance' => 60000, 'description' => 'Initial capital']);

        $journal = AccountsManualJournal::create([
            'company_id'       => $this->company->id,
            'journal_number'   => 'MJ-001',
            'journal_date'     => now()->format('Y-m-d'),
            'reporting_method' => 'Accrual and Cash',
            'status'           => 'published',
            'notes'            => 'Capital infusion',
        ]);

        AccountsManualJournalLine::create([
            'journal_id'   => $journal->id,
            'account_id'   => $equityCoa->id,
            'account_name' => "Owner's Equity",
            'credit'       => 10000,
            'base_credit'  => 10000,
        ]);

        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/movement-of-equity?date_range=this_month&compare_with=monthly&compare_periods=3');

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.id', 'r10')
            ->assertJsonPath('data.type', 'vertical_statement')
            ->assertJsonCount(4, 'data.periods')
            ->assertJsonPath('data.summary.opening_balance', 50000)
            ->assertJsonPath('data.summary.current_year_earnings', 5000)
            ->assertJsonPath('data.summary.net_changes_in_equity', 15000)
            ->assertJsonPath('data.summary.closing_balance', 65000)
            ->assertJsonStructure(['data' => ['flatRows', 'matrix_rows', 'periods', 'columns', 'summary']]);

        $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/reports/movement-of-equity/form-options')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/movement-of-equity/export?format=pdf&compare_with=monthly&compare_periods=3')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/movement-of-equity/export?format=xlsx&compare_with=monthly&compare_periods=3')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/employee/accounts/reports/movement-of-equity/export?format=csv')
            ->assertOk();
    }

    public function test_all_route_prefixes_work_for_new_three_reports(): void
    {
        $newSlugs = [
            'horizontal-profit-and-loss',
            'business-performance-ratios',
            'movement-of-equity',
        ];

        foreach ($newSlugs as $slug) {
            foreach ([
                "/api/admin/accounts/reports/{$slug}",
                "/api/admin/accounts/business-overview/{$slug}",
                "/api/accounts/reports/{$slug}",
                "/api/employee/accounts/reports/{$slug}",
            ] as $url) {
                $this->actingAs($this->user, 'api')
                    ->getJson($url)
                    ->assertOk()
                    ->assertJsonPath('status', 'success');
            }
        }
    }
}

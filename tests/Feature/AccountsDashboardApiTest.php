<?php

namespace Tests\Feature;

use App\Models\AccountsBankAccount;
use App\Models\AccountsBankTransaction;
use App\Models\AccountsBill;
use App\Models\AccountsExpense;
use App\Models\AccountsInvoice;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AccountsDashboardApiTest extends TestCase
{
    protected Organization $organization;
    protected Company $company;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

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

        Schema::create('accounts_bank_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('account_type')->default('bank');
            $t->string('account_name');
            $t->string('bank_name')->nullable();
            $t->string('currency')->default('INR');
            $t->boolean('is_primary')->default(false);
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

        Schema::create('accounts_invoices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('invoice_number')->nullable();
            $t->date('invoice_date');
            $t->date('due_date')->nullable();
            $t->string('status')->default('sent');
            $t->decimal('subtotal', 15, 2)->default(0);
            $t->decimal('discount_amount', 15, 2)->default(0);
            $t->decimal('tax_total', 15, 2)->default(0);
            $t->decimal('total', 15, 2)->default(0);
            $t->decimal('amount_paid', 15, 2)->default(0);
            $t->decimal('balance_due', 15, 2)->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_bills', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('bill_number')->nullable();
            $t->date('bill_date');
            $t->date('due_date')->nullable();
            $t->string('status')->default('open');
            $t->decimal('subtotal', 15, 2)->default(0);
            $t->decimal('discount_amount', 15, 2)->default(0);
            $t->decimal('tax_total', 15, 2)->default(0);
            $t->decimal('total', 15, 2)->default(0);
            $t->decimal('amount_paid', 15, 2)->default(0);
            $t->decimal('balance_due', 15, 2)->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_expenses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->date('expense_date');
            $t->string('expense_account')->nullable();
            $t->decimal('amount', 15, 2)->default(0);
            $t->string('status')->default('paid');
            $t->softDeletes();
            $t->timestamps();
        });

        $this->organization = Organization::create(['name' => 'Mos Org']);
        $this->company = Company::create([
            'organization_id' => $this->organization->id,
            'name'            => 'Mos Tech',
        ]);
        $this->user = User::create([
            'company_id' => $this->company->id,
            'name'       => 'Test User',
            'email'      => 'dashboard@example.com',
            'password'   => bcrypt('password'),
        ]);

        $bank = AccountsBankAccount::create([
            'company_id'   => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'SrvKuber Bank',
            'bank_name'    => 'SrvKuber',
            'currency'     => 'INR',
            'is_primary'   => true,
            'is_active'    => true,
        ]);

        AccountsBankTransaction::create([
            'company_id'       => $this->company->id,
            'bank_account_id'  => $bank->id,
            'transaction_date' => now()->format('Y-m-d'),
            'transaction_type' => 'deposit',
            'amount'           => 75000,
            'status'           => 'cleared',
        ]);

        AccountsInvoice::create([
            'company_id'     => $this->company->id,
            'invoice_number' => 'INV-101',
            'invoice_date'   => now()->format('Y-m-d'),
            'due_date'       => now()->subDays(10)->format('Y-m-d'),
            'status'         => 'overdue',
            'subtotal'       => 10000,
            'total'          => 10000,
            'amount_paid'    => 2000,
            'balance_due'    => 8000,
        ]);

        AccountsBill::create([
            'company_id'  => $this->company->id,
            'bill_number' => 'BILL-101',
            'bill_date'   => now()->format('Y-m-d'),
            'due_date'    => now()->addDays(5)->format('Y-m-d'),
            'status'      => 'open',
            'subtotal'    => 4000,
            'total'       => 4000,
            'amount_paid' => 1000,
            'balance_due' => 3000,
        ]);

        AccountsExpense::create([
            'company_id'      => $this->company->id,
            'expense_date'    => now()->format('Y-m-d'),
            'expense_account' => 'Software',
            'amount'          => 1500,
            'status'          => 'paid',
        ]);
    }

    public function test_admin_accounts_dashboard_returns_all_widgets(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/dashboard');

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.kpis.total_receivables', 8000)
            ->assertJsonPath('data.kpis.overdue_receivable', 8000)
            ->assertJsonPath('data.kpis.total_payables', 3000)
            ->assertJsonPath('data.kpis.net_revenue', 4500)
            ->assertJsonPath('data.invoices.paid', 2000)
            ->assertJsonPath('data.invoices.overdue', 8000)
            ->assertJsonPath('data.bills.paid', 1000)
            ->assertJsonPath('data.bills.due_soon', 3000)
            ->assertJsonPath('data.bank_accounts.statement_balance', 75000)
            ->assertJsonCount(5, 'data.receivables_aging.buckets')
            ->assertJsonCount(6, 'data.net_cashflow.labels')
            ->assertJsonCount(6, 'data.profit_and_loss.labels');
    }

    public function test_dashboard_exports_and_employee_alias_work(): void
    {
        $this->actingAs($this->user, 'api')
            ->getJson('/api/employee/accounts/dashboard')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->actingAs($this->user, 'api')
            ->get('/api/admin/accounts/dashboard/export?format=pdf')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/admin/accounts/dashboard/export?format=xlsx')
            ->assertOk();
    }
}

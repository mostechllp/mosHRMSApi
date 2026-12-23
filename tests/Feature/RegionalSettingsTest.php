<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\Offboarding;
use App\Models\OffboardingSettlement;
use App\Models\OnboardingEmployee;
use App\Models\Organization;
use App\Models\Payroll;
use App\Models\Project;
use App\Models\RegionalSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\CurrencyConversionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RegionalSettingsTest extends TestCase
{
    protected Organization $organization;
    protected Company $company;
    protected Role $adminRole;
    protected Role $employeeRole;
    protected User $adminUser;
    protected User $regularUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMinimalSqliteSchema();

        $migration = require database_path('migrations/2026_12_22_000001_create_regional_settings_table.php');
        $migration->up();

        $this->organization = Organization::create(['name' => 'Mos Organization']);
        $this->company = Company::create([
            'organization_id' => $this->organization->id,
            'company_name'    => 'Mos Tech',
            'country'         => 'India',
        ]);

        $this->adminRole = Role::create(['name' => 'Admin']);
        $this->employeeRole = Role::create(['name' => 'Employee']);

        $this->adminUser = User::create([
            'company_id' => $this->company->id,
            'role_id'    => $this->adminRole->id,
            'type'       => 'admin',
            'name'       => 'Admin User',
            'email'      => 'admin@example.com',
            'password'   => bcrypt('password'),
            'status'     => 'active',
        ]);

        $this->regularUser = User::create([
            'company_id' => $this->company->id,
            'role_id'    => $this->employeeRole->id,
            'type'       => 'employee',
            'name'       => 'Regular Employee',
            'email'      => 'employee@example.com',
            'password'   => bcrypt('password'),
            'status'     => 'active',
        ]);
    }

    public function test_unauthenticated_user_cannot_access_regional_settings(): void
    {
        $this->getJson('/api/settings/regional')->assertStatus(401);
        $this->postJson('/api/admin/settings/regional', [
            'country'          => 'United Arab Emirates',
            'default_currency' => 'AED',
        ])->assertStatus(401);
    }

    public function test_any_authenticated_user_can_get_regional_settings(): void
    {
        $response = $this->actingAs($this->regularUser, 'api')
            ->getJson('/api/settings/regional');

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.country', 'United Arab Emirates')
            ->assertJsonPath('data.default_currency', 'AED')
            ->assertJsonPath('data.preview', 'AED 123,456.50');

        $this->assertNotEmpty($response->json('data.countries'));
        $this->assertNotEmpty($response->json('data.currencies'));
    }

    public function test_non_admin_user_cannot_update_regional_settings(): void
    {
        $response = $this->actingAs($this->regularUser, 'api')
            ->postJson('/api/admin/settings/regional', [
                'country'          => 'United Arab Emirates',
                'default_currency' => 'AED',
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('status', 'error');
    }

    public function test_frankfurter_api_is_used_for_ecb_supported_currencies(): void
    {
        Http::fake([
            'api.frankfurter.app/*' => Http::response([
                'amount' => 1.0,
                'base'   => 'USD',
                'date'   => '2026-12-22',
                'rates'  => ['EUR' => 0.91],
            ], 200),
        ]);

        $service = app(CurrencyConversionService::class);
        $rateInfo = $service->getExchangeRate('USD', 'EUR', true);

        $this->assertSame(0.91, $rateInfo['rate']);
        $this->assertSame('frankfurter', $rateInfo['source']);
    }

    public function test_admin_update_converts_all_hrms_monetary_records_using_live_rates(): void
    {
        // Initial setting is INR
        RegionalSetting::create([
            'company_id'       => $this->company->id,
            'country'          => 'India',
            'default_currency' => 'INR',
        ]);

        $employee = Employee::create([
            'user_id'     => $this->regularUser->id,
            'first_name'  => 'John',
            'last_name'   => 'Doe',
            'currency'    => 'INR',
            'hourly_rate' => 1000.00,
        ]);

        $salaryComp = EmployeeSalaryComponent::create([
            'employee_id'    => $employee->id,
            'component_name' => 'Basic Salary',
            'value'          => 50000.00,
        ]);

        $project = Project::create([
            'project_name' => 'HRMS Portal',
            'budget'       => 200000.00,
        ]);

        DB::table('employee_project')->insert([
            'project_id'  => $project->id,
            'employee_id' => $employee->id,
            'hourly_rate' => 1500.00,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $payroll = Payroll::create([
            'user_id'          => $this->regularUser->id,
            'pay_period_month' => 12,
            'pay_period_year'  => 2026,
            'gross_salary'     => 50000.00,
            'overtime'         => 2000.00,
            'deductions'       => 1000.00,
            'net_pay'          => 51000.00,
            'currency'         => 'INR',
            'status'           => 'completed',
            'data'             => [
                'step_2' => [
                    'gross_salary'       => 50000.00,
                    'net_salary'         => 51000.00,
                    'location_breakdown' => [
                        [
                            'location_name'     => 'Default',
                            'subtotal'          => 50000.00,
                            'currency'          => ['code' => 'INR', 'symbol' => '₹'],
                            'salary_components' => [
                                ['name' => 'Basic Salary', 'amount' => 50000.00],
                            ],
                        ],
                    ],
                ],
                'step_3' => [
                    'total_overtime_amount' => 2000.00,
                    'overtime_details'      => [
                        ['amount' => 2000.00, 'currency' => 'INR'],
                    ],
                ],
                'step_4' => [
                    'total_deductions' => 1000.00,
                    'deductions'       => [
                        ['name' => 'Tax', 'amount' => 1000.00, 'currency' => 'INR'],
                    ],
                ],
            ],
        ]);

        $offboarding = Offboarding::create([
            'employee_id'      => $employee->id,
            'last_working_day' => '2026-12-31',
            'status'           => 'pending_settlement',
        ]);

        $settlement = OffboardingSettlement::create([
            'offboarding_id'   => $offboarding->id,
            'total_payable'    => 100000.00,
            'total_deductions' => 5000.00,
            'net_payable'      => 95000.00,
            'status'           => 'pending',
            'deductions'       => [
                ['name' => 'Notice Recovery', 'amount' => 5000.00],
            ],
        ]);

        $onboarding = OnboardingEmployee::create([
            'employee_id' => $employee->id,
            'user_id'     => $this->regularUser->id,
            'salary_data' => [
                'currency'          => 'INR',
                'gross_salary'      => 50000.00,
                'salary_components' => [
                    ['component_name' => 'Basic', 'value' => 50000.00],
                ],
            ],
        ]);

        // Mock open.er-api (called for INR -> AED since ECB/Frankfurter doesn't carry AED)
        Http::fake([
            'open.er-api.com/*' => Http::response([
                'result'                => 'success',
                'time_last_update_unix' => 1797897600,
                'rates'                 => ['AED' => 0.044],
            ], 200),
        ]);

        $response = $this->actingAs($this->adminUser, 'api')
            ->postJson('/api/admin/settings/regional', [
                'country'          => 'United Arab Emirates',
                'default_currency' => 'AED',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.country', 'United Arab Emirates')
            ->assertJsonPath('data.default_currency', 'AED')
            ->assertJsonPath('data.preview', 'AED 123,456.50')
            ->assertJsonPath('data.conversion.converted', true)
            ->assertJsonPath('data.conversion.from_currency', 'INR')
            ->assertJsonPath('data.conversion.to_currency', 'AED')
            ->assertJsonPath('data.conversion.exchange_rate', 0.044)
            ->assertJsonPath('data.conversion.rate_source', 'open_er_api');

        $employee->refresh();
        $salaryComp->refresh();
        $project->refresh();
        $payroll->refresh();
        $settlement->refresh();
        $onboarding->refresh();
        $this->company->refresh();

        $this->assertSame('AED', $employee->currency);
        $this->assertEquals(44.00, (float) $employee->hourly_rate);
        $this->assertEquals(2200.00, (float) $salaryComp->value);
        $this->assertEquals(8800.00, (float) $project->budget);

        $pivotRate = DB::table('employee_project')
            ->where('employee_id', $employee->id)
            ->value('hourly_rate');
        $this->assertEquals(66.00, (float) $pivotRate);

        $this->assertSame('AED', $payroll->currency);
        $this->assertEquals(2200.00, (float) $payroll->gross_salary);
        $this->assertEquals(88.00, (float) $payroll->overtime);
        $this->assertEquals(44.00, (float) $payroll->deductions);
        $this->assertEquals(2244.00, (float) $payroll->net_pay);
        $this->assertSame('AED', $payroll->data['step_2']['location_breakdown'][0]['currency']['code']);
        $this->assertEquals(2200.00, (float) $payroll->data['step_2']['location_breakdown'][0]['subtotal']);

        $this->assertEquals(4400.00, (float) $settlement->total_payable);
        $this->assertEquals(220.00, (float) $settlement->total_deductions);
        $this->assertEquals(4180.00, (float) $settlement->net_payable);
        $this->assertEquals(220.00, (float) $settlement->deductions[0]['amount']);

        $this->assertSame('AED', $onboarding->salary_data['currency']);
        $this->assertEquals(2200.00, (float) $onboarding->salary_data['gross_salary']);
        $this->assertEquals(2200.00, (float) $onboarding->salary_data['salary_components'][0]['value']);

        $this->assertSame('AED', $this->company->default_currency);
        $this->assertSame('United Arab Emirates', $this->company->country);

        // Verify GET /api/settings/regional reflects new settings
        $this->actingAs($this->regularUser, 'api')
            ->getJson('/api/settings/regional')
            ->assertStatus(200)
            ->assertJsonPath('data.country', 'United Arab Emirates')
            ->assertJsonPath('data.default_currency', 'AED');
    }

    public function test_project_cost_endpoint_reflects_updated_default_currency(): void
    {
        RegionalSetting::create([
            'company_id'       => $this->company->id,
            'country'          => 'India',
            'default_currency' => 'INR',
        ]);

        Schema::create('project_time_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('employee_id');
            $t->date('date');
            $t->integer('time_taken_minutes')->default(0);
            $t->timestamps();
        });

        $project = Project::create([
            'project_name' => 'Mobile HRMS App',
            'client_name'  => 'Client A',
            'status'       => 'Active',
            'budget'       => 100000.00,
        ]);

        $response = $this->actingAs($this->adminUser, 'api')
            ->getJson('/api/admin/projects/cost');

        $response->assertStatus(200)
            ->assertJsonPath('data.currency', 'INR')
            ->assertJsonPath('data.projects.0.currency', 'INR')
            ->assertJsonPath('data.projects.0.budget_formatted', 'INR 100,000.00');
    }

    public function test_accounts_and_crm_modules_use_regional_settings_default_currency(): void
    {
        RegionalSetting::create([
            'company_id'       => $this->company->id,
            'country'          => 'Saudi Arabia',
            'default_currency' => 'SAR',
        ]);

        Schema::create('accounts_customers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('display_name')->nullable();
            $t->string('base_currency')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_vendors', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('display_name')->nullable();
            $t->string('currency')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_currency_adjustments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->date('adjustment_date')->nullable();
            $t->string('base_currency')->nullable();
            $t->string('currency_code')->nullable();
            $t->string('currency_name')->nullable();
            $t->decimal('exchange_rate', 16, 6)->nullable();
            $t->decimal('gain_loss', 12, 2)->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_budgets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('name')->nullable();
            $t->string('fiscal_year')->nullable();
            $t->string('budget_period')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('accounts_chart_of_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('account_name')->nullable();
            $t->string('account_type')->nullable();
            $t->string('account_category')->nullable();
            $t->string('currency')->nullable();
            $t->string('status')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('product_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('product_units', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('product_currencies', function (Blueprint $t) {
            $t->id();
            $t->string('code');
            $t->string('symbol');
            $t->string('name');
            $t->boolean('is_default')->default(false);
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('product_tax_rates', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->decimal('rate', 8, 2);
            $t->boolean('is_default')->default(false);
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('code')->nullable();
            $t->string('type')->nullable();
            $t->unsignedBigInteger('category_id')->nullable();
            $t->text('description')->nullable();
            $t->string('unit')->nullable();
            $t->decimal('default_price', 12, 2)->nullable();
            $t->string('currency')->nullable();
            $t->decimal('tax_rate', 8, 2)->nullable();
            $t->string('status')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        // Accounts endpoints
        $this->actingAs($this->adminUser, 'api')
            ->getJson('/api/accounts/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.base_currency', 'SAR');

        $this->actingAs($this->adminUser, 'api')
            ->getJson('/api/accounts/budgets/form-options')
            ->assertStatus(200)
            ->assertJsonPath('data.base_currency', 'SAR');

        $this->actingAs($this->adminUser, 'api')
            ->getJson('/api/accounts/currency-adjustments/form-options')
            ->assertStatus(200)
            ->assertJsonPath('data.base_currency', 'SAR');

        $this->actingAs($this->adminUser, 'api')
            ->getJson('/api/accounts/business-overview/profit-and-loss/form-options')
            ->assertStatus(200)
            ->assertJsonPath('data.base_currency', 'SAR');

        // AccountsCustomer accessor & Opportunity formatting
        $cust = new \App\Models\AccountsCustomer(['company_id' => $this->company->id, 'display_name' => 'SAR Cust']);
        $this->assertSame('SAR', $cust->base_currency);

        $opp = new \App\Models\Opportunity(['estimated_value' => 25000]);
        $this->assertSame('SAR 25K', $opp->formatted_value);

        // CRM StoreProductRequest defaults currency to SAR
        $prodRes = $this->actingAs($this->adminUser, 'api')
            ->postJson('/api/admin/crm/products', ['name' => 'Cloud HR', 'code' => 'CHR-001'])
            ->assertStatus(201);
        $this->assertSame('SAR', $prodRes->json('data.currency'));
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
            $t->string('company_name')->nullable();
            $t->string('country')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('role_id')->nullable();
            $t->string('type')->nullable();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('currency')->nullable();
            $t->decimal('hourly_rate', 10, 2)->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('employee_salary_components', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id');
            $t->string('component_name');
            $t->decimal('value', 10, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('projects', function (Blueprint $t) {
            $t->id();
            $t->string('project_name');
            $t->string('client_name')->nullable();
            $t->string('status')->nullable();
            $t->decimal('budget', 12, 2)->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('employee_project', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('employee_id');
            $t->decimal('hourly_rate', 10, 2)->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('payrolls', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->integer('pay_period_month')->nullable();
            $t->integer('pay_period_year')->nullable();
            $t->decimal('gross_salary', 12, 2)->nullable();
            $t->decimal('overtime', 12, 2)->nullable();
            $t->decimal('deductions', 12, 2)->nullable();
            $t->decimal('net_pay', 12, 2)->nullable();
            $t->string('currency')->nullable();
            $t->string('status')->nullable();
            $t->integer('current_step')->nullable();
            $t->json('data')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('offboardings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id');
            $t->date('last_working_day')->nullable();
            $t->string('status')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('offboarding_settlements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('offboarding_id');
            $t->decimal('total_payable', 12, 2)->default(0);
            $t->decimal('total_deductions', 12, 2)->default(0);
            $t->decimal('net_payable', 12, 2)->default(0);
            $t->string('status')->nullable();
            $t->text('remarks')->nullable();
            $t->json('deductions')->nullable();
            $t->timestamps();
        });

        Schema::create('onboarding_employees', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->json('salary_data')->nullable();
            $t->timestamps();
        });

        Schema::create('accounts_report_definitions', function (Blueprint $t) {
            $t->id();
            $t->string('route_path')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
    }
}

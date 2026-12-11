<?php

namespace Tests\Feature;

use App\Models\AccountsCustomer;
use App\Models\AccountsExpense;
use App\Models\AccountsProject;
use App\Models\AccountsProjectTask;
use App\Models\AccountsProjectTimeLog;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectsTimesheetReportApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;
    protected AccountsCustomer $customer;
    protected AccountsProject $project;
    protected AccountsProjectTask $task;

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
            'name'       => 'John Staff',
        ]);

        $this->customer = AccountsCustomer::create([
            'company_id'   => $this->company->id,
            'display_name' => 'Acme Client',
            'company_name' => 'Acme Client',
        ]);

        $this->project = AccountsProject::create([
            'company_id'     => $this->company->id,
            'project_name'   => 'HRMS Portal',
            'project_code'   => 'PRJ-001',
            'customer_id'    => $this->customer->id,
            'customer_name'  => 'Acme Client',
            'billing_method' => 'Hourly Rate Per Task',
            'rate_per_hour'  => 1000.00,
            'budget_hours'   => 100.00,
            'revenue_budget' => 100000.00,
            'cost_budget'    => 50000.00,
            'status'         => 'active',
        ]);

        $this->task = AccountsProjectTask::create([
            'project_id'    => $this->project->id,
            'name'          => 'Backend API',
            'billable'      => true,
            'rate_per_hour' => 1200.00,
        ]);

        // 1. Billed log: 2 hours (7200s) -> 2 * 1200 = 2400
        AccountsProjectTimeLog::create([
            'company_id'       => $this->company->id,
            'project_id'       => $this->project->id,
            'task_id'          => $this->task->id,
            'task_name'        => 'Backend API',
            'user_id'          => $this->user->id,
            'user_name'        => 'John Staff',
            'date'             => '2026-12-05',
            'duration_seconds' => 7200,
            'billable'         => true,
            'billed'           => true,
            'status'           => 'billed',
            'notes'            => 'Built reports API',
        ]);

        // 2. Unbilled log: 1.5 hours (5400s) -> 1.5 * 1200 = 1800
        AccountsProjectTimeLog::create([
            'company_id'       => $this->company->id,
            'project_id'       => $this->project->id,
            'task_id'          => $this->task->id,
            'task_name'        => 'Backend API',
            'user_id'          => $this->user->id,
            'user_name'        => 'John Staff',
            'date'             => '2026-12-06',
            'duration_seconds' => 5400,
            'billable'         => true,
            'billed'           => false,
            'status'           => 'unbilled',
            'notes'            => 'Added filters',
        ]);

        // 3. Non-billable log: 0.5 hours (1800s) -> 0
        AccountsProjectTimeLog::create([
            'company_id'       => $this->company->id,
            'project_id'       => $this->project->id,
            'task_id'          => $this->task->id,
            'task_name'        => 'Backend API',
            'user_id'          => $this->user->id,
            'user_name'        => 'John Staff',
            'date'             => '2026-12-07',
            'duration_seconds' => 1800,
            'billable'         => false,
            'billed'           => false,
            'status'           => 'non_billable',
            'notes'            => 'Internal sync',
        ]);

        // 4. Project expense (cost = 1000.00)
        AccountsExpense::create([
            'company_id'      => $this->company->id,
            'expense_date'    => '2026-12-07',
            'expense_account' => 'Software & Subscriptions',
            'project'         => 'HRMS Portal',
            'amount'          => 1000.00,
            'currency'        => 'INR',
            'status'          => 'Paid',
        ]);
    }

    public function test_form_options_returns_expected_structure(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/projects-timesheet/form-options');

        $res->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'date_ranges',
                    'group_by_options',
                    'timesheet_status_options',
                    'project_status_options',
                    'billing_methods',
                    'projects',
                    'customers',
                    'tasks',
                    'staff',
                ],
            ]);
    }

    public function test_timesheet_details_calculates_hhmm_summary_and_groups(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/timesheet-details?date_range=custom&date_from=2026-12-01&date_to=2026-12-31&group_by=project');

        $res->assertOk();
        // Total: 7200 + 5400 + 1800 = 14400s = 04:00
        $this->assertSame('04:00', $res->json('data.summary.logged_hours'));
        $this->assertSame('02:00', $res->json('data.summary.billed_hours'));
        $this->assertSame('01:30', $res->json('data.summary.unbilled_hours'));
        $this->assertSame('00:30', $res->json('data.summary.non_billable_hours'));
        $this->assertCount(3, $res->json('data.rows'));
        $this->assertCount(1, $res->json('data.meta.groups'));
    }

    public function test_timesheet_profitability_summary_calculates_billing_cost_and_profit(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/timesheet-profitability-summary?date_range=custom&date_from=2026-12-01&date_to=2026-12-31');

        $res->assertOk();
        $row = collect($res->json('data.rows'))->firstWhere('project_name', 'HRMS Portal');
        $this->assertNotNull($row);
        // Billing: 2400 + 1800 = 4200; Cost: 1000; Profit: 3200
        $this->assertSame('04:00', $row['logged_hours']);
        $this->assertEquals(4200.00, $row['billing_amount']);
        $this->assertEquals(1000.00, $row['total_cost']);
        $this->assertEquals(3200.00, $row['profit']);
    }

    public function test_project_summary_calculates_hours_and_amounts(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/project-summary?date_range=custom&date_from=2026-12-01&date_to=2026-12-31');

        $res->assertOk();
        $row = collect($res->json('data.rows'))->firstWhere('project_name', 'HRMS Portal');
        $this->assertNotNull($row);
        $this->assertSame('04:00', $row['logged_hours']);
        $this->assertSame('02:00', $row['billed_hours']);
        $this->assertSame('01:30', $row['unbilled_hours']);
        $this->assertEquals(4200.00, $row['logged_amount']);
        $this->assertEquals(2400.00, $row['billed_amount']);
        $this->assertEquals(1800.00, $row['unbilled_amount']);
    }

    public function test_projects_timesheet_exports_return_ok(): void
    {
        foreach ([
            'timesheet-details',
            'timesheet-profitability-summary',
            'project-summary',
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

<?php

namespace Tests\Feature;

use App\Jobs\RunScheduledReportJob;
use App\Models\AccountsCustomReport;
use App\Models\AccountsInvoice;
use App\Models\AccountsReportDefinition;
use App\Models\AccountsReportSchedule;
use App\Models\Company;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccountsReportDefinitionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AccountsReportsHubApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;
    private Company $companyB;
    private User $userA1;
    private User $userA2;
    private User $userB1;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organization::create(['name' => 'Mos Org']);
        $this->companyA = Company::create(['organization_id' => $org->id, 'name' => 'Company A']);
        $this->companyB = Company::create(['organization_id' => $org->id, 'name' => 'Company B']);

        $role = Role::create(['name' => 'Accountant', 'company_id' => $this->companyA->id]);

        $this->userA1 = User::create([
            'username'   => 'jeevan',
            'email'      => 'jeevan@companya.com',
            'password'   => bcrypt('password'),
            'company_id' => $this->companyA->id,
            'role_id'    => $role->id,
            'status'     => 'active',
        ]);

        $this->userA2 = User::create([
            'username'   => 'ananya',
            'email'      => 'ananya@companya.com',
            'password'   => bcrypt('password'),
            'company_id' => $this->companyA->id,
            'role_id'    => $role->id,
            'status'     => 'active',
        ]);

        $this->userB1 = User::create([
            'username'   => 'other',
            'email'      => 'other@companyb.com',
            'password'   => bcrypt('password'),
            'company_id' => $this->companyB->id,
            'status'     => 'active',
        ]);

        $this->seed(AccountsReportDefinitionSeeder::class);
    }

    public function test_home_lists_seeded_reports_and_favorites_toggle_works(): void
    {
        $this->actingAs($this->userA1, 'api');

        $home = $this->getJson('/api/accounts/reports/hub/home');
        $home->assertOk()->assertJsonPath('status', 'success');
        $this->assertGreaterThan(50, $home->json('data.total_count'));

        $def = AccountsReportDefinition::where('slug', 'ar-aging-summary')->firstOrFail();

        $this->postJson('/api/accounts/reports/hub/favorites/toggle', [
            'report_type' => 'system',
            'report_id'   => $def->id,
        ])->assertOk()->assertJsonPath('data.is_favorite', true);

        $favs = $this->getJson('/api/accounts/reports/hub/favorites');
        $favs->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->assertEquals('AR Aging Summary', $favs->json('data.items.0.name'));

        // Unstar
        $this->postJson('/api/accounts/reports/hub/favorites/toggle', [
            'report_type' => 'system',
            'report_id'   => $def->id,
        ])->assertOk()->assertJsonPath('data.is_favorite', false);
    }

    public function test_create_custom_report_from_scratch_and_share_with_colleague(): void
    {
        AccountsInvoice::create([
            'company_id'     => $this->companyA->id,
            'invoice_number' => 'INV-1001',
            'invoice_date'   => now()->toDateString(),
            'due_date'       => now()->addDays(15)->toDateString(),
            'status'         => 'overdue',
            'total'          => 75000,
            'balance_due'    => 75000,
        ]);

        AccountsInvoice::create([
            'company_id'     => $this->companyB->id,
            'invoice_number' => 'INV-B-9999',
            'invoice_date'   => now()->toDateString(),
            'due_date'       => now()->addDays(15)->toDateString(),
            'status'         => 'overdue',
            'total'          => 99999,
            'balance_due'    => 99999,
        ]);

        $this->actingAs($this->userA1, 'api');

        $res = $this->postJson('/api/accounts/reports/hub/custom', [
            'creation_mode' => 'from_scratch',
            'base_module'   => 'invoices',
            'name'          => 'Overdue High Value',
            'category'      => 'Receivables',
            'report_config' => [
                'columns' => ['invoice_number', 'status', 'total', 'balance_due'],
                'filters' => [
                    ['field' => 'status', 'operator' => '=', 'value' => 'overdue'],
                ],
            ],
            'share' => [
                'share_scope'      => 'specific_users',
                'permission_level' => 'view_only',
                'user_ids'         => [$this->userA2->id],
            ],
        ]);

        $res->assertCreated();
        $customId = $res->json('data.id');

        // Run as owner -> only Company A invoice returned
        $run = $this->postJson("/api/accounts/reports/hub/custom/{$customId}/run");
        $run->assertOk();
        $this->assertCount(1, $run->json('data.rows'));
        $this->assertEquals('INV-1001', $run->json('data.rows.0.invoice_number'));

        // Shared user A2 sees it in Shared Reports and can run it, but cannot export (view_only)
        $this->actingAs($this->userA2, 'api');
        $this->getJson('/api/accounts/reports/hub/shared')->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->postJson("/api/accounts/reports/hub/custom/{$customId}/run")->assertOk();
        $this->getJson("/api/accounts/reports/hub/custom/{$customId}/export?format=csv")->assertStatus(403);

        // Company B user is completely isolated
        $this->actingAs($this->userB1, 'api');
        $this->getJson('/api/accounts/reports/hub/shared')->assertOk()->assertJsonPath('data.meta.total', 0);
        $this->postJson("/api/accounts/reports/hub/custom/{$customId}/run")->assertStatus(404);
    }

    public function test_schedule_report_creation_and_run_now_dispatch(): void
    {
        Queue::fake();
        $this->actingAs($this->userA1, 'api');

        $def = AccountsReportDefinition::where('slug', 'sales-by-customer')->firstOrFail();

        $res = $this->postJson('/api/accounts/reports/hub/schedules', [
            'report_type'        => 'system',
            'report_id'          => $def->id,
            'schedule_name'      => 'Weekly Sales',
            'frequency'          => 'weekly',
            'recurrence_config'  => ['day_of_week' => 6, 'send_time' => '10:30'],
            'timezone'           => 'Asia/Kolkata',
            'starts_at'          => now()->toDateTimeString(),
            'recipient_user_ids' => [$this->userA1->id],
            'external_emails'    => ['cfo@companya.com'],
            'file_format'        => 'pdf',
        ]);

        $res->assertCreated();
        $scheduleId = $res->json('data.id');

        $this->postJson("/api/accounts/reports/hub/schedules/{$scheduleId}/run-now")->assertOk();
        Queue::assertPushed(RunScheduledReportJob::class);

        $this->patchJson("/api/accounts/reports/hub/schedules/{$scheduleId}/status", ['status' => 'paused'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paused');

        $this->assertDatabaseHas('accounts_report_schedules', [
            'id'     => $scheduleId,
            'status' => 'paused',
        ]);
    }
}

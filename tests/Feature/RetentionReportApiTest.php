<?php

namespace Tests\Feature;

use App\Models\AccountsCustomer;
use App\Models\AccountsRecurringInvoice;
use App\Models\AccountsRenewalFailure;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetentionReportApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;
    protected AccountsCustomer $customer;
    protected AccountsRecurringInvoice $profile;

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

        $this->customer = AccountsCustomer::create([
            'company_id'     => $this->company->id,
            'display_name'   => 'Acme Corp',
            'email'          => 'billing@acme.test',
            'exchange_rates' => ['USD' => 85],
        ]);

        $this->profile = AccountsRecurringInvoice::create([
            'company_id'        => $this->company->id,
            'customer_id'       => $this->customer->id,
            'customer_name'     => 'Acme Corp',
            'customer_email'    => 'billing@acme.test',
            'profile_name'      => 'Monthly Retainer',
            'repeat_every'      => 'Month',
            'start_date'        => '2026-12-01',
            'next_invoice_date' => '2026-12-09',
            'status'            => 'Active',
            'currency'          => 'INR',
            'total'             => 1500.00,
        ]);
    }

    public function test_renewal_failures_empty_state_and_columns(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/renewal-failures?as_of=2026-12-31');

        $response->assertOk()
            ->assertJsonPath('data.report.key', 'renewal_failures')
            ->assertJsonPath('data.report.name', 'Renewal Failures')
            ->assertJsonPath('data.report.category', 'Retention')
            ->assertJsonPath('data.report.display_period', 'As of 31/12/2026')
            ->assertJsonPath('data.summary.total_failures', 0)
            ->assertJsonCount(7, 'data.columns')
            ->assertJsonCount(0, 'data.rows');
    }

    public function test_renewal_failures_returns_filtered_and_grouped_rows(): void
    {
        AccountsRenewalFailure::create([
            'company_id'           => $this->company->id,
            'recurring_invoice_id' => $this->profile->id,
            'customer_id'          => $this->customer->id,
            'customer_name'        => 'Acme Corp',
            'customer_email'       => 'billing@acme.test',
            'profile_name'         => 'Monthly Retainer',
            'error_message'        => 'Card expired',
            'user_notified_on'     => '2026-12-09 10:00:00',
            'renewal_date'         => '2026-12-09',
            'amount'               => 100.00,
            'currency'             => 'USD',
            'status'               => 'unresolved',
        ]);

        AccountsRenewalFailure::create([
            'company_id'           => $this->company->id,
            'recurring_invoice_id' => $this->profile->id,
            'customer_id'          => $this->customer->id,
            'customer_name'        => 'Acme Corp',
            'customer_email'       => 'billing@acme.test',
            'profile_name'         => 'Monthly Retainer',
            'error_message'        => 'Resolved old issue',
            'renewal_date'         => '2026-11-09',
            'amount'               => 500.00,
            'currency'             => 'INR',
            'status'               => 'resolved',
            'resolved_at'          => '2026-11-10 09:00:00',
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/renewal-failures?as_of=2026-12-31&group_by=customer');

        $response->assertOk()
            ->assertJsonPath('data.summary.total_failures', 1)
            ->assertJsonPath('data.summary.total_amount', 8500)
            ->assertJsonPath('data.summary.notified_count', 1)
            ->assertJsonCount(1, 'data.groups')
            ->assertJsonPath('data.groups.0.group_label', 'Acme Corp');
    }

    public function test_resolve_failure_endpoint_marks_record_resolved(): void
    {
        $failure = AccountsRenewalFailure::create([
            'company_id'           => $this->company->id,
            'recurring_invoice_id' => $this->profile->id,
            'customer_id'          => $this->customer->id,
            'customer_name'        => 'Acme Corp',
            'customer_email'       => 'billing@acme.test',
            'profile_name'         => 'Monthly Retainer',
            'error_message'        => 'Insufficient funds',
            'renewal_date'         => '2026-12-09',
            'amount'               => 1500.00,
            'currency'             => 'INR',
            'status'               => 'unresolved',
        ]);

        $this->actingAs($this->user, 'api')
            ->patchJson("/api/accounts/reports/renewal-failures/{$failure->id}/resolve")
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved');
    }
}

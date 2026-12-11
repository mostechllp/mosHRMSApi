<?php

namespace Tests\Feature;

use App\Models\AccountsCustomer;
use App\Models\AccountsRecurringInvoice;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecurringInvoiceReportApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;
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

        $this->customer = AccountsCustomer::create([
            'company_id'   => $this->company->id,
            'display_name' => 'Acme Corp',
            'company_name' => 'Acme Corp',
        ]);

        // Active profile
        AccountsRecurringInvoice::create([
            'company_id'        => $this->company->id,
            'customer_id'       => $this->customer->id,
            'customer_name'     => 'Acme Corp',
            'profile_name'      => 'Monthly Retainer',
            'repeat_every'      => 'Month',
            'start_date'        => '2026-10-01',
            'never_expires'     => true,
            'next_invoice_date' => '2026-12-15',
            'last_generated_at' => '2026-11-15 09:00:00',
            'status'            => 'Active',
            'currency'          => 'INR',
            'subtotal'          => 10000.00,
            'tax_total'         => 1800.00,
            'total'             => 11800.00,
        ]);

        // Stopped profile
        AccountsRecurringInvoice::create([
            'company_id'        => $this->company->id,
            'customer_id'       => $this->customer->id,
            'customer_name'     => 'Acme Corp',
            'profile_name'      => 'Weekly Support',
            'repeat_every'      => 'Week',
            'start_date'        => '2026-09-01',
            'end_date'          => '2026-12-31',
            'never_expires'     => false,
            'next_invoice_date' => '2026-12-20',
            'status'            => 'Stopped',
            'currency'          => 'INR',
            'subtotal'          => 2000.00,
            'tax_total'         => 0.00,
            'total'             => 2000.00,
        ]);

        // Draft profile (excluded by default)
        AccountsRecurringInvoice::create([
            'company_id'        => $this->company->id,
            'customer_id'       => $this->customer->id,
            'customer_name'     => 'Acme Corp',
            'profile_name'      => 'Draft Plan',
            'repeat_every'      => 'Year',
            'start_date'        => '2026-12-01',
            'never_expires'     => true,
            'next_invoice_date' => '2026-12-25',
            'status'            => 'Draft',
            'currency'          => 'INR',
            'subtotal'          => 5000.00,
            'tax_total'         => 0.00,
            'total'             => 5000.00,
        ]);
    }

    public function test_form_options_endpoint_returns_expected_structure(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/recurring-invoices/form-options');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'date_ranges',
                    'date_by_options',
                    'group_by_options',
                    'statuses',
                    'frequencies',
                    'customers',
                    'salespersons',
                    'currencies',
                    'base_currency',
                ],
            ]);
    }

    public function test_recurring_invoice_details_excludes_draft_by_default_and_supports_date_range(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/recurring-invoice-details?date_range=custom&date_from=2026-12-01&date_to=2026-12-31');

        $response->assertStatus(200)
            ->assertJsonPath('data.report.key', 'recurring_invoice_details')
            ->assertJsonPath('data.summary.total_profiles', 2)
            ->assertJsonPath('data.summary.active_profiles', 1)
            ->assertJsonPath('data.summary.stopped_profiles', 1)
            ->assertJsonPath('data.summary.total_amount', 13800);

        $columns = collect($response->json('data.columns'))->pluck('key')->all();
        $this->assertSame([
            'status',
            'profile_name',
            'customer_name',
            'frequency',
            'last_invoice_date',
            'next_invoice_date',
            'expiry_date',
            'amount',
        ], $columns);
    }

    public function test_recurring_invoice_details_supports_status_all_group_by_and_custom_columns(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/recurring-invoice-details?date_range=all&status=all&group_by=status&columns=status,profile_name,amount');

        $response->assertStatus(200)
            ->assertJsonPath('data.summary.total_profiles', 3)
            ->assertJsonCount(3, 'data.columns')
            ->assertJsonCount(3, 'data.groups');
    }

    public function test_recurring_invoice_details_csv_export_works(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->get('/api/admin/accounts/reports/recurring-invoice-details/export?date_range=all');

        $response->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
    }
}

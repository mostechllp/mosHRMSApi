<?php

namespace Tests\Feature;

use App\Models\AccountsCreditNote;
use App\Models\AccountsCreditNoteItem;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoiceItem;
use App\Models\AccountsItem;
use App\Models\AccountsSalesChannelIntegration;
use App\Models\AccountsSalesChannelSyncLog;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesReportApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;
    protected AccountsCustomer $customer;
    protected AccountsItem $item;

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

        $this->item = AccountsItem::create([
            'company_id'    => $this->company->id,
            'name'          => 'Cloud License',
            'type'          => 'Service',
            'usage_unit'    => 'pcs',
            'selling_price' => 1000.00,
        ]);

        // Active invoice (2026-12-05): subtotal 1000, discount 100, tax 90, total 990 -> net sales = 900
        $inv1 = AccountsInvoice::create([
            'company_id'      => $this->company->id,
            'customer_id'     => $this->customer->id,
            'customer_name'   => 'Acme Corp',
            'invoice_number'  => 'INV-001',
            'invoice_date'    => '2026-12-05',
            'salesperson'     => 'Rahul Sharma',
            'status'          => 'Sent',
            'currency'        => 'INR',
            'subtotal'        => 1000.00,
            'discount'        => 100.00,
            'discount_type'   => 'amount',
            'discount_amount' => 100.00,
            'tax_total'       => 90.00,
            'total'           => 990.00,
        ]);

        AccountsInvoiceItem::create([
            'invoice_id' => $inv1->id,
            'item_id'    => $this->item->id,
            'name'       => 'Cloud License',
            'qty'        => 2.00,
            'rate'       => 500.00,
            'tax'        => 9.00,
            'tax_amount' => 90.00,
            'amount'     => 1000.00,
        ]);

        // Draft invoice (must be excluded)
        AccountsInvoice::create([
            'company_id'     => $this->company->id,
            'customer_id'    => $this->customer->id,
            'customer_name'  => 'Acme Corp',
            'invoice_number' => 'INV-DRAFT',
            'invoice_date'   => '2026-12-05',
            'salesperson'    => 'Rahul Sharma',
            'status'         => 'Draft',
            'currency'       => 'INR',
            'subtotal'       => 5000.00,
            'tax_total'      => 0.00,
            'total'          => 5000.00,
        ]);

        // Open credit note (2026-12-06): net 200, gst 18, total 218
        $cn1 = AccountsCreditNote::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Acme Corp',
            'credit_note_number' => 'CN-001',
            'credit_note_date'   => '2026-12-06',
            'salesperson_name'   => 'Rahul Sharma',
            'status'             => 'open',
            'currency'           => 'INR',
            'subtotal'           => 200.00,
            'gst_total'          => 18.00,
            'total'              => 218.00,
        ]);

        AccountsCreditNoteItem::create([
            'credit_note_id' => $cn1->id,
            'item_id'        => $this->item->id,
            'item_name'      => 'Cloud License',
            'quantity'       => 1.00,
            'rate'           => 200.00,
            'gst_percent'    => 9.00,
            'gst_amount'     => 18.00,
            'amount'         => 200.00,
        ]);
    }

    public function test_form_options_loads_on_admin_and_accounts_prefixes(): void
    {
        $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/sales/form-options')
            ->assertOk()
            ->assertJsonStructure(['data' => ['date_ranges', 'compare_with_options', 'group_by_options', 'customers', 'items', 'salespersons']]);

        $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/sales/form-options')
            ->assertOk();
    }

    public function test_sales_by_customer_excludes_draft_and_optionally_nets_credit_notes(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/sales-by-customer?date_range=custom&date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk();

        $res->assertJsonPath('data.summary.total_invoices', 1);
        $res->assertJsonPath('data.summary.total_sales', 900);
        $res->assertJsonPath('data.summary.total_sales_with_tax', 990);

        $netRes = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/sales-by-customer?date_range=custom&date_from=2026-12-01&date_to=2026-12-31&include_credit_notes=1')
            ->assertOk();

        $netRes->assertJsonPath('data.summary.total_sales', 700);
        $netRes->assertJsonPath('data.summary.total_sales_with_tax', 772);
    }

    public function test_sales_by_item_pro_rates_invoice_discount(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/sales-by-item?date_range=custom&date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk();

        $res->assertJsonPath('data.rows.0.item_name', 'Cloud License');
        $res->assertJsonPath('data.rows.0.quantity_sold', 2);
        $res->assertJsonPath('data.rows.0.amount', 900);
        $res->assertJsonPath('data.rows.0.average_price', 450);
    }

    public function test_sales_by_salesperson_and_sales_summary(): void
    {
        $spRes = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/sales-by-salesperson?date_range=custom&date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk();

        $spRes->assertJsonPath('data.rows.0.name', 'Rahul Sharma');
        $spRes->assertJsonPath('data.rows.0.invoice_sales', 900);
        $spRes->assertJsonPath('data.rows.0.credit_note_sales', 200);
        $spRes->assertJsonPath('data.rows.0.total_sales', 700);

        $sumRes = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/sales-summary?date_range=custom&date_from=2026-12-01&date_to=2026-12-31&group_by=month')
            ->assertOk();

        $sumRes->assertJsonPath('data.summary.total_sales', 700);
        $sumRes->assertJsonPath('data.summary.total_sales_with_tax', 772);
    }

    public function test_sales_channel_sync_summary_handles_empty_and_populated_states(): void
    {
        $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/sales-channel-integrations-sync-summary?date_range=all')
            ->assertOk()
            ->assertJsonPath('data.summary.total_channels', 0)
            ->assertJsonPath('data.rows', []);

        $integration = AccountsSalesChannelIntegration::create([
            'company_id'       => $this->company->id,
            'channel_name'     => 'Shopify India',
            'channel_type'     => 'shopify',
            'store_name'       => 'Mos Store',
            'status'           => 'active',
            'last_sync_status' => 'success',
            'last_synced_at'   => '2026-12-08 10:00:00',
        ]);

        AccountsSalesChannelSyncLog::create([
            'company_id'      => $this->company->id,
            'integration_id'  => $integration->id,
            'sync_started_at' => '2026-12-08 10:00:00',
            'status'          => 'success',
            'orders_synced'   => 12,
            'invoices_synced' => 10,
            'items_synced'    => 25,
            'customers_synced'=> 8,
            'failed_count'    => 0,
        ]);

        $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/sales-channel-integrations-sync-summary?date_range=custom&date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.summary.total_channels', 1)
            ->assertJsonPath('data.summary.total_orders_synced', 12)
            ->assertJsonPath('data.rows.0.channel_name', 'Shopify India');
    }

    public function test_sales_report_exports_return_success(): void
    {
        $this->actingAs($this->user, 'api')
            ->get('/api/accounts/reports/sales-by-customer/export?date_range=all')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/accounts/reports/sales-by-customer/export/excel?date_range=all')
            ->assertOk();

        $this->actingAs($this->user, 'api')
            ->get('/api/accounts/reports/sales-by-customer/export/pdf?date_range=all')
            ->assertOk();
    }
}

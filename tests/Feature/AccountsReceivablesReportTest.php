<?php

namespace Tests\Feature;

use App\Models\AccountsCreditNote;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoiceItem;
use App\Models\AccountsInvoicePayment;
use App\Models\AccountsSalesOrder;
use App\Models\AccountsSalesOrderItem;
use App\Models\Company;
use App\Models\DeliveryChallan;
use App\Models\DeliveryChallanItem;
use App\Models\Organization;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountsReceivablesReportTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;
    protected AccountsCustomer $inrCustomer;
    protected AccountsCustomer $usdCustomer;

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

        $this->inrCustomer = AccountsCustomer::create([
            'company_id'   => $this->company->id,
            'display_name' => 'Acme India',
            'company_name' => 'Acme India Pvt Ltd',
            'base_currency' => 'INR',
        ]);

        $this->usdCustomer = AccountsCustomer::create([
            'company_id'     => $this->company->id,
            'display_name'   => 'Global US Corp',
            'company_name'   => 'Global US Corp',
            'base_currency'  => 'USD',
            'exchange_rates' => ['USD' => 80.0],
        ]);

        // 1. Current invoice (due 2026-12-15 -> -6 days)
        $invCurrent = AccountsInvoice::create([
            'company_id'     => $this->company->id,
            'customer_id'    => $this->inrCustomer->id,
            'customer_name'  => 'Acme India',
            'invoice_number' => 'INV-101',
            'invoice_date'   => '2026-12-01',
            'due_date'       => '2026-12-15',
            'status'         => 'Sent',
            'currency'       => 'INR',
            'subtotal'       => 1000.00,
            'total'          => 1000.00,
            'amount_paid'    => 0.00,
            'balance_due'    => 1000.00,
        ]);
        AccountsInvoiceItem::create([
            'invoice_id' => $invCurrent->id,
            'name'       => 'Consulting',
            'qty'        => 1,
            'rate'       => 1000,
            'amount'     => 1000,
        ]);

        // 2. 10 days overdue (due 2026-11-29 -> bucket 1-15)
        AccountsInvoice::create([
            'company_id'     => $this->company->id,
            'customer_id'    => $this->inrCustomer->id,
            'customer_name'  => 'Acme India',
            'invoice_number' => 'INV-102',
            'invoice_date'   => '2026-11-10',
            'due_date'       => '2026-11-29',
            'status'         => 'Overdue',
            'currency'       => 'INR',
            'subtotal'       => 500.00,
            'total'          => 500.00,
            'amount_paid'    => 200.00,
            'balance_due'    => 300.00,
        ]);

        // 3. 50 days overdue, paid on 2026-12-05 (historical as_of=2026-12-01 should still show 2000 due!)
        $invPaidRecently = AccountsInvoice::create([
            'company_id'     => $this->company->id,
            'customer_id'    => $this->inrCustomer->id,
            'customer_name'  => 'Acme India',
            'invoice_number' => 'INV-103',
            'invoice_date'   => '2026-10-01',
            'due_date'       => '2026-10-20',
            'status'         => 'Paid',
            'currency'       => 'INR',
            'subtotal'       => 2000.00,
            'total'          => 2000.00,
            'amount_paid'    => 2000.00,
            'balance_due'    => 0.00,
        ]);
        AccountsInvoicePayment::create([
            'company_id'     => $this->company->id,
            'invoice_id'     => $invPaidRecently->id,
            'customer_id'    => $this->inrCustomer->id,
            'payment_number' => 'PAY-0001',
            'payment_date'   => '2026-12-05',
            'amount'         => 2000.00,
        ]);

        // 4. Draft invoice (excluded by default)
        AccountsInvoice::create([
            'company_id'     => $this->company->id,
            'customer_id'    => $this->inrCustomer->id,
            'customer_name'  => 'Acme India',
            'invoice_number' => 'INV-DRAFT',
            'invoice_date'   => '2026-12-02',
            'due_date'       => '2026-12-10',
            'status'         => 'Draft',
            'currency'       => 'INR',
            'subtotal'       => 999.00,
            'total'          => 999.00,
            'balance_due'    => 999.00,
        ]);

        // 5. USD Invoice (20 days overdue: due 2026-11-19 -> bucket 16-30; 100 USD * 80 = 8000 INR)
        AccountsInvoice::create([
            'company_id'     => $this->company->id,
            'customer_id'    => $this->usdCustomer->id,
            'customer_name'  => 'Global US Corp',
            'invoice_number' => 'INV-USD-1',
            'invoice_date'   => '2026-11-01',
            'due_date'       => '2026-11-19',
            'status'         => 'Overdue',
            'currency'       => 'USD',
            'subtotal'       => 100.00,
            'total'          => 100.00,
            'amount_paid'    => 0.00,
            'balance_due'    => 100.00,
        ]);

        // 6. Open Credit Note for Acme India (date 2026-12-05 -> 4 days old -> bucket 1-15)
        AccountsCreditNote::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->inrCustomer->id,
            'customer_name'      => 'Acme India',
            'credit_note_number' => 'CN-001',
            'credit_note_date'   => '2026-12-05',
            'status'             => 'open',
            'currency'           => 'INR',
            'total'              => 100.00,
            'credits_used'       => 0.00,
            'credits_remaining'  => 100.00,
        ]);

        // 7. Sales Order
        $so = AccountsSalesOrder::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->inrCustomer->id,
            'customer_name'      => 'Acme India',
            'sales_order_number' => 'SO-001',
            'order_date'         => '2026-12-03',
            'shipment_date'      => '2026-12-10',
            'status'             => 'confirmed',
            'currency'           => 'INR',
            'subtotal'           => 1500.00,
            'total'              => 1500.00,
        ]);
        AccountsSalesOrderItem::create([
            'sales_order_id' => $so->id,
            'item_name'      => 'Widget A',
            'quantity'       => 3,
            'rate'           => 500,
            'amount'         => 1500,
        ]);

        // 8. Delivery Challan
        $dc = DeliveryChallan::create([
            'company_id'     => $this->company->id,
            'customer_id'    => $this->inrCustomer->id,
            'customer_name'  => 'Acme India',
            'challan_number' => 'DC-001',
            'challan_date'   => '2026-12-04',
            'challan_type'   => 'Job work',
            'status'         => 'delivered',
            'currency'       => 'INR',
            'subtotal'       => 800.00,
            'total'          => 800.00,
        ]);
        DeliveryChallanItem::create([
            'delivery_challan_id' => $dc->id,
            'item_name'           => 'Part X',
            'quantity'            => 5,
            'rate'                => 160,
            'amount'              => 800,
        ]);
    }

    public function test_form_options_returns_receivables_metadata(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/receivables/form-options');

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'date_ranges',
                    'aging_by_options',
                    'entities_options',
                    'show_by_options',
                    'aging_presets',
                    'customers',
                    'currencies',
                ],
            ]);
    }

    public function test_ar_aging_summary_buckets_fcy_and_historical_as_of(): void
    {
        // Today (2026-12-09)
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/ar-aging-summary');

        $res->assertOk()->assertJsonPath('success', true);
        $rows = collect($res->json('data.rows'))->keyBy('customer_name');

        // Acme India: 1000 current + 300 in 1-15 = 1300
        $this->assertEquals(1000.0, $rows['Acme India']['current']);
        $this->assertEquals(300.0, $rows['Acme India']['bucket_1']);
        $this->assertEquals(1300.0, $rows['Acme India']['total']);

        // Global US Corp: 100 USD * 80 = 8000 INR in 16-30 (bucket_2), total_fcy = 100
        $this->assertEquals(8000.0, $rows['Global US Corp']['bucket_2']);
        $this->assertEquals(8000.0, $rows['Global US Corp']['total']);
        $this->assertEquals(100.0, $rows['Global US Corp']['total_fcy']);

        // Historical as_of = 2026-12-02 (before PAY-0001 on 2026-12-05 -> INV-103 2000 due in >45)
        // Due 2026-10-20 vs 2026-12-02 = 43 days -> bucket_3 (31-45)
        $hist = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/ar-aging-summary?as_of=2026-12-02&customer_id=' . $this->inrCustomer->id);

        $hist->assertOk();
        $histRow = $hist->json('data.rows.0');
        $this->assertEquals(2000.0, $histRow['bucket_3']);
        $this->assertEquals(3300.0, $histRow['total']);

        // Entities = all (includes CN-001 -100 in 1-15)
        $withCn = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/ar-aging-summary?entities=all&customer_id=' . $this->inrCustomer->id);

        $withCn->assertOk();
        $cnRow = $withCn->json('data.rows.0');
        $this->assertEquals(200.0, $cnRow['bucket_1']);
        $this->assertEquals(1200.0, $cnRow['total']);
    }

    public function test_ar_aging_details_and_bucket_filtering(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/reports/ar-aging-details?aging_bucket=bucket_2');

        $res->assertOk()
            ->assertJsonPath('data.summary.total_transactions', 1)
            ->assertJsonPath('data.rows.0.transaction_number', 'INV-USD-1');
    }

    public function test_invoice_details_excludes_draft_by_default_and_supports_columns(): void
    {
        $res = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/invoice-details?include_items=1&columns=invoice_number,total');

        $res->assertOk();
        $numbers = collect($res->json('data.rows'))->pluck('invoice_number')->all();
        $this->assertNotContains('INV-DRAFT', $numbers);
        $this->assertContains('INV-101', $numbers);
        $this->assertCount(2, $res->json('data.columns'));

        $draftRes = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/invoice-details?status=Draft');
        $draftRes->assertOk()->assertJsonPath('data.summary.total_invoices', 1);
    }

    public function test_sales_order_and_delivery_challan_details(): void
    {
        $soRes = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/sales-order-details?include_items=1');

        $soRes->assertOk()
            ->assertJsonPath('data.summary.total_sales_orders', 1)
            ->assertJsonPath('data.rows.0.sales_order_number', 'SO-001');

        $dcRes = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/reports/delivery-challan-details?challan_type=Job+work');

        $dcRes->assertOk()
            ->assertJsonPath('data.summary.total_challans', 1)
            ->assertJsonPath('data.summary.total_quantity', 5);
    }

    public function test_exports_return_valid_responses(): void
    {
        $csv = $this->actingAs($this->user, 'api')
            ->get('/api/admin/accounts/reports/ar-aging-summary/export');
        $csv->assertOk();

        $xlsx = $this->actingAs($this->user, 'api')
            ->get('/api/admin/accounts/reports/invoice-details/export/excel');
        $xlsx->assertOk();

        $pdf = $this->actingAs($this->user, 'api')
            ->get('/api/admin/accounts/reports/delivery-challan-details/export/pdf');
        $pdf->assertOk();
    }
}

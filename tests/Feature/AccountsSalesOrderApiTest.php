<?php

namespace Tests\Feature;

use App\Models\AccountsCustomer;
use App\Models\AccountsItem;
use App\Models\AccountsSalesOrder;
use App\Models\AccountsSalesOrderNumberPreference;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountsSalesOrderApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected User $user;
    protected Company $company;
    protected Employee $salesperson;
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

        $this->salesperson = Employee::create([
            'user_id'       => $this->user->id,
            'first_name'    => 'Rahul',
            'last_name'     => 'Varma',
            'employee_id'   => 'EMP-1001',
            'company_email' => 'rahul@mostech.com',
            'status'        => 'active',
        ]);

        $this->customer = AccountsCustomer::create([
            'company_id'    => $this->company->id,
            'customer_type' => 'Business',
            'display_name'  => 'Acme Corp',
            'company_name'  => 'Acme Corp Pvt Ltd',
            'email'         => 'billing@acmecorp.com',
            'base_currency' => 'INR',
            'payment_terms' => 'Net 30',
            'status'        => 'active',
            'created_by'    => $this->user->id,
        ]);

        $this->item = AccountsItem::create([
            'company_id'       => $this->company->id,
            'name'             => 'Cloud License',
            'type'             => 'Service',
            'selling_price'    => 1000.00,
            'selling_currency' => 'INR',
            'status'           => 'active',
            'created_by'       => $this->user->id,
        ]);
    }

    public function test_auto_numbering_increments_sequentially_from_000001_to_000002(): void
    {
        $this->actingAs($this->user, 'api');

        $options = $this->getJson('/api/admin/accounts/revenue/sales-orders/form-options');
        $options->assertOk()
            ->assertJsonPath('data.next_sales_order_number', 'SO-000001')
            ->assertJsonPath('data.defaults.discount_type', 'percent');

        $payload = [
            'customer_id'     => $this->customer->id,
            'order_date'      => '30/11/2026',
            'shipment_date'   => '05/12/2026',
            'payment_terms'   => 'Net 30',
            'delivery_method' => 'Courier',
            'salesperson_id'  => $this->salesperson->id,
            'currency'        => 'INR',
            'discount_type'   => 'percent',
            'discount_value'  => 10,
            'adjustment'      => 20,
            'status'          => 'confirmed',
            'items'           => [
                [
                    'item_id'     => $this->item->id,
                    'item_name'   => 'Cloud License',
                    'quantity'    => 2,
                    'rate'        => 1000,
                    'currency'    => 'INR',
                    'gst_percent' => 18,
                ],
            ],
        ];

        // Subtotal = 2000, Discount 10% = 200, GST 18% of 2000 = 360, Adj = 20 => Total = 2180
        $first = $this->postJson('/api/admin/accounts/revenue/sales-orders', $payload);
        $first->assertStatus(201)
            ->assertJsonPath('data.sales_order_number', 'SO-000001')
            ->assertJsonPath('data.order_date', '2026-11-30')
            ->assertJsonPath('data.shipment_date', '2026-12-05')
            ->assertJsonPath('data.salesperson_name', 'Rahul Varma')
            ->assertJsonPath('data.subtotal', '2000.00')
            ->assertJsonPath('data.discount_amount', '200.00')
            ->assertJsonPath('data.gst_total', '360.00')
            ->assertJsonPath('data.total', '2180.00');

        $second = $this->postJson('/api/admin/accounts/revenue/sales-orders', $payload);
        $second->assertStatus(201)
            ->assertJsonPath('data.sales_order_number', 'SO-000002');
    }

    public function test_camel_case_payload_fixed_discount_and_shipment_date_validation(): void
    {
        $this->actingAs($this->user, 'api');

        $badDates = $this->postJson('/api/admin/accounts/revenue/sales-orders', [
            'customerId'   => $this->customer->id,
            'orderDate'    => '2026-11-30',
            'shipmentDate' => '2026-11-25',
            'items'        => [['itemName' => 'Consulting', 'qty' => 1, 'rate' => 1000]],
        ]);
        $badDates->assertStatus(422);

        $created = $this->postJson('/api/admin/accounts/revenue/sales-orders', [
            'customerId'      => $this->customer->id,
            'orderDate'       => '30/11/2026',
            'paymentTerms'    => 'Net 15',
            'deliveryMethod'  => 'Drone Delivery',
            'salespersonName' => 'External Rep',
            'discountType'    => 'fixed',
            'discountValue'   => 150,
            'adjustment'      => -50,
            'items'           => [
                ['itemName' => 'Consulting', 'qty' => 2, 'rate' => 500, 'gstPercent' => 10],
            ],
        ]);

        // Subtotal = 1000, Discount = 150, GST = 100, Adj = -50 => Total = 900
        $created->assertStatus(201)
            ->assertJsonPath('data.salesperson_name', 'External Rep')
            ->assertJsonPath('data.delivery_method', 'Drone Delivery')
            ->assertJsonPath('data.discount_type', 'fixed')
            ->assertJsonPath('data.total', '900.00');
    }

    public function test_number_preferences_update_manual_mode_and_fiscal_year_reset(): void
    {
        $this->actingAs($this->user, 'api');

        $update = $this->putJson('/api/accounts/revenue/sales-orders/number-preferences', [
            'is_auto_generate' => false,
            'prefix'           => 'SO-26-',
            'next_number'      => '000050',
        ]);

        $update->assertOk()
            ->assertJsonPath('data.is_auto_generate', false)
            ->assertJsonPath('data.prefix', 'SO-26-')
            ->assertJsonPath('data.next_number', '000050')
            ->assertJsonPath('data.next_sales_order_number', '');

        $missingNumber = $this->postJson('/api/accounts/revenue/sales-orders', [
            'customer_id' => $this->customer->id,
            'items'       => [['item_name' => 'Setup Fee', 'quantity' => 1, 'rate' => 500]],
        ]);
        $missingNumber->assertStatus(422);

        $manualOrder = $this->postJson('/api/accounts/revenue/sales-orders', [
            'customer_id'        => $this->customer->id,
            'sales_order_number' => 'MAN-SO-100',
            'items'              => [['item_name' => 'Setup Fee', 'quantity' => 1, 'rate' => 500]],
        ]);
        $manualOrder->assertStatus(201)
            ->assertJsonPath('data.sales_order_number', 'MAN-SO-100');

        // Re-enable auto-generate with fiscal year rollover (April start)
        $this->putJson('/api/accounts/revenue/sales-orders/number-preferences', [
            'is_auto_generate'        => true,
            'prefix'                  => 'SO-',
            'next_number'             => '000001',
            'restart_fiscal_year'     => true,
            'fiscal_year_start_month' => 4,
        ])->assertOk();

        $fy26 = $this->postJson('/api/accounts/revenue/sales-orders', [
            'customer_id' => $this->customer->id,
            'order_date'  => '2026-11-30',
            'items'       => [['item_name' => 'FY26 Item', 'quantity' => 1, 'rate' => 100]],
        ]);
        $fy26->assertStatus(201)->assertJsonPath('data.sales_order_number', 'SO-000001');

        // Next fiscal year (April 2027) restarts sequence back to 000001
        $pref = AccountsSalesOrderNumberPreference::where('company_id', $this->company->id)->first();
        $pref->update(['prefix' => 'SO-FY27-']);

        $fy27 = $this->postJson('/api/accounts/revenue/sales-orders', [
            'customer_id' => $this->customer->id,
            'order_date'  => '2027-04-05',
            'items'       => [['item_name' => 'FY27 Item', 'quantity' => 1, 'rate' => 100]],
        ]);
        $fy27->assertStatus(201)->assertJsonPath('data.sales_order_number', 'SO-FY27-000001');
    }

    public function test_list_search_status_filter_sorting_and_kpi_summary(): void
    {
        $this->actingAs($this->user, 'api');

        AccountsSalesOrder::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Acme Corp',
            'sales_order_number' => 'SO-000001',
            'order_date'         => '2026-10-29',
            'shipment_date'      => '2026-11-05',
            'currency'           => 'INR',
            'subtotal'           => 1500,
            'gst_total'          => 270,
            'total'              => 1770,
            'status'             => AccountsSalesOrder::STATUS_CONFIRMED,
        ]);

        AccountsSalesOrder::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Beta Traders',
            'sales_order_number' => 'SO-000002',
            'order_date'         => '2026-11-15',
            'currency'           => 'INR',
            'subtotal'           => 500,
            'total'              => 500,
            'status'             => AccountsSalesOrder::STATUS_DRAFT,
        ]);

        AccountsSalesOrder::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Gamma Ltd',
            'sales_order_number' => 'SO-000003',
            'order_date'         => '2026-11-20',
            'currency'           => 'INR',
            'subtotal'           => 5000,
            'total'              => 5000,
            'status'             => AccountsSalesOrder::STATUS_INVOICED,
        ]);

        $res = $this->getJson('/api/admin/accounts/revenue/sales-orders?sort=highest_amount');
        $res->assertOk()
            ->assertJsonPath('data.summary.total_orders', 3)
            ->assertJsonPath('data.summary.drafts', 1)
            ->assertJsonPath('data.summary.confirmed', 1)
            ->assertJsonPath('data.summary.invoiced', 1)
            ->assertJsonPath('data.data.0.sales_order_number', 'SO-000003')
            ->assertJsonPath('data.data.2.sales_order_number', 'SO-000002');

        $byOrderAsc = $this->getJson('/api/admin/accounts/revenue/sales-orders?sort_by=order_number&sort_dir=asc');
        $byOrderAsc->assertOk()
            ->assertJsonPath('data.data.0.sales_order_number', 'SO-000001');

        $filtered = $this->getJson('/api/admin/accounts/revenue/sales-orders?status=confirmed&search=SO-000001');
        $filtered->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.sales_order_number', 'SO-000001');
    }

    public function test_attachments_upload_limit_update_deletion_and_download(): void
    {
        Storage::fake('public');
        $this->actingAs($this->user, 'api');

        $create = $this->post('/api/admin/accounts/revenue/sales-orders', [
            'customer_id' => $this->customer->id,
            'items'       => json_encode([
                ['item_name' => 'Hardware Kit', 'quantity' => 1, 'rate' => 1000],
            ]),
            'attachments' => [
                UploadedFile::fake()->create('po.pdf', 200, 'application/pdf'),
                UploadedFile::fake()->image('spec.png'),
            ],
        ], ['Accept' => 'application/json']);

        $create->assertStatus(201)
            ->assertJsonCount(2, 'data.attachments');

        $orderId = $create->json('data.id');
        $attachmentId = $create->json('data.attachments.0.id');

        $download = $this->get("/api/admin/accounts/revenue/sales-orders/{$orderId}/attachments/{$attachmentId}/download");
        $download->assertOk();

        // Exceeding 10 total files must fail with 422
        $nineFiles = [];
        for ($i = 0; $i < 9; $i++) {
            $nineFiles[] = UploadedFile::fake()->create("doc{$i}.pdf", 100, 'application/pdf');
        }
        $tooMany = $this->postJson("/api/admin/accounts/revenue/sales-orders/{$orderId}/attachments", [
            'attachments' => $nineFiles,
        ]);
        $tooMany->assertStatus(422);

        // Oversized (> 5 MB) file must fail
        $oversized = $this->postJson("/api/admin/accounts/revenue/sales-orders/{$orderId}/attachments", [
            'attachments' => [UploadedFile::fake()->create('huge.pdf', 6000, 'application/pdf')],
        ]);
        $oversized->assertStatus(422);

        // Update via method-spoofed POST removes 1 attachment and adds 1 new attachment
        $updateWithFiles = $this->post("/api/admin/accounts/revenue/sales-orders/{$orderId}", [
            '_method'                => 'PUT',
            'deleted_attachment_ids' => json_encode([$attachmentId]),
            'attachments'            => [UploadedFile::fake()->create('revised.pdf', 150, 'application/pdf')],
        ], ['Accept' => 'application/json']);
        $updateWithFiles->assertOk()
            ->assertJsonCount(2, 'data.attachments');
    }

    public function test_company_isolation_and_invalid_item_id_validation(): void
    {
        $otherCompany = Company::create([
            'organization_id' => $this->organization->id,
            'name'            => 'Other Co',
        ]);
        $otherUser = User::factory()->create(['company_id' => $otherCompany->id]);
        $otherItem = AccountsItem::create([
            'company_id'       => $otherCompany->id,
            'name'             => 'Secret Item',
            'type'             => 'Goods',
            'selling_price'    => 200,
            'selling_currency' => 'INR',
            'status'           => 'active',
        ]);

        $order = AccountsSalesOrder::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Acme Corp',
            'sales_order_number' => 'SO-000099',
            'order_date'         => '2026-11-30',
            'currency'           => 'INR',
            'total'              => 1000,
            'status'             => AccountsSalesOrder::STATUS_DRAFT,
        ]);

        // Cross-tenant access must return 404
        $this->actingAs($otherUser, 'api');
        $this->getJson("/api/admin/accounts/revenue/sales-orders/{$order->id}")->assertStatus(404);
        $this->deleteJson("/api/admin/accounts/revenue/sales-orders/{$order->id}")->assertStatus(404);

        // Company A cannot reference Company B's item_id
        $this->actingAs($this->user, 'api');
        $this->postJson('/api/admin/accounts/revenue/sales-orders', [
            'customer_id' => $this->customer->id,
            'items'       => [
                ['item_id' => $otherItem->id, 'item_name' => 'Secret Item', 'quantity' => 1, 'rate' => 200],
            ],
        ])->assertStatus(422);
    }

    public function test_status_transitions_export_pdf_import_and_soft_delete(): void
    {
        $this->actingAs($this->user, 'api');

        $order = AccountsSalesOrder::create([
            'company_id'         => $this->company->id,
            'customer_id'        => $this->customer->id,
            'customer_name'      => 'Acme Corp',
            'sales_order_number' => 'SO-000010',
            'order_date'         => '2026-11-30',
            'currency'           => 'INR',
            'total'              => 1000,
            'status'             => AccountsSalesOrder::STATUS_DRAFT,
        ]);

        $this->patchJson("/api/admin/accounts/revenue/sales-orders/{$order->id}/status", [
            'status' => 'confirmed',
        ])->assertOk()->assertJsonPath('data.status', 'confirmed');

        $this->patchJson("/api/admin/accounts/revenue/sales-orders/{$order->id}/status", [
            'status' => 'invoiced',
        ])->assertOk()->assertJsonPath('data.status', 'invoiced');

        $this->patchJson("/api/admin/accounts/revenue/sales-orders/{$order->id}/status", [
            'status' => 'draft',
        ])->assertStatus(422);

        $this->get("/api/admin/accounts/revenue/sales-orders/{$order->id}/pdf")->assertOk();
        $this->get('/api/admin/accounts/revenue/sales-orders/export?format=csv')->assertOk();
        $this->get('/api/admin/accounts/revenue/sales-orders/export/pdf?columns[]=Order+%23&columns[]=Customer&columns[]=Amount')->assertOk();

        $csv = "Customer,Order Date,Item,Qty,Rate,GST %,Status\nAcme Corp,2026-11-30,Cloud License,2,500,18,confirmed\n";
        $importFile = UploadedFile::fake()->createWithContent('orders.csv', $csv);
        $this->post('/api/admin/accounts/revenue/sales-orders/import', [
            'file' => $importFile,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported_count', 1)
            ->assertJsonPath('data.skipped_count', 0);

        $this->deleteJson("/api/admin/accounts/revenue/sales-orders/{$order->id}")
            ->assertOk();
        $this->assertSoftDeleted('accounts_sales_orders', ['id' => $order->id]);
    }
}

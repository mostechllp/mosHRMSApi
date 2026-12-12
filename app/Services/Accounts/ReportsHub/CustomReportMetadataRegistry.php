<?php

namespace App\Services\Accounts\ReportsHub;

use App\Models\AccountsBill;
use App\Models\AccountsBillItem;
use App\Models\AccountsCreditNote;
use App\Models\AccountsCustomer;
use App\Models\AccountsExpense;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoiceItem;
use App\Models\AccountsItem;
use App\Models\AccountsManualJournal;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsProject;
use App\Models\AccountsPurchaseOrder;
use App\Models\AccountsQuote;
use App\Models\AccountsSalesOrder;
use App\Models\AccountsVendor;
use App\Models\AccountsVendorCredit;
use App\Models\PaymentReceipt;

class CustomReportMetadataRegistry
{
    public const OPERATORS_BY_TYPE = [
        'string'   => ['=', '!=', 'contains', 'starts_with', 'ends_with', 'is_empty', 'is_not_empty'],
        'number'   => ['=', '!=', '>', '>=', '<', '<=', 'between'],
        'currency' => ['=', '!=', '>', '>=', '<', '<=', 'between'],
        'date'     => ['=', 'before', 'after', 'between', 'preset'],
        'enum'     => ['=', '!=', 'in', 'not_in'],
    ];

    /**
     * Whitelisted modules for the "Create an entirely new report" builder.
     * Joins are restricted to belongsTo relations to prevent row multiplication on monetary aggregations.
     *
     * @return array<string, array<string, mixed>>
     */
    public function modules(): array
    {
        return [
            'invoices' => [
                'label'             => 'Invoices',
                'model'             => AccountsInvoice::class,
                'table'             => 'accounts_invoices',
                'default_date_field'=> 'invoice_date',
                'relations'         => [
                    'customer' => [
                        'table'       => 'accounts_customers',
                        'alias'       => 'cust',
                        'local_key'   => 'customer_id',
                        'foreign_key' => 'id',
                    ],
                ],
                'fields' => [
                    'invoice_number'        => ['label' => 'Invoice #', 'column' => 'accounts_invoices.invoice_number', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'invoice_date'          => ['label' => 'Invoice Date', 'column' => 'accounts_invoices.invoice_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'due_date'              => ['label' => 'Due Date', 'column' => 'accounts_invoices.due_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'status'                => ['label' => 'Status', 'column' => 'accounts_invoices.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'customer.display_name' => ['label' => 'Customer Name', 'column' => 'cust.display_name', 'relation' => 'customer', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'currency'              => ['label' => 'Currency', 'column' => 'accounts_invoices.currency', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'subtotal'              => ['label' => 'Subtotal', 'column' => 'accounts_invoices.subtotal', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                    'tax_total'             => ['label' => 'Tax Total', 'column' => 'accounts_invoices.gst_total', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                    'total'                 => ['label' => 'Total', 'column' => 'accounts_invoices.total', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                    'balance_due'           => ['label' => 'Balance Due', 'column' => 'accounts_invoices.balance_due', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'invoice_items' => [
                'label'             => 'Invoice Line Items',
                'model'             => AccountsInvoiceItem::class,
                'table'             => 'accounts_invoice_items',
                'default_date_field'=> 'inv.invoice_date',
                'relations'         => [
                    'invoice' => [
                        'table'       => 'accounts_invoices',
                        'alias'       => 'inv',
                        'local_key'   => 'invoice_id',
                        'foreign_key' => 'id',
                    ],
                ],
                'fields' => [
                    'invoice.invoice_number' => ['label' => 'Invoice #', 'column' => 'inv.invoice_number', 'relation' => 'invoice', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'invoice.invoice_date'   => ['label' => 'Invoice Date', 'column' => 'inv.invoice_date', 'relation' => 'invoice', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'item_name'              => ['label' => 'Item Name', 'column' => 'accounts_invoice_items.item_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'quantity'               => ['label' => 'Quantity', 'column' => 'accounts_invoice_items.quantity', 'type' => 'number', 'groupable' => false, 'aggregatable' => true],
                    'rate'                   => ['label' => 'Rate', 'column' => 'accounts_invoice_items.rate', 'type' => 'currency', 'groupable' => false, 'aggregatable' => false],
                    'amount'                 => ['label' => 'Amount', 'column' => 'accounts_invoice_items.amount', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'bills' => [
                'label'             => 'Bills',
                'model'             => AccountsBill::class,
                'table'             => 'accounts_bills',
                'default_date_field'=> 'bill_date',
                'relations'         => [
                    'vendor' => [
                        'table'       => 'accounts_vendors',
                        'alias'       => 'vend',
                        'local_key'   => 'vendor_id',
                        'foreign_key' => 'id',
                    ],
                ],
                'fields' => [
                    'bill_number'          => ['label' => 'Bill #', 'column' => 'accounts_bills.bill_number', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'bill_date'            => ['label' => 'Bill Date', 'column' => 'accounts_bills.bill_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'due_date'             => ['label' => 'Due Date', 'column' => 'accounts_bills.due_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'status'               => ['label' => 'Status', 'column' => 'accounts_bills.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'vendor.display_name'  => ['label' => 'Vendor Name', 'column' => 'vend.display_name', 'relation' => 'vendor', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'total'                => ['label' => 'Total', 'column' => 'accounts_bills.total', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                    'balance_due'          => ['label' => 'Balance Due', 'column' => 'accounts_bills.balance_due', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'bill_items' => [
                'label'             => 'Bill Line Items',
                'model'             => AccountsBillItem::class,
                'table'             => 'accounts_bill_items',
                'default_date_field'=> 'bill.bill_date',
                'relations'         => [
                    'bill' => [
                        'table'       => 'accounts_bills',
                        'alias'       => 'bill',
                        'local_key'   => 'bill_id',
                        'foreign_key' => 'id',
                    ],
                ],
                'fields' => [
                    'bill.bill_number' => ['label' => 'Bill #', 'column' => 'bill.bill_number', 'relation' => 'bill', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'bill.bill_date'   => ['label' => 'Bill Date', 'column' => 'bill.bill_date', 'relation' => 'bill', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'item_name'        => ['label' => 'Item Name', 'column' => 'accounts_bill_items.item_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'quantity'         => ['label' => 'Quantity', 'column' => 'accounts_bill_items.quantity', 'type' => 'number', 'groupable' => false, 'aggregatable' => true],
                    'amount'           => ['label' => 'Amount', 'column' => 'accounts_bill_items.amount', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'expenses' => [
                'label'             => 'Expenses',
                'model'             => AccountsExpense::class,
                'table'             => 'accounts_expenses',
                'default_date_field'=> 'expense_date',
                'relations'         => [
                    'vendor' => [
                        'table'       => 'accounts_vendors',
                        'alias'       => 'vend',
                        'local_key'   => 'vendor_id',
                        'foreign_key' => 'id',
                    ],
                    'customer' => [
                        'table'       => 'accounts_customers',
                        'alias'       => 'cust',
                        'local_key'   => 'customer_id',
                        'foreign_key' => 'id',
                    ],
                ],
                'fields' => [
                    'expense_date'          => ['label' => 'Expense Date', 'column' => 'accounts_expenses.expense_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'category_name'         => ['label' => 'Category', 'column' => 'accounts_expenses.category_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'status'                => ['label' => 'Status', 'column' => 'accounts_expenses.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'vendor.display_name'   => ['label' => 'Vendor', 'column' => 'vend.display_name', 'relation' => 'vendor', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'customer.display_name' => ['label' => 'Customer', 'column' => 'cust.display_name', 'relation' => 'customer', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'amount'                => ['label' => 'Amount', 'column' => 'accounts_expenses.amount', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                    'total'                 => ['label' => 'Total', 'column' => 'accounts_expenses.total', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'quotes' => [
                'label'             => 'Quotes',
                'model'             => AccountsQuote::class,
                'table'             => 'accounts_quotes',
                'default_date_field'=> 'quote_date',
                'relations'         => [],
                'fields' => [
                    'quote_number'  => ['label' => 'Quote #', 'column' => 'accounts_quotes.quote_number', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'quote_date'    => ['label' => 'Quote Date', 'column' => 'accounts_quotes.quote_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'expiry_date'   => ['label' => 'Expiry Date', 'column' => 'accounts_quotes.expiry_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'customer_name' => ['label' => 'Customer Name', 'column' => 'accounts_quotes.customer_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'status'        => ['label' => 'Status', 'column' => 'accounts_quotes.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'total'         => ['label' => 'Total', 'column' => 'accounts_quotes.total', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'sales_orders' => [
                'label'             => 'Sales Orders',
                'model'             => AccountsSalesOrder::class,
                'table'             => 'accounts_sales_orders',
                'default_date_field'=> 'sales_order_date',
                'relations'         => [],
                'fields' => [
                    'sales_order_number' => ['label' => 'Sales Order #', 'column' => 'accounts_sales_orders.sales_order_number', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'sales_order_date'   => ['label' => 'Order Date', 'column' => 'accounts_sales_orders.sales_order_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'customer_name'      => ['label' => 'Customer Name', 'column' => 'accounts_sales_orders.customer_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'status'             => ['label' => 'Status', 'column' => 'accounts_sales_orders.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'total'              => ['label' => 'Total', 'column' => 'accounts_sales_orders.total', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'credit_notes' => [
                'label'             => 'Credit Notes',
                'model'             => AccountsCreditNote::class,
                'table'             => 'accounts_credit_notes',
                'default_date_field'=> 'credit_note_date',
                'relations'         => [],
                'fields' => [
                    'credit_note_number' => ['label' => 'Credit Note #', 'column' => 'accounts_credit_notes.credit_note_number', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'credit_note_date'   => ['label' => 'Date', 'column' => 'accounts_credit_notes.credit_note_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'customer_name'      => ['label' => 'Customer Name', 'column' => 'accounts_credit_notes.customer_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'status'             => ['label' => 'Status', 'column' => 'accounts_credit_notes.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'total'              => ['label' => 'Total', 'column' => 'accounts_credit_notes.total', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'payments_received' => [
                'label'             => 'Payments Received',
                'model'             => PaymentReceipt::class,
                'table'             => 'payment_receipts',
                'default_date_field'=> 'payment_date',
                'relations'         => [],
                'fields' => [
                    'payment_number' => ['label' => 'Payment #', 'column' => 'payment_receipts.payment_number', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'payment_date'   => ['label' => 'Payment Date', 'column' => 'payment_receipts.payment_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'customer_name'  => ['label' => 'Customer Name', 'column' => 'payment_receipts.customer_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'payment_mode'   => ['label' => 'Payment Mode', 'column' => 'payment_receipts.payment_mode', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'amount'         => ['label' => 'Amount', 'column' => 'payment_receipts.amount', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'purchase_orders' => [
                'label'             => 'Purchase Orders',
                'model'             => AccountsPurchaseOrder::class,
                'table'             => 'accounts_purchase_orders',
                'default_date_field'=> 'purchase_order_date',
                'relations'         => [],
                'fields' => [
                    'po_number'           => ['label' => 'PO #', 'column' => 'accounts_purchase_orders.po_number', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'purchase_order_date' => ['label' => 'PO Date', 'column' => 'accounts_purchase_orders.purchase_order_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'vendor_name'         => ['label' => 'Vendor Name', 'column' => 'accounts_purchase_orders.vendor_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'status'              => ['label' => 'Status', 'column' => 'accounts_purchase_orders.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'total'               => ['label' => 'Total', 'column' => 'accounts_purchase_orders.total', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'vendor_credits' => [
                'label'             => 'Vendor Credits',
                'model'             => AccountsVendorCredit::class,
                'table'             => 'accounts_vendor_credits',
                'default_date_field'=> 'vendor_credit_date',
                'relations'         => [],
                'fields' => [
                    'vendor_credit_number' => ['label' => 'Vendor Credit #', 'column' => 'accounts_vendor_credits.vendor_credit_number', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'vendor_credit_date'   => ['label' => 'Date', 'column' => 'accounts_vendor_credits.vendor_credit_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'vendor_name'          => ['label' => 'Vendor Name', 'column' => 'accounts_vendor_credits.vendor_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'status'               => ['label' => 'Status', 'column' => 'accounts_vendor_credits.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'total'                => ['label' => 'Total', 'column' => 'accounts_vendor_credits.total', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'payments_made' => [
                'label'             => 'Payments Made',
                'model'             => AccountsPaymentMade::class,
                'table'             => 'accounts_payments_made',
                'default_date_field'=> 'payment_date',
                'relations'         => [],
                'fields' => [
                    'payment_number' => ['label' => 'Payment #', 'column' => 'accounts_payments_made.payment_number', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'payment_date'   => ['label' => 'Payment Date', 'column' => 'accounts_payments_made.payment_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'vendor_name'    => ['label' => 'Vendor Name', 'column' => 'accounts_payments_made.vendor_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'payment_mode'   => ['label' => 'Payment Mode', 'column' => 'accounts_payments_made.payment_mode', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'amount'         => ['label' => 'Amount', 'column' => 'accounts_payments_made.amount', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'customers' => [
                'label'             => 'Customers',
                'model'             => AccountsCustomer::class,
                'table'             => 'accounts_customers',
                'default_date_field'=> 'created_at',
                'relations'         => [],
                'fields' => [
                    'display_name' => ['label' => 'Display Name', 'column' => 'accounts_customers.display_name', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'company_name' => ['label' => 'Company Name', 'column' => 'accounts_customers.company_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'email'        => ['label' => 'Email', 'column' => 'accounts_customers.email', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'status'       => ['label' => 'Status', 'column' => 'accounts_customers.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'created_at'   => ['label' => 'Created At', 'column' => 'accounts_customers.created_at', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                ],
            ],
            'vendors' => [
                'label'             => 'Vendors',
                'model'             => AccountsVendor::class,
                'table'             => 'accounts_vendors',
                'default_date_field'=> 'created_at',
                'relations'         => [],
                'fields' => [
                    'display_name' => ['label' => 'Display Name', 'column' => 'accounts_vendors.display_name', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'company_name' => ['label' => 'Company Name', 'column' => 'accounts_vendors.company_name', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'email'        => ['label' => 'Email', 'column' => 'accounts_vendors.email', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'status'       => ['label' => 'Status', 'column' => 'accounts_vendors.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'created_at'   => ['label' => 'Created At', 'column' => 'accounts_vendors.created_at', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                ],
            ],
            'items' => [
                'label'             => 'Items',
                'model'             => AccountsItem::class,
                'table'             => 'accounts_items',
                'default_date_field'=> 'created_at',
                'relations'         => [],
                'fields' => [
                    'name'       => ['label' => 'Item Name', 'column' => 'accounts_items.name', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'type'       => ['label' => 'Type', 'column' => 'accounts_items.type', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'usage_unit' => ['label' => 'Unit', 'column' => 'accounts_items.usage_unit', 'type' => 'string', 'groupable' => true, 'aggregatable' => false],
                    'rate'       => ['label' => 'Selling Price', 'column' => 'accounts_items.rate', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                    'created_at' => ['label' => 'Created At', 'column' => 'accounts_items.created_at', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                ],
            ],
            'manual_journals' => [
                'label'             => 'Manual Journals',
                'model'             => AccountsManualJournal::class,
                'table'             => 'accounts_manual_journals',
                'default_date_field'=> 'journal_date',
                'relations'         => [],
                'fields' => [
                    'journal_number' => ['label' => 'Journal #', 'column' => 'accounts_manual_journals.journal_number', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'journal_date'   => ['label' => 'Date', 'column' => 'accounts_manual_journals.journal_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'status'         => ['label' => 'Status', 'column' => 'accounts_manual_journals.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'total_debit'    => ['label' => 'Total Debit', 'column' => 'accounts_manual_journals.total_debit', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                    'total_credit'   => ['label' => 'Total Credit', 'column' => 'accounts_manual_journals.total_credit', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
            'projects' => [
                'label'             => 'Projects',
                'model'             => AccountsProject::class,
                'table'             => 'accounts_projects',
                'default_date_field'=> 'start_date',
                'relations'         => [],
                'fields' => [
                    'project_name'   => ['label' => 'Project Name', 'column' => 'accounts_projects.project_name', 'type' => 'string', 'groupable' => false, 'aggregatable' => false],
                    'billing_method' => ['label' => 'Billing Method', 'column' => 'accounts_projects.billing_method', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'status'         => ['label' => 'Status', 'column' => 'accounts_projects.status', 'type' => 'enum', 'groupable' => true, 'aggregatable' => false],
                    'start_date'     => ['label' => 'Start Date', 'column' => 'accounts_projects.start_date', 'type' => 'date', 'groupable' => true, 'aggregatable' => false],
                    'budget_amount'  => ['label' => 'Budget', 'column' => 'accounts_projects.budget_amount', 'type' => 'currency', 'groupable' => false, 'aggregatable' => true],
                ],
            ],
        ];
    }

    public function getModule(string $key): ?array
    {
        return $this->modules()[$key] ?? null;
    }

    public function exportSchema(): array
    {
        $out = [];
        foreach ($this->modules() as $key => $module) {
            $fields = [];
            foreach ($module['fields'] as $fieldKey => $meta) {
                $fields[] = [
                    'key'          => $fieldKey,
                    'label'        => $meta['label'],
                    'type'         => $meta['type'],
                    'groupable'    => $meta['groupable'],
                    'aggregatable' => $meta['aggregatable'],
                    'operators'    => self::OPERATORS_BY_TYPE[$meta['type']] ?? ['='],
                ];
            }
            $out[] = [
                'key'                => $key,
                'label'              => $module['label'],
                'default_date_field' => $module['default_date_field'],
                'fields'             => $fields,
            ];
        }

        return $out;
    }
}

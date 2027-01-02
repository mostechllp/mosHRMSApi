<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsBillExport;
use App\Http\Controllers\Api\Admin\Accounts\Concerns\HandlesDocumentAttachments;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsBillImport;
use App\Models\AccountsBill;
use App\Models\AccountsBillAttachment;
use App\Models\AccountsBillPayment;
use App\Models\AccountsCustomer;
use App\Models\AccountsItem;
use App\Models\AccountsPurchaseOrder;
use App\Models\AccountsTransactionNumberSetting;
use App\Models\AccountsVendor;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class BillApiController extends ApiController
{
    use HandlesDocumentAttachments;

    private const VALID_STATUSES = [
        'Draft',
        'Open',
        'Partially Paid',
        'Paid',
        'Overdue',
        'Closed',
    ];

    private const CURRENCIES = [
        'INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY',
    ];

    private const PAYMENT_TERMS = [
        'Due on Receipt',
        'Net 15',
        'Net 30',
        'Net 45',
        'Net 60',
    ];

    private const EXPENSE_ACCOUNTS = [
        'Inventory',
        'Office Supplies',
        'Cost of Goods Sold',
        'Operating Expenses',
        'Utilities',
        'Rent',
        'Software & Subscriptions',
        'Other Expenses',
    ];

    /**
     * List bills with search, status filter, vendor filter, sorting, and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);
        $perPage = max(1, (int) $request->input('per_page', 15));

        return $this->success($query->paginate($perPage));
    }

    /**
     * Unified Export for Accounts Bills (supports format=xlsx, csv, pdf).
     */
    public function export(Request $request)
    {
        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'pdf') {
            return $this->exportPdf($request);
        }

        return $this->exportExcel($request);
    }

    /**
     * Export Accounts Bills to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $bills = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($bills);
        $filename = 'accounts_bills_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsBillExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsBillExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Accounts Bills to PDF.
     */
    public function exportPdf(Request $request)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $bills = $this->buildFilteredQuery($request)->get();
        $export = new AccountsBillExport($this->prepareExportRows($bills));

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data' => $export->array(),
            'headings' => $export->headings(),
            'title' => 'Accounts Bills Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download('accounts_bills_' . now()->format('YmdHis') . '.pdf');
    }

    /**
     * Download a sample import template for Bills (XLSX or CSV).
     */
    public function downloadTemplate(Request $request)
    {
        $sampleRows = [
            [
                'BILL-0001',
                'Acme Corp',
                'billing@acmecorp.com',
                'PO-1001',
                'Office supplies purchase',
                now()->format('Y-m-d'),
                now()->addDays(15)->format('Y-m-d'),
                'Net 15',
                'Accounts Payable',
                'Open',
                \App\Models\RegionalSetting::getDefaultCurrency(),
                '1000.00',
                '0.00',
                'TDS',
                '0.00',
                '0.00',
                '1000.00',
                '0.00',
                '1000.00',
            ],
        ];

        $format = strtolower((string) $request->input('format', 'csv'));
        if ($format === 'xlsx') {
            return Excel::download(new AccountsBillExport($sampleRows), 'bills_import_template.xlsx', \Maatwebsite\Excel\Excel::XLSX);
        }

        return Excel::download(new AccountsBillExport($sampleRows), 'bills_import_template.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    /**
     * Import Accounts Bills from an Excel or CSV file.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsBillImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count' => $importer->getSkippedCount(),
                'errors' => $importer->getErrors(),
            ], 'Bills imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import bills: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Dropdown options and auto-number preview for the Create/Edit Bill screen.
     */
    public function formOptions(): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $vendors = AccountsVendor::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->select('id', 'name', 'company_name', 'email', 'currency', 'payment_terms')
            ->orderBy('name')
            ->get();

        $items = AccountsItem::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('status', 'active')
            ->select('id', 'name', 'cost_price', 'cost_currency', 'purchase_description', 'purchase_account')
            ->orderBy('name')
            ->get();

        $customers = AccountsCustomer::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->select('id', 'display_name', 'email')
            ->orderBy('display_name')
            ->get();

        $numberSetting = AccountsTransactionNumberSetting::forModule($companyId, 'bill', 'BILL-');

        return $this->success([
            'vendors' => $vendors,
            'items' => $items,
            'customers' => $customers,
            'accounts' => self::EXPENSE_ACCOUNTS,
            'accounts_payable' => ['Accounts Payable'],
            'currencies' => self::CURRENCIES,
            'payment_terms' => self::PAYMENT_TERMS,
            'statuses' => self::VALID_STATUSES,
            'tax_types' => ['TDS', 'TCS'],
            'number_settings' => $numberSetting,
            'next_bill_number' => $numberSetting->auto_generate ? $numberSetting->formatNextNumber() : '',
        ]);
    }

    /**
     * Create a new bill (Save as draft or Save as open).
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $request->validate([
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'purchase_order_id' => 'nullable|exists:accounts_purchase_orders,id',
            'vendor_name' => 'required_without:vendor_id|string|max:255',
            'vendor_email' => 'nullable|email|max:255',
            'bill_number' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('accounts_bills', 'bill_number')
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at')),
            ],
            'order_number' => 'nullable|string|max:100',
            'subject' => 'nullable|string|max:250',
            'bill_date' => 'required|date',
            'due_date' => 'nullable|date|after_or_equal:bill_date',
            'payment_terms' => 'nullable|string|max:100',
            'accounts_payable' => 'nullable|string|max:150',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'currency' => 'nullable|string|max:20',
            'discount' => 'nullable|numeric|min:0',
            'discount_type' => ['nullable', Rule::in(['percentage', 'amount'])],
            'tax_type' => ['nullable', Rule::in(['TDS', 'TCS'])],
            'tax_name' => 'nullable|string|max:100',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'adjustment' => 'nullable|numeric',
            'amount_paid' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'terms' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'nullable|exists:accounts_items,id',
            'items.*.purchase_order_item_id' => 'nullable|exists:accounts_purchase_order_items,id',
            'items.*.customer_id' => 'nullable|exists:accounts_customers,id',
            'items.*.name' => 'required|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.account' => 'nullable|string|max:150',
            'items.*.customer' => 'nullable|string|max:255',
            'items.*.qty' => 'required|numeric|min:0',
            'items.*.rate' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0|max:100',
            'items.*.currency' => 'nullable|string|max:20',
            'items.*.tax' => 'nullable|numeric|min:0|max:100',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|max:10240',
            'attachment_document_id' => 'nullable|integer|exists:accounts_documents,id',
        ]);

        $attachmentDocument = null;
        if (!empty($validated['attachment_document_id'])) {
            $attachmentDocument = $this->resolveAccessibleDocument((int) $validated['attachment_document_id'], $user);
            if (!$attachmentDocument) {
                return $this->error('Selected document was not found or is not accessible.', 422);
            }
        }

        $bill = DB::transaction(function () use ($request, $validated, $user, $companyId, $attachmentDocument) {
            $numberSetting = AccountsTransactionNumberSetting::forModule($companyId, 'bill', 'BILL-');
            $billNumber = $validated['bill_number'] ?? $numberSetting->formatNextNumber();

            $vendorData = $this->resolveVendor($validated, $companyId);
            $totals = $this->calculateTotals(
                $validated['items'],
                (float) ($validated['discount'] ?? 0),
                $validated['discount_type'] ?? 'percentage',
                $validated['tax_type'] ?? null,
                (float) ($validated['tax_rate'] ?? 0),
                (float) ($validated['adjustment'] ?? 0),
                (float) ($validated['amount_paid'] ?? 0)
            );

            $status = $validated['status'] ?? 'Draft';
            $primaryCurrency = $validated['currency'] ?? ($validated['items'][0]['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId));

            $bill = AccountsBill::create([
                'company_id' => $companyId,
                'vendor_id' => $vendorData['vendor_id'],
                'purchase_order_id' => $validated['purchase_order_id'] ?? null,
                'vendor_name' => $vendorData['vendor_name'],
                'vendor_email' => $vendorData['vendor_email'],
                'bill_number' => $billNumber,
                'order_number' => $validated['order_number'] ?? null,
                'subject' => $validated['subject'] ?? null,
                'bill_date' => $validated['bill_date'],
                'due_date' => $validated['due_date'] ?? null,
                'payment_terms' => $validated['payment_terms'] ?? 'Due on Receipt',
                'accounts_payable' => $validated['accounts_payable'] ?? 'Accounts Payable',
                'status' => $status,
                'currency' => $primaryCurrency,
                'subtotal' => $totals['subtotal'],
                'discount' => (float) ($validated['discount'] ?? 0),
                'discount_type' => $validated['discount_type'] ?? 'percentage',
                'discount_amount' => $totals['discount_amount'],
                'tax_type' => $validated['tax_type'] ?? null,
                'tax_name' => $validated['tax_name'] ?? null,
                'tax_rate' => (float) ($validated['tax_rate'] ?? 0),
                'tax_total' => $totals['tax_total'],
                'adjustment' => (float) ($validated['adjustment'] ?? 0),
                'total' => $totals['total'],
                'amount_paid' => (float) ($validated['amount_paid'] ?? 0),
                'balance_due' => $totals['balance_due'],
                'notes' => $validated['notes'] ?? null,
                'terms' => $validated['terms'] ?? null,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            $this->syncLineItems($bill, $totals['items']);
            $this->storeAttachments($request, $bill, $user?->id);
            if ($attachmentDocument) {
                $this->syncAttachmentDocument($bill, $attachmentDocument->id, $user?->id);
            }

            if ($numberSetting->auto_generate && $billNumber === $numberSetting->formatNextNumber()) {
                $numberSetting->incrementNextNumber();
            }

            if ($bill->purchase_order_id) {
                AccountsPurchaseOrder::find($bill->purchase_order_id)?->syncBillingStatus($user?->id);
            }

            return $bill->load(['items', 'attachments', 'documents', 'vendor']);
        });

        return $this->success($bill, 'Bill created successfully', 201);
    }

    /**
     * Show a single bill with items, attachments, payments, and vendor details.
     */
    public function show($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBill::with(['items', 'attachments', 'documents', 'payments', 'vendor', 'creator:id,username,email', 'updater:id,username,email']);
        $this->scopeCompany($query, $user);

        $bill = $query->find($id);
        if (!$bill) {
            return $this->error('Bill not found', 404);
        }

        return $this->success($bill);
    }

    /**
     * Update an existing bill, its line items, and optionally add attachments.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBill::query();
        $this->scopeCompany($query, $user);

        $bill = $query->find($id);
        if (!$bill) {
            return $this->error('Bill not found', 404);
        }

        $this->normalizeRequestInputs($request);
        $companyId = $bill->company_id;

        $validated = $request->validate([
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'vendor_name' => 'nullable|string|max:255',
            'vendor_email' => 'nullable|email|max:255',
            'bill_number' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('accounts_bills', 'bill_number')
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at'))
                    ->ignore($bill->id),
            ],
            'order_number' => 'nullable|string|max:100',
            'subject' => 'nullable|string|max:250',
            'bill_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'payment_terms' => 'nullable|string|max:100',
            'accounts_payable' => 'nullable|string|max:150',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'currency' => 'nullable|string|max:20',
            'discount' => 'nullable|numeric|min:0',
            'discount_type' => ['nullable', Rule::in(['percentage', 'amount'])],
            'tax_type' => ['nullable', Rule::in(['TDS', 'TCS'])],
            'tax_name' => 'nullable|string|max:100',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'adjustment' => 'nullable|numeric',
            'amount_paid' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'terms' => 'nullable|string',
            'items' => 'nullable|array|min:1',
            'items.*.item_id' => 'nullable|exists:accounts_items,id',
            'items.*.purchase_order_item_id' => 'nullable|exists:accounts_purchase_order_items,id',
            'items.*.customer_id' => 'nullable|exists:accounts_customers,id',
            'items.*.name' => 'required_with:items|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.account' => 'nullable|string|max:150',
            'items.*.customer' => 'nullable|string|max:255',
            'items.*.qty' => 'required_with:items|numeric|min:0',
            'items.*.rate' => 'required_with:items|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0|max:100',
            'items.*.currency' => 'nullable|string|max:20',
            'items.*.tax' => 'nullable|numeric|min:0|max:100',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|max:10240',
            'attachment_document_id' => 'nullable|integer|exists:accounts_documents,id',
        ]);

        $hasDocumentParam = array_key_exists('attachment_document_id', $validated);
        $attachmentDocumentId = $hasDocumentParam ? ($validated['attachment_document_id'] ? (int) $validated['attachment_document_id'] : null) : null;
        if ($attachmentDocumentId !== null && !$this->resolveAccessibleDocument($attachmentDocumentId, $user)) {
            return $this->error('Selected document was not found or is not accessible.', 422);
        }

        if ($request->hasFile('attachments')) {
            $existingCount = $bill->attachments()->count();
            $incomingCount = count($request->file('attachments'));
            if ($existingCount + $incomingCount > 5) {
                return $this->error('A bill can have at most 5 attachments.', 422);
            }
        }

        $updated = DB::transaction(function () use ($request, $validated, $bill, $user, $companyId, $hasDocumentParam, $attachmentDocumentId) {
            $vendorData = $this->resolveVendor($validated, $companyId, $bill);

            $itemsInput = $validated['items'] ?? $bill->items()->get()->map(fn ($i) => [
                'item_id' => $i->item_id,
                'purchase_order_item_id' => $i->purchase_order_item_id,
                'customer_id' => $i->customer_id,
                'name' => $i->name,
                'description' => $i->description,
                'account' => $i->account,
                'customer' => $i->customer,
                'qty' => (float) $i->qty,
                'rate' => (float) $i->rate,
                'discount' => (float) $i->discount,
                'currency' => $i->currency,
                'tax' => (float) $i->tax,
            ])->toArray();

            $discount = array_key_exists('discount', $validated) ? (float) $validated['discount'] : (float) $bill->discount;
            $discountType = $validated['discount_type'] ?? $bill->discount_type;
            $taxType = array_key_exists('tax_type', $validated) ? $validated['tax_type'] : $bill->tax_type;
            $taxRate = array_key_exists('tax_rate', $validated) ? (float) $validated['tax_rate'] : (float) $bill->tax_rate;
            $adjustment = array_key_exists('adjustment', $validated) ? (float) $validated['adjustment'] : (float) $bill->adjustment;
            $amountPaid = array_key_exists('amount_paid', $validated) ? (float) $validated['amount_paid'] : (float) $bill->amount_paid;

            $totals = $this->calculateTotals($itemsInput, $discount, $discountType, $taxType, $taxRate, $adjustment, $amountPaid);

            $previousPoId = $bill->purchase_order_id;

            $bill->update([
                'vendor_id' => $vendorData['vendor_id'],
                'purchase_order_id' => array_key_exists('purchase_order_id', $validated) ? $validated['purchase_order_id'] : $bill->purchase_order_id,
                'vendor_name' => $vendorData['vendor_name'],
                'vendor_email' => $vendorData['vendor_email'],
                'bill_number' => $validated['bill_number'] ?? $bill->bill_number,
                'order_number' => array_key_exists('order_number', $validated) ? $validated['order_number'] : $bill->order_number,
                'subject' => array_key_exists('subject', $validated) ? $validated['subject'] : $bill->subject,
                'bill_date' => $validated['bill_date'] ?? $bill->bill_date,
                'due_date' => array_key_exists('due_date', $validated) ? $validated['due_date'] : $bill->due_date,
                'payment_terms' => $validated['payment_terms'] ?? $bill->payment_terms,
                'accounts_payable' => $validated['accounts_payable'] ?? $bill->accounts_payable,
                'status' => $validated['status'] ?? $bill->status,
                'currency' => $validated['currency'] ?? ($itemsInput[0]['currency'] ?? $bill->currency),
                'subtotal' => $totals['subtotal'],
                'discount' => $discount,
                'discount_type' => $discountType,
                'discount_amount' => $totals['discount_amount'],
                'tax_type' => $taxType,
                'tax_name' => array_key_exists('tax_name', $validated) ? $validated['tax_name'] : $bill->tax_name,
                'tax_rate' => $taxRate,
                'tax_total' => $totals['tax_total'],
                'adjustment' => $adjustment,
                'total' => $totals['total'],
                'amount_paid' => $amountPaid,
                'balance_due' => $totals['balance_due'],
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $bill->notes,
                'terms' => array_key_exists('terms', $validated) ? $validated['terms'] : $bill->terms,
                'updated_by' => $user?->id,
            ]);

            if (array_key_exists('items', $validated)) {
                $this->syncLineItems($bill, $totals['items']);
            }

            $this->storeAttachments($request, $bill, $user?->id);
            if ($hasDocumentParam) {
                $this->syncAttachmentDocument($bill, $attachmentDocumentId, $user?->id, true);
            }

            $poIdsToSync = array_unique(array_filter([$previousPoId, $bill->purchase_order_id]));
            foreach ($poIdsToSync as $poId) {
                AccountsPurchaseOrder::find($poId)?->syncBillingStatus($user?->id);
            }

            return $bill->fresh(['items', 'attachments', 'documents', 'vendor']);
        });

        return $this->success($updated, 'Bill updated successfully');
    }

    /**
     * Soft-delete a bill.
     */
    public function destroy($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBill::query();
        $this->scopeCompany($query, $user);

        $bill = $query->find($id);
        if (!$bill) {
            return $this->error('Bill not found', 404);
        }

        $poId = $bill->purchase_order_id;
        $bill->delete();

        if ($poId) {
            AccountsPurchaseOrder::find($poId)?->syncBillingStatus($user?->id);
        }

        return $this->success(null, 'Bill deleted successfully');
    }

    /**
     * Update only the bill status (e.g. Convert Draft -> Open, or Closed).
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBill::query();
        $this->scopeCompany($query, $user);

        $bill = $query->find($id);
        if (!$bill) {
            return $this->error('Bill not found', 404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(self::VALID_STATUSES)],
        ]);

        $bill->update([
            'status' => $validated['status'],
            'updated_by' => $user?->id,
        ]);

        return $this->success($bill->fresh(), 'Bill status updated successfully');
    }

    /**
     * Delete a single attachment from a bill.
     */
    public function deleteAttachment($id, $attachmentId): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBill::query();
        $this->scopeCompany($query, $user);

        $bill = $query->find($id);
        if (!$bill) {
            return $this->error('Bill not found', 404);
        }

        $attachment = AccountsBillAttachment::where('bill_id', $bill->id)->find($attachmentId);
        if ($attachment) {
            if ($attachment->file_path && Storage::disk('public')->exists($attachment->file_path)) {
                Storage::disk('public')->delete($attachment->file_path);
            }

            $attachment->delete();
            return $this->success(null, 'Attachment deleted successfully');
        }

        if ($this->unlinkDocumentAttachment($bill, $attachmentId)) {
            return $this->success(null, 'Attachment unlinked successfully');
        }

        return $this->error('Attachment not found', 404);
    }

    /**
     * Get Bill Number Preferences.
     */
    public function getNumberSettings(): JsonResponse
    {
        $user = auth('api')->user();
        $setting = AccountsTransactionNumberSetting::forModule($user?->company_id, 'bill', 'BILL-');

        return $this->success([
            'auto_generate' => $setting->auto_generate,
            'prefix' => $setting->prefix,
            'next_number' => $setting->next_number,
            'restart_fiscal_year' => $setting->restart_fiscal_year,
            'preview' => $setting->auto_generate ? $setting->formatNextNumber() : '',
        ]);
    }

    /**
     * Update Bill Number Preferences.
     */
    public function updateNumberSettings(Request $request): JsonResponse
    {
        $map = [
            'autoGenerate' => 'auto_generate',
            'nextNumber' => 'next_number',
            'restartFiscalYear' => 'restart_fiscal_year',
        ];
        foreach ($map as $camel => $snake) {
            if ($request->has($camel) && !$request->has($snake)) {
                $request->merge([$snake => $request->input($camel)]);
            }
        }

        $validated = $request->validate([
            'auto_generate' => 'required|boolean',
            'prefix' => 'nullable|string|max:30',
            'next_number' => 'nullable|string|max:30',
            'restart_fiscal_year' => 'nullable|boolean',
        ]);

        $user = auth('api')->user();
        $setting = AccountsTransactionNumberSetting::forModule($user?->company_id, 'bill', 'BILL-');

        $setting->update([
            'auto_generate' => $validated['auto_generate'],
            'prefix' => $validated['prefix'] ?? $setting->prefix,
            'next_number' => $validated['next_number'] ?? $setting->next_number,
            'restart_fiscal_year' => $validated['restart_fiscal_year'] ?? false,
            'updated_by' => $user?->id,
        ]);

        return $this->success([
            'auto_generate' => $setting->auto_generate,
            'prefix' => $setting->prefix,
            'next_number' => $setting->next_number,
            'restart_fiscal_year' => $setting->restart_fiscal_year,
            'preview' => $setting->auto_generate ? $setting->formatNextNumber() : '',
        ], 'Bill number settings updated successfully');
    }

    /**
     * Download a single bill as PDF (or stream preview if ?preview=1).
     */
    public function downloadPdf(Request $request, $id)
    {
        $user = auth('api')->user();
        $query = AccountsBill::with(['items', 'vendor', 'payments']);
        $this->scopeCompany($query, $user);

        $bill = $query->find($id);
        if (!$bill) {
            return $this->error('Bill not found', 404);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $pdf = Pdf::loadView('pdf.bill', [
            'bill' => $bill,
        ])->setPaper('a4', 'portrait');

        $filename = 'Bill_' . ($bill->bill_number ?: $bill->id) . '.pdf';

        if ($request->boolean('preview')) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    /**
     * List recorded payments for a bill.
     */
    public function payments($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBill::query();
        $this->scopeCompany($query, $user);

        $bill = $query->find($id);
        if (!$bill) {
            return $this->error('Bill not found', 404);
        }

        return $this->success($bill->payments()->get());
    }

    /**
     * Record a payment against a bill and update amount_paid, balance_due, and status.
     */
    public function recordPayment(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBill::query();
        $this->scopeCompany($query, $user);

        $bill = $query->find($id);
        if (!$bill) {
            return $this->error('Bill not found', 404);
        }

        $aliases = [
            'paymentDate' => 'payment_date',
            'paymentMode' => 'payment_mode',
            'referenceNumber' => 'reference_number',
            'paidThrough' => 'paid_through',
            'paymentNumber' => 'payment_number',
        ];
        foreach ($aliases as $camel => $snake) {
            if ($request->has($camel) && !$request->has($snake)) {
                $request->merge([$snake => $request->input($camel)]);
            }
        }

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'payment_date' => 'required|date',
            'payment_mode' => 'nullable|string|max:100',
            'reference_number' => 'nullable|string|max:150',
            'paid_through' => 'nullable|string|max:150',
            'payment_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
        ]);

        $amount = round((float) $validated['amount'], 2);
        $balanceDue = round((float) $bill->balance_due, 2);

        if ($balanceDue <= 0) {
            return $this->error('This bill is already fully paid.', 422);
        }

        if ($amount > $balanceDue) {
            return $this->error("Payment amount ({$amount}) cannot exceed balance due ({$balanceDue}).", 422);
        }

        $result = DB::transaction(function () use ($bill, $validated, $amount, $user) {
            $payment = AccountsBillPayment::create([
                'company_id' => $bill->company_id,
                'bill_id' => $bill->id,
                'vendor_id' => $bill->vendor_id,
                'payment_number' => $validated['payment_number'] ?? ('BPAY-' . str_pad((string) (AccountsBillPayment::count() + 1), 6, '0', STR_PAD_LEFT)),
                'payment_date' => $validated['payment_date'],
                'amount' => $amount,
                'payment_mode' => $validated['payment_mode'] ?? 'Bank Transfer',
                'reference_number' => $validated['reference_number'] ?? null,
                'paid_through' => $validated['paid_through'] ?? 'Bank Account',
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user?->id,
            ]);

            $newAmountPaid = round(((float) $bill->amount_paid) + $amount, 2);
            $newBalanceDue = round(max(0, ((float) $bill->total) - $newAmountPaid), 2);
            $newStatus = $newBalanceDue <= 0 ? 'Paid' : 'Partially Paid';

            $bill->update([
                'amount_paid' => $newAmountPaid,
                'balance_due' => $newBalanceDue,
                'status' => $newStatus,
                'updated_by' => $user?->id,
            ]);

            return [
                'payment' => $payment,
                'bill' => $bill->fresh(['items', 'attachments', 'documents', 'payments', 'vendor']),
            ];
        });

        return $this->success($result, 'Bill payment recorded successfully', 201);
    }

    /* ── Private Helpers ────────────────────────────────────────────────────── */

    private function buildFilteredQuery(Request $request)
    {
        $user = auth('api')->user();
        $query = AccountsBill::with(['items', 'attachments', 'documents', 'vendor:id,name,company_name,email']);
        $this->scopeCompany($query, $user);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('bill_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            if (strtolower($status) !== 'all') {
                $query->where('status', $status);
            }
        }

        if ($vendorId = $request->input('vendor_id')) {
            $query->where('vendor_id', $vendorId);
        }

        match ($request->input('sort_by', 'date_desc')) {
            'date_asc' => $query->orderBy('bill_date', 'asc')->orderBy('id', 'asc'),
            'amount_desc' => $query->orderBy('total', 'desc'),
            'amount_asc' => $query->orderBy('total', 'asc'),
            default => $query->orderBy('bill_date', 'desc')->orderBy('id', 'desc'),
        };

        return $query;
    }

    private function prepareExportRows($bills): array
    {
        $rows = [];
        foreach ($bills as $bill) {
            $rows[] = [
                $bill->bill_number,
                $bill->vendor_name,
                $bill->vendor_email ?? '',
                $bill->order_number ?? '',
                $bill->subject ?? '',
                $bill->bill_date ? $bill->bill_date->format('Y-m-d') : '',
                $bill->due_date ? $bill->due_date->format('Y-m-d') : '',
                $bill->payment_terms ?? '',
                $bill->accounts_payable ?? 'Accounts Payable',
                $bill->status ?? 'Draft',
                $bill->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                number_format((float) $bill->subtotal, 2, '.', ''),
                number_format((float) $bill->discount_amount, 2, '.', ''),
                $bill->tax_type ?? '',
                number_format((float) $bill->tax_total, 2, '.', ''),
                number_format((float) $bill->adjustment, 2, '.', ''),
                number_format((float) $bill->total, 2, '.', ''),
                number_format((float) $bill->amount_paid, 2, '.', ''),
                number_format((float) $bill->balance_due, 2, '.', ''),
            ];
        }

        return $rows;
    }

    private function scopeCompany($query, $user): void
    {
        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)->orWhereNull('company_id');
            });
        }
    }

    /**
     * Allow both camelCase (frontend state) and snake_case keys seamlessly.
     */
    private function normalizeRequestInputs(Request $request): void
    {
        $aliases = [
            'vendorId' => 'vendor_id',
            'purchaseOrderId' => 'purchase_order_id',
            'vendorName' => 'vendor_name',
            'vendor' => 'vendor_name',
            'vendorEmail' => 'vendor_email',
            'billNumber' => 'bill_number',
            'orderNumber' => 'order_number',
            'billDate' => 'bill_date',
            'date' => 'bill_date',
            'dueDate' => 'due_date',
            'paymentTerms' => 'payment_terms',
            'accountsPayable' => 'accounts_payable',
            'discountType' => 'discount_type',
            'taxType' => 'tax_type',
            'taxName' => 'tax_name',
            'taxRate' => 'tax_rate',
            'amountPaid' => 'amount_paid',
            'termsAndConditions' => 'terms',
            'attachmentDocumentId' => 'attachment_document_id',
        ];

        $merged = [];
        foreach ($aliases as $camel => $snake) {
            if ($request->has($camel) && !$request->has($snake)) {
                $merged[$snake] = $request->input($camel);
            }
        }

        if ($request->has('items') && is_array($request->input('items'))) {
            $normalizedItems = [];
            foreach ($request->input('items') as $item) {
                if (is_array($item)) {
                    if (isset($item['quantity']) && !isset($item['qty'])) {
                        $item['qty'] = $item['quantity'];
                    }
                    if (isset($item['itemId']) && !isset($item['item_id'])) {
                        $item['item_id'] = $item['itemId'];
                    }
                    if (isset($item['poItemId']) && !isset($item['purchase_order_item_id'])) {
                        $item['purchase_order_item_id'] = $item['poItemId'];
                    }
                    if (isset($item['customerId']) && !isset($item['customer_id'])) {
                        $item['customer_id'] = $item['customerId'];
                    }
                }
                $normalizedItems[] = $item;
            }
            $merged['items'] = $normalizedItems;
        }

        if (!empty($merged)) {
            $request->merge($merged);
        }
    }

    private function resolveVendor(array $validated, ?int $companyId, ?AccountsBill $existing = null): array
    {
        $vendorId = $validated['vendor_id'] ?? $existing?->vendor_id;
        $vendorName = $validated['vendor_name'] ?? $existing?->vendor_name ?? '';
        $vendorEmail = $validated['vendor_email'] ?? $existing?->vendor_email;

        if ($vendorId) {
            $vendor = AccountsVendor::find($vendorId);
            if ($vendor) {
                $vendorName = $vendor->name ?: ($vendor->company_name ?? $vendorName);
                $vendorEmail = $vendorEmail ?? $vendor->email;
            }
        } elseif ($vendorName !== '') {
            $vendor = AccountsVendor::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where(fn ($q) => $q->where('name', $vendorName)->orWhere('company_name', $vendorName))
                ->first();

            if ($vendor) {
                $vendorId = $vendor->id;
                $vendorEmail = $vendorEmail ?? $vendor->email;
            }
        }

        return [
            'vendor_id' => $vendorId,
            'vendor_name' => $vendorName,
            'vendor_email' => $vendorEmail,
        ];
    }

    private function calculateTotals(
        array $items,
        float $discount,
        string $discountType,
        ?string $taxType,
        float $taxRate,
        float $adjustment,
        float $amountPaid
    ): array {
        $subtotal = 0.0;
        $lineTaxTotal = 0.0;
        $preparedItems = [];

        foreach ($items as $index => $item) {
            $qty = (float) ($item['qty'] ?? 0);
            $rate = (float) ($item['rate'] ?? 0);
            $itemDiscountPct = (float) ($item['discount'] ?? 0);
            $taxPct = (float) ($item['tax'] ?? 0);

            $lineAmount = round($qty * $rate * (1 - ($itemDiscountPct / 100)), 2);
            $lineTax = round($lineAmount * ($taxPct / 100), 2);

            $subtotal += $lineAmount;
            $lineTaxTotal += $lineTax;

            $preparedItems[] = [
                'item_id' => $item['item_id'] ?? null,
                'purchase_order_item_id' => $item['purchase_order_item_id'] ?? null,
                'customer_id' => $item['customer_id'] ?? null,
                'name' => $item['name'],
                'description' => $item['description'] ?? null,
                'account' => $item['account'] ?? null,
                'customer' => $item['customer'] ?? null,
                'qty' => $qty,
                'rate' => $rate,
                'discount' => $itemDiscountPct,
                'currency' => $item['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                'tax' => $taxPct,
                'tax_amount' => $lineTax,
                'amount' => $lineAmount,
                'sort_order' => $index,
            ];
        }

        $discountAmount = $discountType === 'percentage'
            ? round($subtotal * ($discount / 100), 2)
            : round($discount, 2);

        $taxableBase = max(0, $subtotal - $discountAmount);
        $billTaxAmount = $taxRate > 0 ? round($taxableBase * ($taxRate / 100), 2) : 0.0;

        $totalTax = round($lineTaxTotal + $billTaxAmount, 2);
        $signedBillTax = $taxType === 'TDS' ? -$billTaxAmount : $billTaxAmount;

        $total = round($subtotal - $discountAmount + $lineTaxTotal + $signedBillTax + $adjustment, 2);
        $balanceDue = round(max(0, $total - $amountPaid), 2);

        return [
            'items' => $preparedItems,
            'subtotal' => round($subtotal, 2),
            'discount_amount' => $discountAmount,
            'tax_total' => $totalTax,
            'total' => $total,
            'balance_due' => $balanceDue,
        ];
    }

    private function syncLineItems(AccountsBill $bill, array $preparedItems): void
    {
        $bill->items()->delete();
        $bill->items()->createMany($preparedItems);
    }

    private function storeAttachments(Request $request, AccountsBill $bill, ?int $userId): void
    {
        if (!$request->hasFile('attachments')) {
            return;
        }

        foreach ($request->file('attachments') as $file) {
            $path = $file->store("accounts/bills/{$bill->id}", 'public');
            $bill->attachments()->create([
                'file_name' => $file->getClientOriginalName(),
                'file_path' => $path,
                'mime_type' => $file->getClientMimeType(),
                'file_size' => $file->getSize(),
                'uploaded_by' => $userId,
            ]);
        }
    }
}

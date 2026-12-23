<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsInvoiceExport;
use App\Http\Controllers\Api\Admin\Accounts\Concerns\HandlesDocumentAttachments;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsInvoiceImport;
use App\Mail\AccountsInvoiceMail;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoiceAttachment;
use App\Models\AccountsInvoicePayment;
use App\Models\AccountsItem;
use App\Models\AccountsTransactionNumberSetting;
use App\Models\Employee;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class InvoiceApiController extends ApiController
{
    use HandlesDocumentAttachments;

    private const VALID_STATUSES = [
        'Draft',
        'Sent',
        'Unpaid',
        'Overdue',
        'Partially Paid',
        'Paid',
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

    /**
     * List invoices with search, status filter, sorting, and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);
        $perPage = max(1, (int) $request->input('per_page', 15));
        return $this->success($query->paginate($perPage));
    }

    /**
     * Unified Export for Accounts Invoices (supports format=xlsx, csv, pdf).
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
     * Export Accounts Invoices to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $invoices = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($invoices);
        $filename = 'accounts_invoices_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsInvoiceExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsInvoiceExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Accounts Invoices to PDF.
     */
    public function exportPdf(Request $request)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $invoices = $this->buildFilteredQuery($request)->get();
        $export = new AccountsInvoiceExport($this->prepareExportRows($invoices));

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data' => $export->array(),
            'headings' => $export->headings(),
            'title' => 'Accounts Invoices Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download('accounts_invoices_' . now()->format('YmdHis') . '.pdf');
    }

    /**
     * Import Accounts Invoices from an Excel or CSV file.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsInvoiceImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count' => $importer->getSkippedCount(),
                'errors' => $importer->getErrors(),
            ], 'Invoices imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import invoices: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Dropdown options and auto-number preview for the Create/Edit Invoice screen.
     */
    public function formOptions(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $customers = AccountsCustomer::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->select('id', 'display_name', 'email', 'base_currency', 'payment_terms')
            ->orderBy('display_name')
            ->get();

        $items = AccountsItem::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('status', 'active')
            ->select('id', 'name', 'selling_price', 'selling_currency', 'sales_description')
            ->orderBy('name')
            ->get();

        $salespersons = Employee::query()
            ->when($companyId, fn ($q) => $q->whereHas('user', fn ($uq) => $uq->where('company_id', $companyId)))
            ->with('user:id,email')
            ->select('id', 'user_id', 'first_name', 'last_name')
            ->orderBy('first_name')
            ->get()
            ->map(fn ($emp) => [
                'id' => $emp->id,
                'name' => trim("{$emp->first_name} {$emp->last_name}"),
                'email' => $emp->user?->email,
            ]);

        $numberSetting = AccountsTransactionNumberSetting::forModule($companyId, 'invoice', 'INV-');

        return $this->success([
            'customers' => $customers,
            'items' => $items,
            'salespersons' => $salespersons,
            'currencies' => self::CURRENCIES,
            'payment_terms' => self::PAYMENT_TERMS,
            'accounts_receivable' => ['Accounts Receivable'],
            'statuses' => self::VALID_STATUSES,
            'number_settings' => $numberSetting,
            'next_invoice_number' => $numberSetting->auto_generate ? $numberSetting->formatNextNumber() : '',
        ]);
    }

    /**
     * Create a new invoice (Save as draft or Save & send).
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $request->validate([
            'customer_id' => 'nullable|exists:accounts_customers,id',
            'customer_name' => 'required_without:customer_id|string|max:255',
            'customer_email' => 'nullable|email|max:255',
            'invoice_number' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('accounts_invoices', 'invoice_number')
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at')),
            ],
            'order_number' => 'nullable|string|max:100',
            'subject' => 'nullable|string',
            'invoice_date' => 'required|date',
            'due_date' => 'nullable|date|after_or_equal:invoice_date',
            'payment_terms' => 'nullable|string|max:100',
            'accounts_receivable' => 'nullable|string|max:150',
            'salesperson_id' => 'nullable|exists:employees,id',
            'salesperson' => 'nullable|string|max:255',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'currency' => 'nullable|string|max:20',
            'discount' => 'nullable|numeric|min:0',
            'discount_type' => ['nullable', Rule::in(['percentage', 'amount'])],
            'adjustment' => 'nullable|numeric',
            'amount_paid' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'terms' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'nullable|exists:accounts_items,id',
            'items.*.name' => 'required|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.qty' => 'required|numeric|min:0',
            'items.*.rate' => 'required|numeric|min:0',
            'items.*.currency' => 'nullable|string|max:20',
            'items.*.tax' => 'nullable|numeric|min:0|max:100',
            'attachments' => 'nullable|array|max:10',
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

        $invoice = DB::transaction(function () use ($request, $validated, $user, $companyId, $attachmentDocument) {
            $numberSetting = AccountsTransactionNumberSetting::forModule($companyId, 'invoice', 'INV-');
            $invoiceNumber = $validated['invoice_number'] ?? $numberSetting->formatNextNumber();

            $customerData = $this->resolveCustomer($validated, $companyId);
            $totals = $this->calculateTotals(
                $validated['items'],
                (float) ($validated['discount'] ?? 0),
                $validated['discount_type'] ?? 'percentage',
                (float) ($validated['adjustment'] ?? 0),
                (float) ($validated['amount_paid'] ?? 0)
            );

            $status = $validated['status'] ?? 'Draft';
            $primaryCurrency = $validated['currency'] ?? ($validated['items'][0]['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId));

            $invoice = AccountsInvoice::create([
                'company_id' => $companyId,
                'customer_id' => $customerData['customer_id'],
                'customer_name' => $customerData['customer_name'],
                'customer_email' => $customerData['customer_email'],
                'invoice_number' => $invoiceNumber,
                'order_number' => $validated['order_number'] ?? null,
                'subject' => $validated['subject'] ?? null,
                'invoice_date' => $validated['invoice_date'],
                'due_date' => $validated['due_date'] ?? null,
                'payment_terms' => $validated['payment_terms'] ?? 'Due on Receipt',
                'accounts_receivable' => $validated['accounts_receivable'] ?? 'Accounts Receivable',
                'salesperson_id' => $validated['salesperson_id'] ?? null,
                'salesperson' => $validated['salesperson'] ?? null,
                'status' => $status,
                'currency' => $primaryCurrency,
                'subtotal' => $totals['subtotal'],
                'discount' => (float) ($validated['discount'] ?? 0),
                'discount_type' => $validated['discount_type'] ?? 'percentage',
                'discount_amount' => $totals['discount_amount'],
                'tax_total' => $totals['tax_total'],
                'adjustment' => (float) ($validated['adjustment'] ?? 0),
                'total' => $totals['total'],
                'amount_paid' => (float) ($validated['amount_paid'] ?? 0),
                'balance_due' => $totals['balance_due'],
                'notes' => $validated['notes'] ?? null,
                'terms' => $validated['terms'] ?? null,
                'sent_at' => $status === 'Sent' ? now() : null,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            $this->syncLineItems($invoice, $totals['items']);
            $this->storeAttachments($request, $invoice, $user?->id);
            if ($attachmentDocument) {
                $this->syncAttachmentDocument($invoice, $attachmentDocument->id, $user?->id);
            }

            if ($numberSetting->auto_generate && $invoiceNumber === $numberSetting->formatNextNumber()) {
                $numberSetting->incrementNextNumber();
            }

            return $invoice->load(['items', 'attachments', 'documents', 'customer']);
        });

        return $this->success($invoice, 'Invoice created successfully', 201);
    }

    /**
     * Show a single invoice with items, attachments, and customer details.
     */
    public function show($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsInvoice::with(['items', 'attachments', 'documents', 'payments', 'customer', 'creator:id,username,email', 'updater:id,username,email']);
        $this->scopeCompany($query, $user);

        $invoice = $query->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        return $this->success($invoice);
    }

    /**
     * Update an existing invoice, its line items, and optionally add attachments.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsInvoice::query();
        $this->scopeCompany($query, $user);

        $invoice = $query->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        $this->normalizeRequestInputs($request);
        $companyId = $invoice->company_id;

        $validated = $request->validate([
            'customer_id' => 'nullable|exists:accounts_customers,id',
            'customer_name' => 'nullable|string|max:255',
            'customer_email' => 'nullable|email|max:255',
            'invoice_number' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('accounts_invoices', 'invoice_number')
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at'))
                    ->ignore($invoice->id),
            ],
            'order_number' => 'nullable|string|max:100',
            'subject' => 'nullable|string',
            'invoice_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'payment_terms' => 'nullable|string|max:100',
            'accounts_receivable' => 'nullable|string|max:150',
            'salesperson_id' => 'nullable|exists:employees,id',
            'salesperson' => 'nullable|string|max:255',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'currency' => 'nullable|string|max:20',
            'discount' => 'nullable|numeric|min:0',
            'discount_type' => ['nullable', Rule::in(['percentage', 'amount'])],
            'adjustment' => 'nullable|numeric',
            'amount_paid' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'terms' => 'nullable|string',
            'items' => 'nullable|array|min:1',
            'items.*.item_id' => 'nullable|exists:accounts_items,id',
            'items.*.name' => 'required_with:items|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.qty' => 'required_with:items|numeric|min:0',
            'items.*.rate' => 'required_with:items|numeric|min:0',
            'items.*.currency' => 'nullable|string|max:20',
            'items.*.tax' => 'nullable|numeric|min:0|max:100',
            'attachments' => 'nullable|array|max:10',
            'attachments.*' => 'file|max:10240',
            'attachment_document_id' => 'nullable|integer|exists:accounts_documents,id',
        ]);

        $hasDocumentParam = array_key_exists('attachment_document_id', $validated);
        $attachmentDocumentId = $hasDocumentParam ? ($validated['attachment_document_id'] ? (int) $validated['attachment_document_id'] : null) : null;
        if ($attachmentDocumentId !== null && !$this->resolveAccessibleDocument($attachmentDocumentId, $user)) {
            return $this->error('Selected document was not found or is not accessible.', 422);
        }

        if ($request->hasFile('attachments')) {
            $existingCount = $invoice->attachments()->count();
            $incomingCount = count($request->file('attachments'));
            if ($existingCount + $incomingCount > 10) {
                return $this->error('An invoice can have at most 10 attachments.', 422);
            }
        }

        $updated = DB::transaction(function () use ($request, $validated, $invoice, $user, $companyId, $hasDocumentParam, $attachmentDocumentId) {
            $customerData = $this->resolveCustomer($validated, $companyId, $invoice);

            $itemsInput = $validated['items'] ?? $invoice->items()->get()->map(fn ($i) => [
                'item_id' => $i->item_id,
                'name' => $i->name,
                'description' => $i->description,
                'qty' => (float) $i->qty,
                'rate' => (float) $i->rate,
                'currency' => $i->currency,
                'tax' => (float) $i->tax,
            ])->toArray();

            $discount = array_key_exists('discount', $validated) ? (float) $validated['discount'] : (float) $invoice->discount;
            $discountType = $validated['discount_type'] ?? $invoice->discount_type;
            $adjustment = array_key_exists('adjustment', $validated) ? (float) $validated['adjustment'] : (float) $invoice->adjustment;
            $amountPaid = array_key_exists('amount_paid', $validated) ? (float) $validated['amount_paid'] : (float) $invoice->amount_paid;

            $totals = $this->calculateTotals($itemsInput, $discount, $discountType, $adjustment, $amountPaid);
            $newStatus = $validated['status'] ?? $invoice->status;

            $invoice->update([
                'customer_id' => $customerData['customer_id'],
                'customer_name' => $customerData['customer_name'],
                'customer_email' => $customerData['customer_email'],
                'invoice_number' => $validated['invoice_number'] ?? $invoice->invoice_number,
                'order_number' => array_key_exists('order_number', $validated) ? $validated['order_number'] : $invoice->order_number,
                'subject' => array_key_exists('subject', $validated) ? $validated['subject'] : $invoice->subject,
                'invoice_date' => $validated['invoice_date'] ?? $invoice->invoice_date,
                'due_date' => array_key_exists('due_date', $validated) ? $validated['due_date'] : $invoice->due_date,
                'payment_terms' => $validated['payment_terms'] ?? $invoice->payment_terms,
                'accounts_receivable' => $validated['accounts_receivable'] ?? $invoice->accounts_receivable,
                'salesperson_id' => array_key_exists('salesperson_id', $validated) ? $validated['salesperson_id'] : $invoice->salesperson_id,
                'salesperson' => array_key_exists('salesperson', $validated) ? $validated['salesperson'] : $invoice->salesperson,
                'status' => $newStatus,
                'currency' => $validated['currency'] ?? ($itemsInput[0]['currency'] ?? $invoice->currency),
                'subtotal' => $totals['subtotal'],
                'discount' => $discount,
                'discount_type' => $discountType,
                'discount_amount' => $totals['discount_amount'],
                'tax_total' => $totals['tax_total'],
                'adjustment' => $adjustment,
                'total' => $totals['total'],
                'amount_paid' => $amountPaid,
                'balance_due' => $totals['balance_due'],
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $invoice->notes,
                'terms' => array_key_exists('terms', $validated) ? $validated['terms'] : $invoice->terms,
                'sent_at' => ($newStatus === 'Sent' && !$invoice->sent_at) ? now() : $invoice->sent_at,
                'updated_by' => $user?->id,
            ]);

            if (array_key_exists('items', $validated)) {
                $this->syncLineItems($invoice, $totals['items']);
            }

            $this->storeAttachments($request, $invoice, $user?->id);
            if ($hasDocumentParam) {
                $this->syncAttachmentDocument($invoice, $attachmentDocumentId, $user?->id, true);
            }

            return $invoice->fresh(['items', 'attachments', 'documents', 'customer']);
        });

        return $this->success($updated, 'Invoice updated successfully');
    }

    /**
     * Soft-delete an invoice.
     */
    public function destroy($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsInvoice::query();
        $this->scopeCompany($query, $user);

        $invoice = $query->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        $invoice->delete();
        return $this->success(null, 'Invoice deleted successfully');
    }

    /**
     * Update only the invoice status.
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsInvoice::query();
        $this->scopeCompany($query, $user);

        $invoice = $query->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(self::VALID_STATUSES)],
        ]);

        $invoice->update([
            'status' => $validated['status'],
            'sent_at' => ($validated['status'] === 'Sent' && !$invoice->sent_at) ? now() : $invoice->sent_at,
            'updated_by' => $user?->id,
        ]);

        return $this->success($invoice->fresh(), 'Invoice status updated successfully');
    }

    /**
     * Delete a single attachment from an invoice.
     */
    public function deleteAttachment($id, $attachmentId): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsInvoice::query();
        $this->scopeCompany($query, $user);

        $invoice = $query->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        $attachment = AccountsInvoiceAttachment::where('invoice_id', $invoice->id)->find($attachmentId);
        if ($attachment) {
            if ($attachment->file_path && Storage::disk('public')->exists($attachment->file_path)) {
                Storage::disk('public')->delete($attachment->file_path);
            }

            $attachment->delete();
            return $this->success(null, 'Attachment deleted successfully');
        }

        if ($this->unlinkDocumentAttachment($invoice, $attachmentId)) {
            return $this->success(null, 'Attachment unlinked successfully');
        }

        return $this->error('Attachment not found', 404);
    }

    /**
     * Get Invoice Number Preferences (for TransactionNumberSettingsModal).
     */
    public function getNumberSettings(): JsonResponse
    {
        $user = auth('api')->user();
        $setting = AccountsTransactionNumberSetting::forModule($user?->company_id, 'invoice', 'INV-');

        return $this->success([
            'auto_generate' => $setting->auto_generate,
            'prefix' => $setting->prefix,
            'next_number' => $setting->next_number,
            'restart_fiscal_year' => $setting->restart_fiscal_year,
            'preview' => $setting->auto_generate ? $setting->formatNextNumber() : '',
        ]);
    }

    /**
     * Update Invoice Number Preferences.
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
        $setting = AccountsTransactionNumberSetting::forModule($user?->company_id, 'invoice', 'INV-');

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
        ], 'Invoice number settings updated successfully');
    }

    /**
     * Download a single invoice as PDF (or stream preview if ?preview=1).
     */
    public function downloadPdf(Request $request, $id)
    {
        $user = auth('api')->user();
        $query = AccountsInvoice::with(['items', 'customer', 'payments']);
        $this->scopeCompany($query, $user);

        $invoice = $query->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $pdf = Pdf::loadView('pdf.invoice', [
            'invoice' => $invoice,
        ])->setPaper('a4', 'portrait');

        $filename = 'Invoice_' . ($invoice->invoice_number ?: $invoice->id) . '.pdf';

        if ($request->boolean('preview')) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    /**
     * Send an invoice via email (with optional PDF attachment).
     */
    public function sendEmail(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsInvoice::with(['items', 'customer']);
        $this->scopeCompany($query, $user);

        $invoice = $query->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        $validated = $request->validate([
            'to' => 'nullable|email|max:255',
            'cc' => 'nullable|array',
            'cc.*' => 'email|max:255',
            'subject' => 'nullable|string|max:255',
            'message' => 'nullable|string',
            'attach_pdf' => 'nullable|boolean',
        ]);

        $recipient = $validated['to'] ?? $invoice->customer_email ?? $invoice->customer?->email;
        if (empty($recipient)) {
            return $this->error('Recipient email is required (customer has no email on file).', 422);
        }

        $emailSubject = $validated['subject'] ?? "Invoice {$invoice->invoice_number}";
        $messageBody = $validated['message'] ?? "Dear {$invoice->customer_name},\n\nPlease find attached your invoice {$invoice->invoice_number} for {$invoice->currency} " . number_format((float) $invoice->total, 2) . ".\n\nThank you for your business.";
        $attachPdf = $request->has('attach_pdf') ? (bool) $validated['attach_pdf'] : true;

        $pdfContent = null;
        if ($attachPdf) {
            $pdfContent = Pdf::loadView('pdf.invoice', ['invoice' => $invoice])
                ->setPaper('a4', 'portrait')
                ->output();
        }

        try {
            $mail = Mail::to($recipient);
            if (!empty($validated['cc'])) {
                $mail->cc($validated['cc']);
            }
            $mail->send(new AccountsInvoiceMail(
                $invoice,
                $emailSubject,
                $messageBody,
                $pdfContent,
                'Invoice_' . ($invoice->invoice_number ?: $invoice->id) . '.pdf'
            ));

            if ($invoice->status === 'Draft') {
                $invoice->update([
                    'status' => 'Sent',
                    'sent_at' => $invoice->sent_at ?? now(),
                    'updated_by' => $user?->id,
                ]);
            } elseif (!$invoice->sent_at) {
                $invoice->update(['sent_at' => now()]);
            }

            return $this->success([
                'sent_to' => $recipient,
                'invoice' => $invoice->fresh(),
            ], 'Invoice email sent successfully');
        } catch (\Throwable $e) {
            return $this->error('Failed to send invoice email: ' . $e->getMessage(), 500);
        }
    }

    /**
     * List recorded payments for an invoice.
     */
    public function payments($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsInvoice::query();
        $this->scopeCompany($query, $user);

        $invoice = $query->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        return $this->success($invoice->payments()->get());
    }

    /**
     * Record a payment against an invoice and update amount_paid, balance_due, and status.
     */
    public function recordPayment(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsInvoice::query();
        $this->scopeCompany($query, $user);

        $invoice = $query->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        $aliases = [
            'paymentDate' => 'payment_date',
            'paymentMode' => 'payment_mode',
            'referenceNumber' => 'reference_number',
            'depositTo' => 'deposit_to',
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
            'deposit_to' => 'nullable|string|max:150',
            'payment_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
        ]);

        $amount = round((float) $validated['amount'], 2);
        $balanceDue = round((float) $invoice->balance_due, 2);

        if ($balanceDue <= 0) {
            return $this->error('This invoice is already fully paid.', 422);
        }

        if ($amount > $balanceDue) {
            return $this->error("Payment amount ({$amount}) cannot exceed balance due ({$balanceDue}).", 422);
        }

        $result = DB::transaction(function () use ($invoice, $validated, $amount, $user) {
            $payment = AccountsInvoicePayment::create([
                'company_id' => $invoice->company_id,
                'invoice_id' => $invoice->id,
                'customer_id' => $invoice->customer_id,
                'payment_number' => $validated['payment_number'] ?? ('PAY-' . str_pad((string) (AccountsInvoicePayment::count() + 1), 6, '0', STR_PAD_LEFT)),
                'payment_date' => $validated['payment_date'],
                'amount' => $amount,
                'payment_mode' => $validated['payment_mode'] ?? 'Bank Transfer',
                'reference_number' => $validated['reference_number'] ?? null,
                'deposit_to' => $validated['deposit_to'] ?? 'Bank Account',
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user?->id,
            ]);

            $newAmountPaid = round(((float) $invoice->amount_paid) + $amount, 2);
            $newBalanceDue = round(max(0, ((float) $invoice->total) - $newAmountPaid), 2);
            $newStatus = $newBalanceDue <= 0 ? 'Paid' : 'Partially Paid';

            $invoice->update([
                'amount_paid' => $newAmountPaid,
                'balance_due' => $newBalanceDue,
                'status' => $newStatus,
                'updated_by' => $user?->id,
            ]);

            return [
                'payment' => $payment,
                'invoice' => $invoice->fresh(['items', 'attachments', 'documents', 'payments', 'customer']),
            ];
        });

        return $this->success($result, 'Payment recorded successfully', 201);
    }

    /* ── Private Helpers ────────────────────────────────────────────────────── */

    private function buildFilteredQuery(Request $request)
    {
        $user = auth('api')->user();
        $query = AccountsInvoice::with(['items', 'attachments', 'documents', 'customer:id,display_name,email']);
        $this->scopeCompany($query, $user);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            if (strtolower($status) !== 'all') {
                $query->where('status', $status);
            }
        }

        if ($customerId = $request->input('customer_id')) {
            $query->where('customer_id', $customerId);
        }

        match ($request->input('sort_by', 'date_desc')) {
            'date_asc' => $query->orderBy('invoice_date', 'asc')->orderBy('id', 'asc'),
            'amount_desc' => $query->orderBy('total', 'desc'),
            'amount_asc' => $query->orderBy('total', 'asc'),
            default => $query->orderBy('invoice_date', 'desc')->orderBy('id', 'desc'),
        };

        return $query;
    }

    private function prepareExportRows($invoices): array
    {
        $rows = [];
        foreach ($invoices as $invoice) {
            $rows[] = [
                $invoice->invoice_number,
                $invoice->customer_name,
                $invoice->customer_email ?? '',
                $invoice->order_number ?? '',
                $invoice->subject ?? '',
                $invoice->invoice_date ? $invoice->invoice_date->format('Y-m-d') : '',
                $invoice->due_date ? $invoice->due_date->format('Y-m-d') : '',
                $invoice->payment_terms ?? '',
                $invoice->salesperson ?? '',
                $invoice->status ?? 'Draft',
                $invoice->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                number_format((float) $invoice->subtotal, 2, '.', ''),
                number_format((float) $invoice->discount_amount, 2, '.', ''),
                number_format((float) $invoice->tax_total, 2, '.', ''),
                number_format((float) $invoice->adjustment, 2, '.', ''),
                number_format((float) $invoice->total, 2, '.', ''),
                number_format((float) $invoice->amount_paid, 2, '.', ''),
                number_format((float) $invoice->balance_due, 2, '.', ''),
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
            'customerId' => 'customer_id',
            'customerName' => 'customer_name',
            'customerEmail' => 'customer_email',
            'invoiceNumber' => 'invoice_number',
            'orderNumber' => 'order_number',
            'invoiceDate' => 'invoice_date',
            'dueDate' => 'due_date',
            'paymentTerms' => 'payment_terms',
            'accountsReceivable' => 'accounts_receivable',
            'salespersonId' => 'salesperson_id',
            'discountType' => 'discount_type',
            'amountPaid' => 'amount_paid',
            'attachmentDocumentId' => 'attachment_document_id',
        ];

        $merged = [];
        foreach ($aliases as $camel => $snake) {
            if ($request->has($camel) && !$request->has($snake)) {
                $merged[$snake] = $request->input($camel);
            }
        }

        if (!empty($merged)) {
            $request->merge($merged);
        }
    }

    private function resolveCustomer(array $validated, ?int $companyId, ?AccountsInvoice $existing = null): array
    {
        $customerId = $validated['customer_id'] ?? $existing?->customer_id;
        $customerName = $validated['customer_name'] ?? $existing?->customer_name ?? '';
        $customerEmail = $validated['customer_email'] ?? $existing?->customer_email;

        if ($customerId) {
            $customer = AccountsCustomer::find($customerId);
            if ($customer) {
                $customerName = $customer->display_name;
                $customerEmail = $customerEmail ?? $customer->email;
            }
        } elseif ($customerName !== '') {
            $customer = AccountsCustomer::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where('display_name', $customerName)
                ->first();

            if ($customer) {
                $customerId = $customer->id;
                $customerEmail = $customerEmail ?? $customer->email;
            }
        }

        return [
            'customer_id' => $customerId,
            'customer_name' => $customerName,
            'customer_email' => $customerEmail,
        ];
    }

    private function calculateTotals(
        array $items,
        float $discount,
        string $discountType,
        float $adjustment,
        float $amountPaid
    ): array {
        $subtotal = 0.0;
        $taxTotal = 0.0;
        $preparedItems = [];

        foreach ($items as $index => $item) {
            $qty = (float) ($item['qty'] ?? 0);
            $rate = (float) ($item['rate'] ?? 0);
            $taxPct = (float) ($item['tax'] ?? 0);

            $lineAmount = round($qty * $rate, 2);
            $lineTax = round($lineAmount * ($taxPct / 100), 2);

            $subtotal += $lineAmount;
            $taxTotal += $lineTax;

            $preparedItems[] = [
                'item_id' => $item['item_id'] ?? null,
                'name' => $item['name'],
                'description' => $item['description'] ?? null,
                'qty' => $qty,
                'rate' => $rate,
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

        $total = round($subtotal + $taxTotal - $discountAmount + $adjustment, 2);
        $balanceDue = round($total - $amountPaid, 2);

        return [
            'items' => $preparedItems,
            'subtotal' => round($subtotal, 2),
            'discount_amount' => $discountAmount,
            'tax_total' => round($taxTotal, 2),
            'total' => $total,
            'balance_due' => $balanceDue,
        ];
    }

    private function syncLineItems(AccountsInvoice $invoice, array $preparedItems): void
    {
        $invoice->items()->delete();
        $invoice->items()->createMany($preparedItems);
    }

    private function storeAttachments(Request $request, AccountsInvoice $invoice, ?int $userId): void
    {
        if (!$request->hasFile('attachments')) {
            return;
        }

        foreach ($request->file('attachments') as $file) {
            $path = $file->store("accounts/invoices/{$invoice->id}", 'public');
            $invoice->attachments()->create([
                'file_name' => $file->getClientOriginalName(),
                'file_path' => $path,
                'mime_type' => $file->getClientMimeType(),
                'file_size' => $file->getSize(),
                'uploaded_by' => $userId,
            ]);
        }
    }
}

<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsExpenseExport;
use App\Http\Controllers\Api\Admin\Accounts\Concerns\HandlesDocumentAttachments;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsExpenseImport;
use App\Models\AccountsCustomer;
use App\Models\AccountsExpense;
use App\Models\AccountsExpenseAttachment;
use App\Models\AccountsRecurringExpense;
use App\Models\AccountsVendor;
use App\Models\Employee;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class ExpenseApiController extends ApiController
{
    use HandlesDocumentAttachments;

    private const VALID_STATUSES = [
        'Paid',
        'Draft',
        'Unbilled',
        'Invoiced',
    ];

    private const CURRENCIES = [
        'INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY',
    ];

    private const EXPENSE_ACCOUNTS = [
        'Advertising And Marketing',
        'Automobile Expense',
        'Job Costing',
        'Office Supplies',
        'Rent Expense',
        'Travel Expense',
        'Utilities',
        'Software & Subscriptions',
        'Repairs',
        'Other Expenses',
    ];

    private const PAID_THROUGH_ACCOUNTS = [
        'Petty Cash',
        'Undeposited Funds',
        'Bank Account',
    ];

    /**
     * List expenses with search, billable filter, status filter, sorting, and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);
        $perPage = max(1, (int) $request->input('per_page', 15));

        return $this->success($query->paginate($perPage));
    }

    /**
     * Unified Export for Accounts Expenses (supports format=xlsx, csv, pdf).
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
     * Export Accounts Expenses to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $expenses = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($expenses);
        $filename = 'accounts_expenses_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsExpenseExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsExpenseExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Accounts Expenses to PDF.
     */
    public function exportPdf(Request $request)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $expenses = $this->buildFilteredQuery($request)->get();
        $export = new AccountsExpenseExport($this->prepareExportRows($expenses));

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data' => $export->array(),
            'headings' => $export->headings(),
            'title' => 'Accounts Expenses Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download('accounts_expenses_' . now()->format('YmdHis') . '.pdf');
    }

    /**
     * Download a sample import template for Expenses (CSV or XLSX).
     */
    public function downloadTemplate(Request $request)
    {
        $sampleRows = [
            [
                now()->format('Y-m-d'),
                'Office Supplies',
                'Acme Corp',
                'Petty Cash',
                '',
                'No',
                'INV-1001',
                '',
                'standard',
                \App\Models\RegionalSetting::getDefaultCurrency(),
                '450.00',
                'Paid',
                'Printer paper and stationery',
            ],
        ];

        $format = strtolower((string) $request->input('format', 'csv'));
        if ($format === 'xlsx') {
            return Excel::download(new AccountsExpenseExport($sampleRows), 'expenses_import_template.xlsx', \Maatwebsite\Excel\Excel::XLSX);
        }

        return Excel::download(new AccountsExpenseExport($sampleRows), 'expenses_import_template.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    /**
     * Import Accounts Expenses from an Excel or CSV file.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsExpenseImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count' => $importer->getSkippedCount(),
                'errors' => $importer->getErrors(),
            ], 'Expenses imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import expenses: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Dropdown options for Record Expense / Record Mileage / Bulk Add screens.
     */
    public function formOptions(): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $vendors = AccountsVendor::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->select('id', 'name', 'company_name', 'email', 'currency')
            ->orderBy('name')
            ->get();

        $customers = AccountsCustomer::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->select('id', 'display_name', 'email')
            ->orderBy('display_name')
            ->get();

        $employees = Employee::query()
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

        return $this->success([
            'expense_accounts' => self::EXPENSE_ACCOUNTS,
            'paid_through_accounts' => self::PAID_THROUGH_ACCOUNTS,
            'vendors' => $vendors,
            'customers' => $customers,
            'employees' => $employees,
            'currencies' => self::CURRENCIES,
            'statuses' => self::VALID_STATUSES,
            'expense_types' => ['standard', 'mileage'],
            'mileage_methods' => ['distance', 'odometer'],
        ]);
    }

    /**
     * Record a single expense (standard or mileage), with optional itemized lines and receipts.
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $request->validate([
            'expense_type' => ['nullable', Rule::in(['standard', 'mileage'])],
            'expense_date' => 'required|date',
            'expense_account' => 'required_unless:expense_type,mileage|nullable|string|max:150',
            'paid_through' => 'nullable|string|max:150',
            'amount' => 'required|numeric|min:0',
            'currency' => 'nullable|string|max:20',
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'vendor_name' => 'nullable|string|max:255',
            'customer_id' => 'nullable|exists:accounts_customers,id',
            'customer_name' => 'nullable|string|max:255',
            'employee_id' => 'nullable|exists:employees,id',
            'employee_name' => 'nullable|string|max:255',
            'invoice_number' => 'nullable|string|max:100',
            'project' => 'nullable|string|max:255',
            'is_billable' => 'nullable|boolean',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'notes' => 'nullable|string|max:500',
            'mileage_calculation_method' => ['nullable', Rule::in(['distance', 'odometer'])],
            'distance' => 'nullable|numeric|min:0',
            'rate_per_km' => 'nullable|numeric|min:0',
            'items' => 'nullable|array',
            'items.*.expense_account' => 'required_with:items|string|max:150',
            'items.*.description' => 'nullable|string',
            'items.*.amount' => 'required_with:items|numeric|min:0',
            'attachments' => 'nullable|array|max:10',
            'attachments.*' => 'file|max:10240',
            'receipts' => 'nullable|array|max:10',
            'receipts.*' => 'file|max:10240',
            'attachment_document_id' => 'nullable|integer|exists:accounts_documents,id',
        ]);

        $attachmentDocument = null;
        if (!empty($validated['attachment_document_id'])) {
            $attachmentDocument = $this->resolveAccessibleDocument((int) $validated['attachment_document_id'], $user);
            if (!$attachmentDocument) {
                return $this->error('Selected document was not found or is not accessible.', 422);
            }
        }

        $expense = DB::transaction(function () use ($request, $validated, $user, $companyId, $attachmentDocument) {
            $vendorData = $this->resolveVendor($validated, $companyId);
            $customerData = $this->resolveCustomer($validated, $companyId);

            $expenseType = $validated['expense_type'] ?? 'standard';
            $expenseAccount = $validated['expense_account']
                ?? ($expenseType === 'mileage' ? 'Automobile Expense' : 'Other Expenses');

            $isBillable = array_key_exists('is_billable', $validated)
                ? (bool) $validated['is_billable']
                : !empty($customerData['customer_name']);

            $expense = AccountsExpense::create([
                'company_id' => $companyId,
                'vendor_id' => $vendorData['vendor_id'],
                'vendor_name' => $vendorData['vendor_name'],
                'customer_id' => $customerData['customer_id'],
                'customer_name' => $customerData['customer_name'],
                'employee_id' => $validated['employee_id'] ?? null,
                'employee_name' => $validated['employee_name'] ?? null,
                'expense_type' => $expenseType,
                'expense_date' => $validated['expense_date'],
                'expense_account' => $expenseAccount,
                'paid_through' => $validated['paid_through'] ?? 'Undeposited Funds',
                'amount' => round((float) $validated['amount'], 2),
                'currency' => $validated['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'invoice_number' => $validated['invoice_number'] ?? null,
                'project' => $validated['project'] ?? null,
                'is_billable' => $isBillable,
                'status' => $validated['status'] ?? 'Paid',
                'notes' => $validated['notes'] ?? null,
                'mileage_calculation_method' => $validated['mileage_calculation_method'] ?? null,
                'distance' => isset($validated['distance']) ? round((float) $validated['distance'], 2) : null,
                'rate_per_km' => isset($validated['rate_per_km']) ? round((float) $validated['rate_per_km'], 2) : null,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            if (!empty($validated['items'])) {
                $this->syncLineItems($expense, $validated['items']);
            }

            $this->storeAttachments($request, $expense, $user?->id);
            if ($attachmentDocument) {
                $this->syncAttachmentDocument($expense, $attachmentDocument->id, $user?->id);
            }

            return $expense->load(['items', 'attachments', 'documents', 'vendor', 'customer', 'employee']);
        });

        return $this->success($expense, 'Expense recorded successfully', 201);
    }

    /**
     * Bulk add multiple expenses at once (Bulk add expenses tab).
     */
    public function bulkStore(Request $request): JsonResponse
    {
        $rows = $request->input('expenses') ?? $request->input('rows') ?? [];
        if (!is_array($rows) || empty($rows)) {
            return $this->error('At least one expense row is required.', 422);
        }

        $normalized = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $normalized[] = [
                'expense_date' => $row['expense_date'] ?? $row['date'] ?? now()->toDateString(),
                'expense_account' => $row['expense_account'] ?? $row['expenseAccount'] ?? '',
                'amount' => $row['amount'] ?? 0,
                'paid_through' => $row['paid_through'] ?? $row['paidThrough'] ?? 'Undeposited Funds',
                'vendor_id' => $row['vendor_id'] ?? $row['vendorId'] ?? null,
                'vendor_name' => $row['vendor_name'] ?? $row['vendor'] ?? null,
                'customer_id' => $row['customer_id'] ?? $row['customerId'] ?? null,
                'customer_name' => $row['customer_name'] ?? $row['customerName'] ?? null,
                'project' => $row['project'] ?? null,
                'is_billable' => $row['is_billable'] ?? $row['isBillable'] ?? $row['billable'] ?? false,
                'currency' => $row['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($user?->company_id),
                'status' => $row['status'] ?? 'Paid',
            ];
        }

        $request->merge(['expenses_normalized' => $normalized]);
        $validated = $request->validate([
            'expenses_normalized' => 'required|array|min:1',
            'expenses_normalized.*.expense_date' => 'required|date',
            'expenses_normalized.*.expense_account' => 'required|string|max:150',
            'expenses_normalized.*.amount' => 'required|numeric|min:0',
            'expenses_normalized.*.paid_through' => 'nullable|string|max:150',
            'expenses_normalized.*.vendor_id' => 'nullable|exists:accounts_vendors,id',
            'expenses_normalized.*.vendor_name' => 'nullable|string|max:255',
            'expenses_normalized.*.customer_id' => 'nullable|exists:accounts_customers,id',
            'expenses_normalized.*.customer_name' => 'nullable|string|max:255',
            'expenses_normalized.*.project' => 'nullable|string|max:255',
            'expenses_normalized.*.is_billable' => 'nullable|boolean',
            'expenses_normalized.*.currency' => 'nullable|string|max:20',
            'expenses_normalized.*.status' => ['nullable', Rule::in(self::VALID_STATUSES)],
        ]);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $created = DB::transaction(function () use ($validated, $user, $companyId) {
            $results = [];
            foreach ($validated['expenses_normalized'] as $row) {
                $vendorData = $this->resolveVendor($row, $companyId);
                $customerData = $this->resolveCustomer($row, $companyId);
                $isBillable = (bool) ($row['is_billable'] ?? !empty($customerData['customer_name']));

                $results[] = AccountsExpense::create([
                    'company_id' => $companyId,
                    'vendor_id' => $vendorData['vendor_id'],
                    'vendor_name' => $vendorData['vendor_name'],
                    'customer_id' => $customerData['customer_id'],
                    'customer_name' => $customerData['customer_name'],
                    'expense_type' => 'standard',
                    'expense_date' => $row['expense_date'],
                    'expense_account' => $row['expense_account'],
                    'paid_through' => $row['paid_through'] ?? 'Undeposited Funds',
                    'amount' => round((float) $row['amount'], 2),
                    'currency' => $row['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                    'project' => $row['project'] ?? null,
                    'is_billable' => $isBillable,
                    'status' => $row['status'] ?? 'Paid',
                    'created_by' => $user?->id,
                    'updated_by' => $user?->id,
                ]);
            }
            return $results;
        });

        return $this->success($created, count($created) . ' expenses recorded successfully', 201);
    }

    /**
     * Show a single expense with items, attachments, vendor, and customer.
     */
    public function show($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsExpense::with(['items', 'attachments', 'documents', 'vendor', 'customer', 'employee', 'creator:id,username,email', 'updater:id,username,email']);
        $this->scopeCompany($query, $user);

        $expense = $query->find($id);
        if (!$expense) {
            return $this->error('Expense not found', 404);
        }

        return $this->success($expense);
    }

    /**
     * Update an existing expense and optionally add receipt attachments.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsExpense::query();
        $this->scopeCompany($query, $user);

        $expense = $query->find($id);
        if (!$expense) {
            return $this->error('Expense not found', 404);
        }

        $this->normalizeRequestInputs($request);
        $companyId = $expense->company_id;

        $validated = $request->validate([
            'expense_type' => ['nullable', Rule::in(['standard', 'mileage'])],
            'expense_date' => 'nullable|date',
            'expense_account' => 'nullable|string|max:150',
            'paid_through' => 'nullable|string|max:150',
            'amount' => 'nullable|numeric|min:0',
            'currency' => 'nullable|string|max:20',
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'vendor_name' => 'nullable|string|max:255',
            'customer_id' => 'nullable|exists:accounts_customers,id',
            'customer_name' => 'nullable|string|max:255',
            'employee_id' => 'nullable|exists:employees,id',
            'employee_name' => 'nullable|string|max:255',
            'invoice_number' => 'nullable|string|max:100',
            'project' => 'nullable|string|max:255',
            'is_billable' => 'nullable|boolean',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'notes' => 'nullable|string|max:500',
            'mileage_calculation_method' => ['nullable', Rule::in(['distance', 'odometer'])],
            'distance' => 'nullable|numeric|min:0',
            'rate_per_km' => 'nullable|numeric|min:0',
            'items' => 'nullable|array',
            'items.*.expense_account' => 'required_with:items|string|max:150',
            'items.*.description' => 'nullable|string',
            'items.*.amount' => 'required_with:items|numeric|min:0',
            'attachments' => 'nullable|array|max:10',
            'attachments.*' => 'file|max:10240',
            'receipts' => 'nullable|array|max:10',
            'receipts.*' => 'file|max:10240',
            'attachment_document_id' => 'nullable|integer|exists:accounts_documents,id',
        ]);

        $hasDocumentParam = array_key_exists('attachment_document_id', $validated);
        $attachmentDocumentId = $hasDocumentParam ? ($validated['attachment_document_id'] ? (int) $validated['attachment_document_id'] : null) : null;
        if ($attachmentDocumentId !== null && !$this->resolveAccessibleDocument($attachmentDocumentId, $user)) {
            return $this->error('Selected document was not found or is not accessible.', 422);
        }

        $updated = DB::transaction(function () use ($request, $validated, $expense, $user, $companyId, $hasDocumentParam, $attachmentDocumentId) {
            $vendorData = $this->resolveVendor($validated, $companyId, $expense);
            $customerData = $this->resolveCustomer($validated, $companyId, $expense);

            $isBillable = array_key_exists('is_billable', $validated)
                ? (bool) $validated['is_billable']
                : (!empty($customerData['customer_name']) ? true : $expense->is_billable);

            $expense->update([
                'vendor_id' => $vendorData['vendor_id'],
                'vendor_name' => $vendorData['vendor_name'],
                'customer_id' => $customerData['customer_id'],
                'customer_name' => $customerData['customer_name'],
                'employee_id' => array_key_exists('employee_id', $validated) ? $validated['employee_id'] : $expense->employee_id,
                'employee_name' => array_key_exists('employee_name', $validated) ? $validated['employee_name'] : $expense->employee_name,
                'expense_type' => $validated['expense_type'] ?? $expense->expense_type,
                'expense_date' => $validated['expense_date'] ?? $expense->expense_date,
                'expense_account' => $validated['expense_account'] ?? $expense->expense_account,
                'paid_through' => $validated['paid_through'] ?? $expense->paid_through,
                'amount' => array_key_exists('amount', $validated) ? round((float) $validated['amount'], 2) : $expense->amount,
                'currency' => $validated['currency'] ?? $expense->currency,
                'invoice_number' => array_key_exists('invoice_number', $validated) ? $validated['invoice_number'] : $expense->invoice_number,
                'project' => array_key_exists('project', $validated) ? $validated['project'] : $expense->project,
                'is_billable' => $isBillable,
                'status' => $validated['status'] ?? $expense->status,
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $expense->notes,
                'mileage_calculation_method' => array_key_exists('mileage_calculation_method', $validated) ? $validated['mileage_calculation_method'] : $expense->mileage_calculation_method,
                'distance' => array_key_exists('distance', $validated) ? ($validated['distance'] !== null ? round((float) $validated['distance'], 2) : null) : $expense->distance,
                'rate_per_km' => array_key_exists('rate_per_km', $validated) ? ($validated['rate_per_km'] !== null ? round((float) $validated['rate_per_km'], 2) : null) : $expense->rate_per_km,
                'updated_by' => $user?->id,
            ]);

            if (array_key_exists('items', $validated)) {
                $this->syncLineItems($expense, $validated['items'] ?? []);
            }

            $this->storeAttachments($request, $expense, $user?->id);
            if ($hasDocumentParam) {
                $this->syncAttachmentDocument($expense, $attachmentDocumentId, $user?->id, true);
            }

            return $expense->fresh(['items', 'attachments', 'documents', 'vendor', 'customer', 'employee']);
        });

        return $this->success($updated, 'Expense updated successfully');
    }

    /**
     * Soft-delete an expense.
     */
    public function destroy($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsExpense::query();
        $this->scopeCompany($query, $user);

        $expense = $query->find($id);
        if (!$expense) {
            return $this->error('Expense not found', 404);
        }

        $expense->delete();
        return $this->success(null, 'Expense deleted successfully');
    }

    /**
     * Upload receipt attachments directly to an existing expense (from drawer dropzone).
     */
    public function uploadAttachments(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsExpense::query();
        $this->scopeCompany($query, $user);

        $expense = $query->find($id);
        if (!$expense) {
            return $this->error('Expense not found', 404);
        }

        $request->validate([
            'attachments' => 'required_without:receipts|array|max:10',
            'attachments.*' => 'file|max:10240',
            'receipts' => 'required_without:attachments|array|max:10',
            'receipts.*' => 'file|max:10240',
        ]);

        $this->storeAttachments($request, $expense, $user?->id);

        return $this->success($expense->attachments()->get(), 'Receipts uploaded successfully', 201);
    }

    /**
     * Delete a single receipt attachment from an expense.
     */
    public function deleteAttachment($id, $attachmentId): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsExpense::query();
        $this->scopeCompany($query, $user);

        $expense = $query->find($id);
        if (!$expense) {
            return $this->error('Expense not found', 404);
        }

        $attachment = AccountsExpenseAttachment::where('expense_id', $expense->id)->find($attachmentId);
        if ($attachment) {
            if ($attachment->file_path && Storage::disk('public')->exists($attachment->file_path)) {
                Storage::disk('public')->delete($attachment->file_path);
            }

            $attachment->delete();
            return $this->success(null, 'Attachment deleted successfully');
        }

        if ($this->unlinkDocumentAttachment($expense, $attachmentId)) {
            return $this->success(null, 'Attachment unlinked successfully');
        }

        return $this->error('Attachment not found', 404);
    }

    /**
     * Download a single expense as PDF (or stream preview if ?preview=1).
     */
    public function downloadPdf(Request $request, $id)
    {
        $user = auth('api')->user();
        $query = AccountsExpense::with(['items', 'vendor', 'customer', 'employee']);
        $this->scopeCompany($query, $user);

        $expense = $query->find($id);
        if (!$expense) {
            return $this->error('Expense not found', 404);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $pdf = Pdf::loadView('pdf.expense', [
            'expense' => $expense,
        ])->setPaper('a4', 'portrait');

        $filename = 'Expense_' . $expense->id . '.pdf';

        if ($request->boolean('preview')) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    /**
     * Convert an existing expense into a recurring expense profile ("Make recurring").
     */
    public function makeRecurring(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsExpense::query();
        $this->scopeCompany($query, $user);

        $expense = $query->find($id);
        if (!$expense) {
            return $this->error('Expense not found', 404);
        }

        $aliases = [
            'profileName' => 'profile_name',
            'repeatEvery' => 'repeat_every',
            'startDate' => 'start_date',
            'endDate' => 'end_date',
            'neverExpires' => 'never_expires',
        ];
        foreach ($aliases as $camel => $snake) {
            if ($request->has($camel) && !$request->has($snake)) {
                $request->merge([$snake => $request->input($camel)]);
            }
        }

        $validated = $request->validate([
            'profile_name' => 'nullable|string|max:255',
            'repeat_every' => ['nullable', Rule::in(['Day', 'Week', 'Month', 'Year'])],
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'never_expires' => 'nullable|boolean',
            'status' => ['nullable', Rule::in(['Active', 'Stopped', 'Draft'])],
        ]);

        $repeatEvery = $validated['repeat_every'] ?? 'Month';
        $startDate = $validated['start_date']
            ?? ($expense->expense_date ? $expense->expense_date->format('Y-m-d') : Carbon::today()->toDateString());
        $neverExpires = array_key_exists('never_expires', $validated)
            ? (bool) $validated['never_expires']
            : empty($validated['end_date']);

        $nextDate = match ($repeatEvery) {
            'Day' => Carbon::parse($startDate)->addDay()->toDateString(),
            'Week' => Carbon::parse($startDate)->addWeek()->toDateString(),
            'Year' => Carbon::parse($startDate)->addYear()->toDateString(),
            default => Carbon::parse($startDate)->addMonth()->toDateString(),
        };

        $result = DB::transaction(function () use ($expense, $validated, $repeatEvery, $startDate, $neverExpires, $nextDate, $user) {
            $profile = AccountsRecurringExpense::create([
                'company_id' => $expense->company_id,
                'vendor_id' => $expense->vendor_id,
                'vendor_name' => $expense->vendor_name,
                'customer_id' => $expense->customer_id,
                'customer_name' => $expense->customer_name,
                'profile_name' => $validated['profile_name'] ?? "{$expense->expense_account} - Recurring",
                'repeat_every' => $repeatEvery,
                'start_date' => $startDate,
                'end_date' => $neverExpires ? null : ($validated['end_date'] ?? null),
                'never_expires' => $neverExpires,
                'next_expense_date' => $nextDate,
                'expense_account' => $expense->expense_account,
                'paid_through' => $expense->paid_through,
                'amount' => $expense->amount,
                'currency' => $expense->currency,
                'is_billable' => $expense->is_billable,
                'status' => $validated['status'] ?? 'Active',
                'notes' => $expense->notes,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            $expense->update([
                'recurring_expense_id' => $profile->id,
                'updated_by' => $user?->id,
            ]);

            return [
                'recurring_expense' => $profile->load(['vendor', 'customer']),
                'expense' => $expense->fresh(),
            ];
        });

        return $this->success($result, 'Expense converted to recurring profile successfully', 201);
    }

    /* ── Private Helpers ────────────────────────────────────────────────────── */

    private function buildFilteredQuery(Request $request)
    {
        $user = auth('api')->user();
        $query = AccountsExpense::with(['items', 'attachments', 'documents', 'vendor:id,name,company_name,email', 'customer:id,display_name,email']);
        $this->scopeCompany($query, $user);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('expense_account', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('invoice_number', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        if ($billable = $request->input('billable')) {
            if (strtolower($billable) === 'billable') {
                $query->where('is_billable', true);
            } elseif (strtolower($billable) === 'non-billable') {
                $query->where('is_billable', false);
            }
        }

        if ($status = $request->input('status')) {
            if (strtolower($status) !== 'all') {
                $query->where('status', $status);
            }
        }

        if ($vendorId = $request->input('vendor_id')) {
            $query->where('vendor_id', $vendorId);
        }

        if ($type = $request->input('expense_type')) {
            if (strtolower($type) !== 'all') {
                $query->where('expense_type', $type);
            }
        }

        match ($request->input('sort_by', 'date_desc')) {
            'date_asc' => $query->orderBy('expense_date', 'asc')->orderBy('id', 'asc'),
            'amount_desc' => $query->orderBy('amount', 'desc'),
            'amount_asc' => $query->orderBy('amount', 'asc'),
            default => $query->orderBy('expense_date', 'desc')->orderBy('id', 'desc'),
        };

        return $query;
    }

    private function prepareExportRows($expenses): array
    {
        $rows = [];
        foreach ($expenses as $e) {
            $rows[] = [
                $e->expense_date ? $e->expense_date->format('Y-m-d') : '',
                $e->expense_account,
                $e->vendor_name ?? '',
                $e->paid_through ?? '',
                $e->customer_name ?? '',
                $e->is_billable ? 'Yes' : 'No',
                $e->invoice_number ?? '',
                $e->project ?? '',
                ucfirst($e->expense_type ?? 'standard'),
                $e->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                number_format((float) $e->amount, 2, '.', ''),
                $e->status ?? 'Paid',
                $e->notes ?? '',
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

    private function normalizeRequestInputs(Request $request): void
    {
        $aliases = [
            'expenseType' => 'expense_type',
            'expenseDate' => 'expense_date',
            'date' => 'expense_date',
            'expenseAccount' => 'expense_account',
            'paidThrough' => 'paid_through',
            'vendorId' => 'vendor_id',
            'vendorName' => 'vendor_name',
            'vendor' => 'vendor_name',
            'customerId' => 'customer_id',
            'customerName' => 'customer_name',
            'employeeId' => 'employee_id',
            'employeeName' => 'employee_name',
            'employee' => 'employee_name',
            'invoiceNumber' => 'invoice_number',
            'isBillable' => 'is_billable',
            'billable' => 'is_billable',
            'calculateMileageUsing' => 'mileage_calculation_method',
            'ratePerKm' => 'rate_per_km',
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

    private function resolveVendor(array $validated, ?int $companyId, ?AccountsExpense $existing = null): array
    {
        $vendorId = array_key_exists('vendor_id', $validated) ? $validated['vendor_id'] : $existing?->vendor_id;
        $vendorName = array_key_exists('vendor_name', $validated) ? $validated['vendor_name'] : $existing?->vendor_name;

        if ($vendorId) {
            $vendor = AccountsVendor::find($vendorId);
            if ($vendor) {
                $vendorName = $vendor->name ?: ($vendor->company_name ?? $vendorName);
            }
        } elseif (!empty($vendorName)) {
            $vendor = AccountsVendor::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where(fn ($q) => $q->where('name', $vendorName)->orWhere('company_name', $vendorName))
                ->first();

            if ($vendor) {
                $vendorId = $vendor->id;
            }
        }

        return [
            'vendor_id' => $vendorId,
            'vendor_name' => $vendorName,
        ];
    }

    private function resolveCustomer(array $validated, ?int $companyId, ?AccountsExpense $existing = null): array
    {
        $customerId = array_key_exists('customer_id', $validated) ? $validated['customer_id'] : $existing?->customer_id;
        $customerName = array_key_exists('customer_name', $validated) ? $validated['customer_name'] : $existing?->customer_name;

        if ($customerId) {
            $customer = AccountsCustomer::find($customerId);
            if ($customer) {
                $customerName = $customer->display_name;
            }
        } elseif (!empty($customerName)) {
            $customer = AccountsCustomer::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where('display_name', $customerName)
                ->first();

            if ($customer) {
                $customerId = $customer->id;
            }
        }

        return [
            'customer_id' => $customerId,
            'customer_name' => $customerName,
        ];
    }

    private function syncLineItems(AccountsExpense $expense, array $items): void
    {
        $expense->items()->delete();
        $prepared = [];
        foreach ($items as $index => $item) {
            $prepared[] = [
                'expense_account' => $item['expense_account'],
                'description' => $item['description'] ?? null,
                'amount' => round((float) ($item['amount'] ?? 0), 2),
                'sort_order' => $index,
            ];
        }
        if (!empty($prepared)) {
            $expense->items()->createMany($prepared);
        }
    }

    private function storeAttachments(Request $request, AccountsExpense $expense, ?int $userId): void
    {
        $files = [];
        if ($request->hasFile('attachments')) {
            $files = array_merge($files, $request->file('attachments'));
        }
        if ($request->hasFile('receipts')) {
            $files = array_merge($files, $request->file('receipts'));
        }

        foreach ($files as $file) {
            $path = $file->store("accounts/expenses/{$expense->id}", 'public');
            $expense->attachments()->create([
                'file_name' => $file->getClientOriginalName(),
                'file_path' => $path,
                'mime_type' => $file->getClientMimeType(),
                'file_size' => $file->getSize(),
                'uploaded_by' => $userId,
            ]);
        }
    }
}

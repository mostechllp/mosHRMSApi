<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsRecurringInvoiceExport;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsRecurringInvoiceImport;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsItem;
use App\Models\AccountsRecurringInvoice;
use App\Models\AccountsTransactionNumberSetting;
use App\Models\Employee;
use App\Services\Accounts\Reports\RetentionReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class RecurringInvoiceApiController extends ApiController
{
    private const VALID_STATUSES = [
        'Active',
        'Stopped',
        'Expired',
        'Draft',
    ];

    private const REPEAT_OPTIONS = [
        'Week',
        'Month',
        'Year',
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
     * List recurring invoice profiles with search, status filter, sorting, and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);
        $perPage = max(1, (int) $request->input('per_page', 15));
        return $this->success($query->paginate($perPage));
    }

    /**
     * Unified Export for Recurring Invoices (supports format=xlsx, csv, pdf).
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
     * Export Recurring Invoices to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $profiles = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($profiles);
        $filename = 'accounts_recurring_invoices_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsRecurringInvoiceExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsRecurringInvoiceExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Recurring Invoices to PDF.
     */
    public function exportPdf(Request $request)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $profiles = $this->buildFilteredQuery($request)->get();
        $export = new AccountsRecurringInvoiceExport($this->prepareExportRows($profiles));

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data' => $export->array(),
            'headings' => $export->headings(),
            'title' => 'Accounts Recurring Invoices Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download('accounts_recurring_invoices_' . now()->format('YmdHis') . '.pdf');
    }

    /**
     * Import Recurring Invoices from an Excel or CSV file.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsRecurringInvoiceImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count' => $importer->getSkippedCount(),
                'errors' => $importer->getErrors(),
            ], 'Recurring invoices imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import recurring invoices: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Dropdown options for the Create/Edit Recurring Invoice screen.
     */
    public function formOptions(): JsonResponse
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

        return $this->success([
            'customers' => $customers,
            'items' => $items,
            'salespersons' => $salespersons,
            'repeat_every' => self::REPEAT_OPTIONS,
            'currencies' => self::CURRENCIES,
            'payment_terms' => self::PAYMENT_TERMS,
            'accounts_receivable' => ['Accounts Receivable'],
            'statuses' => self::VALID_STATUSES,
        ]);
    }

    /**
     * Create a new recurring invoice profile.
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
            'profile_name' => 'required|string|max:255',
            'order_number' => 'nullable|string|max:100',
            'subject' => 'nullable|string',
            'repeat_every' => ['required', Rule::in(self::REPEAT_OPTIONS)],
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'never_expires' => 'nullable|boolean',
            'payment_terms' => 'nullable|string|max:100',
            'accounts_receivable' => 'nullable|string|max:150',
            'salesperson_id' => 'nullable|exists:employees,id',
            'salesperson' => 'nullable|string|max:255',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'currency' => 'nullable|string|max:20',
            'discount' => 'nullable|numeric|min:0',
            'discount_type' => ['nullable', Rule::in(['percentage', 'amount'])],
            'adjustment' => 'nullable|numeric',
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
        ]);

        $profile = DB::transaction(function () use ($validated, $user, $companyId) {
            $customerData = $this->resolveCustomer($validated, $companyId);
            $totals = $this->calculateTotals(
                $validated['items'],
                (float) ($validated['discount'] ?? 0),
                $validated['discount_type'] ?? 'percentage',
                (float) ($validated['adjustment'] ?? 0)
            );

            $neverExpires = (bool) ($validated['never_expires'] ?? true);
            $primaryCurrency = $validated['currency'] ?? ($validated['items'][0]['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId));

            $profile = AccountsRecurringInvoice::create([
                'company_id' => $companyId,
                'customer_id' => $customerData['customer_id'],
                'customer_name' => $customerData['customer_name'],
                'customer_email' => $customerData['customer_email'],
                'profile_name' => $validated['profile_name'],
                'order_number' => $validated['order_number'] ?? null,
                'subject' => $validated['subject'] ?? null,
                'repeat_every' => $validated['repeat_every'],
                'start_date' => $validated['start_date'],
                'end_date' => $neverExpires ? null : ($validated['end_date'] ?? null),
                'never_expires' => $neverExpires,
                'next_invoice_date' => $validated['start_date'],
                'payment_terms' => $validated['payment_terms'] ?? 'Due on Receipt',
                'accounts_receivable' => $validated['accounts_receivable'] ?? 'Accounts Receivable',
                'salesperson_id' => $validated['salesperson_id'] ?? null,
                'salesperson' => $validated['salesperson'] ?? null,
                'status' => $validated['status'] ?? 'Active',
                'currency' => $primaryCurrency,
                'subtotal' => $totals['subtotal'],
                'discount' => (float) ($validated['discount'] ?? 0),
                'discount_type' => $validated['discount_type'] ?? 'percentage',
                'discount_amount' => $totals['discount_amount'],
                'tax_total' => $totals['tax_total'],
                'adjustment' => (float) ($validated['adjustment'] ?? 0),
                'total' => $totals['total'],
                'notes' => $validated['notes'] ?? null,
                'terms' => $validated['terms'] ?? null,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            $profile->items()->createMany($totals['items']);

            return $profile->load(['items', 'customer', 'childInvoices']);
        });

        return $this->success($profile, 'Recurring invoice profile created successfully', 201);
    }

    /**
     * Show a single recurring invoice profile with items, customer, and child invoices.
     */
    public function show($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringInvoice::with([
            'items',
            'customer',
            'childInvoices',
            'creator:id,username,email',
            'updater:id,username,email',
        ]);
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring invoice profile not found', 404);
        }

        return $this->success($profile);
    }

    /**
     * Update an existing recurring invoice profile and its line items.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringInvoice::query();
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring invoice profile not found', 404);
        }

        $this->normalizeRequestInputs($request);
        $companyId = $profile->company_id;

        $validated = $request->validate([
            'customer_id' => 'nullable|exists:accounts_customers,id',
            'customer_name' => 'nullable|string|max:255',
            'customer_email' => 'nullable|email|max:255',
            'profile_name' => 'nullable|string|max:255',
            'order_number' => 'nullable|string|max:100',
            'subject' => 'nullable|string',
            'repeat_every' => ['nullable', Rule::in(self::REPEAT_OPTIONS)],
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'never_expires' => 'nullable|boolean',
            'payment_terms' => 'nullable|string|max:100',
            'accounts_receivable' => 'nullable|string|max:150',
            'salesperson_id' => 'nullable|exists:employees,id',
            'salesperson' => 'nullable|string|max:255',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'currency' => 'nullable|string|max:20',
            'discount' => 'nullable|numeric|min:0',
            'discount_type' => ['nullable', Rule::in(['percentage', 'amount'])],
            'adjustment' => 'nullable|numeric',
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
        ]);

        $updated = DB::transaction(function () use ($validated, $profile, $user, $companyId) {
            $customerData = $this->resolveCustomer($validated, $companyId, $profile);

            $itemsInput = $validated['items'] ?? $profile->items()->get()->map(fn ($i) => [
                'item_id' => $i->item_id,
                'name' => $i->name,
                'description' => $i->description,
                'qty' => (float) $i->qty,
                'rate' => (float) $i->rate,
                'currency' => $i->currency,
                'tax' => (float) $i->tax,
            ])->toArray();

            $discount = array_key_exists('discount', $validated) ? (float) $validated['discount'] : (float) $profile->discount;
            $discountType = $validated['discount_type'] ?? $profile->discount_type;
            $adjustment = array_key_exists('adjustment', $validated) ? (float) $validated['adjustment'] : (float) $profile->adjustment;

            $totals = $this->calculateTotals($itemsInput, $discount, $discountType, $adjustment);

            $neverExpires = array_key_exists('never_expires', $validated)
                ? (bool) $validated['never_expires']
                : (bool) $profile->never_expires;

            $endDate = $neverExpires
                ? null
                : (array_key_exists('end_date', $validated) ? $validated['end_date'] : $profile->end_date);

            $profile->update([
                'customer_id' => $customerData['customer_id'],
                'customer_name' => $customerData['customer_name'],
                'customer_email' => $customerData['customer_email'],
                'profile_name' => $validated['profile_name'] ?? $profile->profile_name,
                'order_number' => array_key_exists('order_number', $validated) ? $validated['order_number'] : $profile->order_number,
                'subject' => array_key_exists('subject', $validated) ? $validated['subject'] : $profile->subject,
                'repeat_every' => $validated['repeat_every'] ?? $profile->repeat_every,
                'start_date' => $validated['start_date'] ?? $profile->start_date,
                'end_date' => $endDate,
                'never_expires' => $neverExpires,
                'payment_terms' => $validated['payment_terms'] ?? $profile->payment_terms,
                'accounts_receivable' => $validated['accounts_receivable'] ?? $profile->accounts_receivable,
                'salesperson_id' => array_key_exists('salesperson_id', $validated) ? $validated['salesperson_id'] : $profile->salesperson_id,
                'salesperson' => array_key_exists('salesperson', $validated) ? $validated['salesperson'] : $profile->salesperson,
                'status' => $validated['status'] ?? $profile->status,
                'currency' => $validated['currency'] ?? ($itemsInput[0]['currency'] ?? $profile->currency),
                'subtotal' => $totals['subtotal'],
                'discount' => $discount,
                'discount_type' => $discountType,
                'discount_amount' => $totals['discount_amount'],
                'tax_total' => $totals['tax_total'],
                'adjustment' => $adjustment,
                'total' => $totals['total'],
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $profile->notes,
                'terms' => array_key_exists('terms', $validated) ? $validated['terms'] : $profile->terms,
                'updated_by' => $user?->id,
            ]);

            if (array_key_exists('items', $validated)) {
                $profile->items()->delete();
                $profile->items()->createMany($totals['items']);
            }

            return $profile->fresh(['items', 'customer', 'childInvoices']);
        });

        return $this->success($updated, 'Recurring invoice profile updated successfully');
    }

    /**
     * Soft-delete a recurring invoice profile.
     */
    public function destroy($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringInvoice::query();
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring invoice profile not found', 404);
        }

        $profile->delete();
        return $this->success(null, 'Recurring invoice profile deleted successfully');
    }

    /**
     * Update recurring profile status (Active, Stopped, Expired, Draft).
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringInvoice::query();
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring invoice profile not found', 404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(self::VALID_STATUSES)],
        ]);

        $profile->update([
            'status' => $validated['status'],
            'updated_by' => $user?->id,
        ]);

        return $this->success($profile->fresh(), 'Recurring invoice status updated successfully');
    }

    /**
     * Generate a Draft child invoice from this recurring profile and advance next_invoice_date.
     */
    public function generateInvoice($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringInvoice::with('items');
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring invoice profile not found', 404);
        }

        if ($profile->status !== 'Active') {
            return $this->error('Only Active recurring profiles can generate invoices.', 422);
        }

        try {
            $invoice = DB::transaction(function () use ($profile, $user) {
            $companyId = $profile->company_id;
            $numberSetting = AccountsTransactionNumberSetting::forModule($companyId, 'invoice', 'INV-');
            $invoiceNumber = $numberSetting->formatNextNumber();

            $invoiceDate = $profile->next_invoice_date
                ? Carbon::parse($profile->next_invoice_date)
                : Carbon::today();

            $dueDate = $this->calculateDueDate($invoiceDate, (string) $profile->payment_terms);

            $invoice = AccountsInvoice::create([
                'company_id' => $companyId,
                'customer_id' => $profile->customer_id,
                'recurring_invoice_id' => $profile->id,
                'customer_name' => $profile->customer_name,
                'customer_email' => $profile->customer_email,
                'invoice_number' => $invoiceNumber,
                'order_number' => $profile->order_number,
                'subject' => $profile->subject,
                'invoice_date' => $invoiceDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'payment_terms' => $profile->payment_terms,
                'accounts_receivable' => $profile->accounts_receivable,
                'salesperson_id' => $profile->salesperson_id,
                'salesperson' => $profile->salesperson,
                'status' => 'Draft',
                'currency' => $profile->currency,
                'subtotal' => $profile->subtotal,
                'discount' => $profile->discount,
                'discount_type' => $profile->discount_type,
                'discount_amount' => $profile->discount_amount,
                'tax_total' => $profile->tax_total,
                'adjustment' => $profile->adjustment,
                'total' => $profile->total,
                'amount_paid' => 0,
                'balance_due' => $profile->total,
                'notes' => $profile->notes,
                'terms' => $profile->terms,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            $itemsPayload = $profile->items()->get()->map(fn ($i) => [
                'item_id' => $i->item_id,
                'name' => $i->name,
                'description' => $i->description,
                'qty' => $i->qty,
                'rate' => $i->rate,
                'currency' => $i->currency,
                'tax' => $i->tax,
                'tax_amount' => $i->tax_amount,
                'amount' => $i->amount,
                'sort_order' => $i->sort_order,
            ])->toArray();

            $invoice->items()->createMany($itemsPayload);
            $numberSetting->incrementNextNumber();

            $nextDate = $this->advanceDate($invoiceDate, $profile->repeat_every);
            $newStatus = $profile->status;
            if (!$profile->never_expires && $profile->end_date && $nextDate->gt(Carbon::parse($profile->end_date))) {
                $newStatus = 'Expired';
            }

            $profile->update([
                'next_invoice_date' => $nextDate->toDateString(),
                'last_generated_at' => now(),
                'status' => $newStatus,
                'updated_by' => $user?->id,
            ]);

            return $invoice->load(['items', 'customer']);
        });
        } catch (\Throwable $e) {
            app(RetentionReportService::class)->recordFailure(
                $profile->loadMissing('customer'),
                $e->getMessage() ?: 'Failed to generate recurring invoice',
                'GENERATION_FAILED'
            );

            return $this->error('Failed to generate child invoice: ' . $e->getMessage(), 422);
        }

        return $this->success($invoice, 'Child invoice generated successfully', 201);
    }

    /* ── Private Helpers ────────────────────────────────────────────────────── */

    private function buildFilteredQuery(Request $request)
    {
        $user = auth('api')->user();
        $query = AccountsRecurringInvoice::with([
            'items',
            'customer:id,display_name,email',
            'childInvoices:id,recurring_invoice_id,invoice_number,invoice_date,total,status',
        ]);
        $this->scopeCompany($query, $user);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('profile_name', 'like', "%{$search}%")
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
            'date_asc' => $query->orderBy('start_date', 'asc')->orderBy('id', 'asc'),
            'name_asc' => $query->orderBy('profile_name', 'asc'),
            'name_desc' => $query->orderBy('profile_name', 'desc'),
            default => $query->orderBy('start_date', 'desc')->orderBy('id', 'desc'),
        };

        return $query;
    }

    private function prepareExportRows($profiles): array
    {
        $rows = [];
        foreach ($profiles as $profile) {
            $rows[] = [
                $profile->profile_name,
                $profile->customer_name,
                $profile->customer_email ?? '',
                $profile->order_number ?? '',
                $profile->repeat_every ?? 'Month',
                $profile->start_date ? $profile->start_date->format('Y-m-d') : '',
                $profile->end_date ? $profile->end_date->format('Y-m-d') : '',
                $profile->never_expires ? 'Yes' : 'No',
                $profile->next_invoice_date ? $profile->next_invoice_date->format('Y-m-d') : '',
                $profile->payment_terms ?? '',
                $profile->salesperson ?? '',
                $profile->status ?? 'Active',
                $profile->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                number_format((float) $profile->subtotal, 2, '.', ''),
                number_format((float) $profile->discount_amount, 2, '.', ''),
                number_format((float) $profile->tax_total, 2, '.', ''),
                number_format((float) $profile->adjustment, 2, '.', ''),
                number_format((float) $profile->total, 2, '.', ''),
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
            'customerId' => 'customer_id',
            'customerName' => 'customer_name',
            'customerEmail' => 'customer_email',
            'profileName' => 'profile_name',
            'orderNumber' => 'order_number',
            'repeatEvery' => 'repeat_every',
            'startDate' => 'start_date',
            'endDate' => 'end_date',
            'neverExpires' => 'never_expires',
            'paymentTerms' => 'payment_terms',
            'accountsReceivable' => 'accounts_receivable',
            'salespersonId' => 'salesperson_id',
            'discountType' => 'discount_type',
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

    private function resolveCustomer(array $validated, ?int $companyId, ?AccountsRecurringInvoice $existing = null): array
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
        float $adjustment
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

        return [
            'items' => $preparedItems,
            'subtotal' => round($subtotal, 2),
            'discount_amount' => $discountAmount,
            'tax_total' => round($taxTotal, 2),
            'total' => $total,
        ];
    }

    private function advanceDate(Carbon $date, string $repeatEvery): Carbon
    {
        return match ($repeatEvery) {
            'Week' => $date->copy()->addWeek(),
            'Year' => $date->copy()->addYear(),
            default => $date->copy()->addMonth(),
        };
    }

    private function calculateDueDate(Carbon $invoiceDate, string $paymentTerms): Carbon
    {
        return match ($paymentTerms) {
            'Net 15' => $invoiceDate->copy()->addDays(15),
            'Net 30' => $invoiceDate->copy()->addDays(30),
            'Net 45' => $invoiceDate->copy()->addDays(45),
            'Net 60' => $invoiceDate->copy()->addDays(60),
            default => $invoiceDate->copy(),
        };
    }
}

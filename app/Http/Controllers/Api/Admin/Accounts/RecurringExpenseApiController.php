<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsRecurringExpenseExport;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsRecurringExpenseImport;
use App\Models\AccountsCustomer;
use App\Models\AccountsExpense;
use App\Models\AccountsRecurringExpense;
use App\Models\AccountsVendor;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class RecurringExpenseApiController extends ApiController
{
    private const VALID_STATUSES = [
        'Active',
        'Stopped',
        'Draft',
    ];

    private const REPEAT_OPTIONS = [
        'Day',
        'Week',
        'Month',
        'Year',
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
     * List recurring expense profiles with search, status filter, sorting, and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);
        $perPage = max(1, (int) $request->input('per_page', 15));

        return $this->success($query->paginate($perPage));
    }

    /**
     * Unified Export for Recurring Expenses (supports format=xlsx, csv, pdf).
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
     * Export Recurring Expenses to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $profiles = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($profiles);
        $filename = 'accounts_recurring_expenses_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsRecurringExpenseExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsRecurringExpenseExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Recurring Expenses to PDF.
     */
    public function exportPdf(Request $request)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $profiles = $this->buildFilteredQuery($request)->get();
        $export = new AccountsRecurringExpenseExport($this->prepareExportRows($profiles));

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data' => $export->array(),
            'headings' => $export->headings(),
            'title' => 'Accounts Recurring Expenses Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download('accounts_recurring_expenses_' . now()->format('YmdHis') . '.pdf');
    }

    /**
     * Download a sample import template for Recurring Expenses (CSV or XLSX).
     */
    public function downloadTemplate(Request $request)
    {
        $sampleRows = [
            [
                'Monthly Office Rent',
                'Rent Expense',
                'Bank Account',
                'Month',
                now()->format('Y-m-d'),
                '',
                'Yes',
                now()->addMonth()->format('Y-m-d'),
                'Property Management LLC',
                '',
                'No',
                \App\Models\RegionalSetting::getDefaultCurrency(),
                '15000.00',
                'Active',
                'Office rent for the month.',
            ],
        ];

        $format = strtolower((string) $request->input('format', 'csv'));
        if ($format === 'xlsx') {
            return Excel::download(new AccountsRecurringExpenseExport($sampleRows), 'recurring_expenses_import_template.xlsx', \Maatwebsite\Excel\Excel::XLSX);
        }

        return Excel::download(new AccountsRecurringExpenseExport($sampleRows), 'recurring_expenses_import_template.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    /**
     * Import Recurring Expenses from an Excel or CSV file.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsRecurringExpenseImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count' => $importer->getSkippedCount(),
                'errors' => $importer->getErrors(),
            ], 'Recurring expenses imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import recurring expenses: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Dropdown options for the Create/Edit Recurring Expense screen.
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

        return $this->success([
            'expense_accounts' => self::EXPENSE_ACCOUNTS,
            'paid_through_accounts' => self::PAID_THROUGH_ACCOUNTS,
            'vendors' => $vendors,
            'customers' => $customers,
            'repeat_every' => self::REPEAT_OPTIONS,
            'currencies' => self::CURRENCIES,
            'statuses' => self::VALID_STATUSES,
        ]);
    }

    /**
     * Create a new recurring expense profile.
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $request->validate([
            'profile_name' => 'required|string|max:255',
            'repeat_every' => ['required', Rule::in(self::REPEAT_OPTIONS)],
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'never_expires' => 'nullable|boolean',
            'next_expense_date' => 'nullable|date',
            'expense_account' => 'required|string|max:150',
            'paid_through' => 'nullable|string|max:150',
            'amount' => 'required|numeric|min:0',
            'currency' => 'nullable|string|max:20',
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'vendor_name' => 'nullable|string|max:255',
            'customer_id' => 'nullable|exists:accounts_customers,id',
            'customer_name' => 'nullable|string|max:255',
            'is_billable' => 'nullable|boolean',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'notes' => 'nullable|string',
        ]);

        $profile = DB::transaction(function () use ($validated, $user, $companyId) {
            $vendorData = $this->resolveVendor($validated, $companyId);
            $customerData = $this->resolveCustomer($validated, $companyId);

            $neverExpires = array_key_exists('never_expires', $validated)
                ? (bool) $validated['never_expires']
                : empty($validated['end_date']);

            $nextDate = $validated['next_expense_date']
                ?? $this->computeNextDate($validated['start_date'], $validated['repeat_every']);

            $isBillable = array_key_exists('is_billable', $validated)
                ? (bool) $validated['is_billable']
                : !empty($customerData['customer_name']);

            return AccountsRecurringExpense::create([
                'company_id' => $companyId,
                'vendor_id' => $vendorData['vendor_id'],
                'vendor_name' => $vendorData['vendor_name'],
                'customer_id' => $customerData['customer_id'],
                'customer_name' => $customerData['customer_name'],
                'profile_name' => $validated['profile_name'],
                'repeat_every' => $validated['repeat_every'],
                'start_date' => $validated['start_date'],
                'end_date' => $neverExpires ? null : ($validated['end_date'] ?? null),
                'never_expires' => $neverExpires,
                'next_expense_date' => $nextDate,
                'expense_account' => $validated['expense_account'],
                'paid_through' => $validated['paid_through'] ?? 'Bank Account',
                'amount' => round((float) $validated['amount'], 2),
                'currency' => $validated['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'is_billable' => $isBillable,
                'status' => $validated['status'] ?? 'Active',
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);
        });

        return $this->success($profile->load(['vendor', 'customer']), 'Recurring expense profile created successfully', 201);
    }

    /**
     * Show a single recurring expense profile with vendor, customer, and generated expenses.
     */
    public function show($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringExpense::with(['vendor', 'customer', 'childExpenses', 'creator:id,username,email', 'updater:id,username,email']);
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring expense profile not found', 404);
        }

        return $this->success($profile);
    }

    /**
     * Update an existing recurring expense profile.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringExpense::query();
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring expense profile not found', 404);
        }

        $this->normalizeRequestInputs($request);
        $companyId = $profile->company_id;

        $validated = $request->validate([
            'profile_name' => 'nullable|string|max:255',
            'repeat_every' => ['nullable', Rule::in(self::REPEAT_OPTIONS)],
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'never_expires' => 'nullable|boolean',
            'next_expense_date' => 'nullable|date',
            'expense_account' => 'nullable|string|max:150',
            'paid_through' => 'nullable|string|max:150',
            'amount' => 'nullable|numeric|min:0',
            'currency' => 'nullable|string|max:20',
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'vendor_name' => 'nullable|string|max:255',
            'customer_id' => 'nullable|exists:accounts_customers,id',
            'customer_name' => 'nullable|string|max:255',
            'is_billable' => 'nullable|boolean',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'notes' => 'nullable|string',
        ]);

        $vendorData = $this->resolveVendor($validated, $companyId, $profile);
        $customerData = $this->resolveCustomer($validated, $companyId, $profile);

        $neverExpires = array_key_exists('never_expires', $validated)
            ? (bool) $validated['never_expires']
            : $profile->never_expires;

        $isBillable = array_key_exists('is_billable', $validated)
            ? (bool) $validated['is_billable']
            : (!empty($customerData['customer_name']) ? true : $profile->is_billable);

        $profile->update([
            'vendor_id' => $vendorData['vendor_id'],
            'vendor_name' => $vendorData['vendor_name'],
            'customer_id' => $customerData['customer_id'],
            'customer_name' => $customerData['customer_name'],
            'profile_name' => $validated['profile_name'] ?? $profile->profile_name,
            'repeat_every' => $validated['repeat_every'] ?? $profile->repeat_every,
            'start_date' => $validated['start_date'] ?? $profile->start_date,
            'end_date' => $neverExpires ? null : (array_key_exists('end_date', $validated) ? $validated['end_date'] : $profile->end_date),
            'never_expires' => $neverExpires,
            'next_expense_date' => array_key_exists('next_expense_date', $validated) ? $validated['next_expense_date'] : $profile->next_expense_date,
            'expense_account' => $validated['expense_account'] ?? $profile->expense_account,
            'paid_through' => $validated['paid_through'] ?? $profile->paid_through,
            'amount' => array_key_exists('amount', $validated) ? round((float) $validated['amount'], 2) : $profile->amount,
            'currency' => $validated['currency'] ?? $profile->currency,
            'is_billable' => $isBillable,
            'status' => $validated['status'] ?? $profile->status,
            'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $profile->notes,
            'updated_by' => $user?->id,
        ]);

        return $this->success($profile->fresh(['vendor', 'customer', 'childExpenses']), 'Recurring expense profile updated successfully');
    }

    /**
     * Soft-delete a recurring expense profile.
     */
    public function destroy($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringExpense::query();
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring expense profile not found', 404);
        }

        $profile->delete();
        return $this->success(null, 'Recurring expense profile deleted successfully');
    }

    /**
     * Update only the recurring expense status (Active / Stopped / Draft).
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringExpense::query();
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring expense profile not found', 404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(self::VALID_STATUSES)],
        ]);

        $profile->update([
            'status' => $validated['status'],
            'updated_by' => $user?->id,
        ]);

        return $this->success($profile->fresh(), 'Recurring expense status updated successfully');
    }

    /**
     * Generate a concrete AccountsExpense from this recurring profile and advance next_expense_date.
     */
    public function generateExpense($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringExpense::query();
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring expense profile not found', 404);
        }

        $expense = DB::transaction(function () use ($profile, $user) {
            $expenseDate = $profile->next_expense_date
                ? $profile->next_expense_date->format('Y-m-d')
                : Carbon::today()->toDateString();

            $expense = AccountsExpense::create([
                'company_id' => $profile->company_id,
                'vendor_id' => $profile->vendor_id,
                'recurring_expense_id' => $profile->id,
                'vendor_name' => $profile->vendor_name,
                'customer_id' => $profile->customer_id,
                'customer_name' => $profile->customer_name,
                'expense_type' => 'standard',
                'expense_date' => $expenseDate,
                'expense_account' => $profile->expense_account,
                'paid_through' => $profile->paid_through,
                'amount' => $profile->amount,
                'currency' => $profile->currency,
                'is_billable' => $profile->is_billable,
                'status' => 'Paid',
                'notes' => $profile->notes,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            $nextDate = $this->computeNextDate($expenseDate, $profile->repeat_every);
            $newStatus = $profile->status;
            if (!$profile->never_expires && $profile->end_date && Carbon::parse($nextDate)->gt($profile->end_date)) {
                $newStatus = 'Stopped';
            }

            $profile->update([
                'next_expense_date' => $nextDate,
                'last_generated_at' => now(),
                'status' => $newStatus,
                'updated_by' => $user?->id,
            ]);

            return $expense;
        });

        return $this->success([
            'expense' => $expense,
            'recurring_expense' => $profile->fresh(['vendor', 'customer', 'childExpenses']),
        ], 'Expense generated from recurring profile successfully', 201);
    }

    /* ── Private Helpers ────────────────────────────────────────────────────── */

    private function buildFilteredQuery(Request $request)
    {
        $user = auth('api')->user();
        $query = AccountsRecurringExpense::with(['vendor:id,name,company_name,email', 'customer:id,display_name,email', 'childExpenses']);
        $this->scopeCompany($query, $user);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('profile_name', 'like', "%{$search}%")
                    ->orWhere('expense_account', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%");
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

        match ($request->input('sort_by', 'name_asc')) {
            'name_desc' => $query->orderBy('profile_name', 'desc'),
            'date_asc' => $query->orderBy('next_expense_date', 'asc')->orderBy('id', 'asc'),
            'date_desc' => $query->orderBy('next_expense_date', 'desc')->orderBy('id', 'desc'),
            'amount_desc' => $query->orderBy('amount', 'desc'),
            'amount_asc' => $query->orderBy('amount', 'asc'),
            default => $query->orderBy('profile_name', 'asc')->orderBy('id', 'asc'),
        };

        return $query;
    }

    private function prepareExportRows($profiles): array
    {
        $rows = [];
        foreach ($profiles as $p) {
            $rows[] = [
                $p->profile_name,
                $p->expense_account,
                $p->paid_through ?? '',
                $p->repeat_every,
                $p->start_date ? $p->start_date->format('Y-m-d') : '',
                $p->end_date ? $p->end_date->format('Y-m-d') : '',
                $p->never_expires ? 'Yes' : 'No',
                $p->next_expense_date ? $p->next_expense_date->format('Y-m-d') : '',
                $p->vendor_name ?? '',
                $p->customer_name ?? '',
                $p->is_billable ? 'Yes' : 'No',
                $p->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                number_format((float) $p->amount, 2, '.', ''),
                $p->status ?? 'Active',
                $p->notes ?? '',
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
            'profileName' => 'profile_name',
            'repeatEvery' => 'repeat_every',
            'startDate' => 'start_date',
            'startOn' => 'start_date',
            'endDate' => 'end_date',
            'endsOn' => 'end_date',
            'neverExpires' => 'never_expires',
            'nextExpenseDate' => 'next_expense_date',
            'expenseAccount' => 'expense_account',
            'paidThrough' => 'paid_through',
            'vendorId' => 'vendor_id',
            'vendorName' => 'vendor_name',
            'vendor' => 'vendor_name',
            'customerId' => 'customer_id',
            'customerName' => 'customer_name',
            'isBillable' => 'is_billable',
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

    private function resolveVendor(array $validated, ?int $companyId, ?AccountsRecurringExpense $existing = null): array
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

    private function resolveCustomer(array $validated, ?int $companyId, ?AccountsRecurringExpense $existing = null): array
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

    private function computeNextDate(string $fromDate, string $repeatEvery): string
    {
        $date = Carbon::parse($fromDate);
        return match ($repeatEvery) {
            'Day' => $date->addDay()->toDateString(),
            'Month' => $date->addMonth()->toDateString(),
            'Year' => $date->addYear()->toDateString(),
            default => $date->addWeek()->toDateString(),
        };
    }
}

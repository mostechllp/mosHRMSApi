<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsRecurringBillExport;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsRecurringBillImport;
use App\Models\AccountsBill;
use App\Models\AccountsItem;
use App\Models\AccountsRecurringBill;
use App\Models\AccountsTransactionNumberSetting;
use App\Models\AccountsVendor;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class RecurringBillApiController extends ApiController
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
        'Repairs',
        'Cost of Goods Sold',
        'Operating Expenses',
        'Utilities',
        'Rent',
        'Software & Subscriptions',
        'Other Expenses',
    ];

    /**
     * List recurring bill profiles with search, status filter, sorting, and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);
        $perPage = max(1, (int) $request->input('per_page', 15));

        return $this->success($query->paginate($perPage));
    }

    /**
     * Unified Export for Recurring Bills (supports format=xlsx, csv, pdf).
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
     * Export Recurring Bills to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $profiles = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($profiles);
        $filename = 'accounts_recurring_bills_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsRecurringBillExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsRecurringBillExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Recurring Bills to PDF.
     */
    public function exportPdf(Request $request)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $profiles = $this->buildFilteredQuery($request)->get();
        $export = new AccountsRecurringBillExport($this->prepareExportRows($profiles));

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data' => $export->array(),
            'headings' => $export->headings(),
            'title' => 'Accounts Recurring Bills Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download('accounts_recurring_bills_' . now()->format('YmdHis') . '.pdf');
    }

    /**
     * Import Recurring Bills from an Excel or CSV file.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsRecurringBillImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count' => $importer->getSkippedCount(),
                'errors' => $importer->getErrors(),
            ], 'Recurring bills imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import recurring bills: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Dropdown options for the Create/Edit Recurring Bill screen.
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

        return $this->success([
            'vendors' => $vendors,
            'items' => $items,
            'accounts' => self::EXPENSE_ACCOUNTS,
            'accounts_payable' => ['Accounts Payable'],
            'repeat_every' => self::REPEAT_OPTIONS,
            'currencies' => self::CURRENCIES,
            'payment_terms' => self::PAYMENT_TERMS,
            'statuses' => self::VALID_STATUSES,
        ]);
    }

    /**
     * Create a new recurring bill profile.
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $request->validate([
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'vendor_name' => 'required_without:vendor_id|string|max:255',
            'vendor_email' => 'nullable|email|max:255',
            'profile_name' => 'required|string|max:255',
            'repeat_every' => ['required', Rule::in(self::REPEAT_OPTIONS)],
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'never_expires' => 'nullable|boolean',
            'next_bill_date' => 'nullable|date',
            'accounts_payable' => 'nullable|string|max:150',
            'payment_terms' => 'nullable|string|max:100',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'currency' => 'nullable|string|max:20',
            'discount' => 'nullable|numeric|min:0',
            'discount_type' => ['nullable', Rule::in(['percentage', 'amount'])],
            'adjustment' => 'nullable|numeric',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'nullable|exists:accounts_items,id',
            'items.*.name' => 'required|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.account' => 'nullable|string|max:150',
            'items.*.qty' => 'required|numeric|min:0',
            'items.*.rate' => 'required|numeric|min:0',
            'items.*.currency' => 'nullable|string|max:20',
            'items.*.tax' => 'nullable|numeric|min:0|max:100',
        ]);

        $profile = DB::transaction(function () use ($validated, $user, $companyId) {
            $vendorData = $this->resolveVendor($validated, $companyId);
            $totals = $this->calculateTotals(
                $validated['items'],
                (float) ($validated['discount'] ?? 0),
                $validated['discount_type'] ?? 'percentage',
                (float) ($validated['adjustment'] ?? 0)
            );

            $neverExpires = array_key_exists('never_expires', $validated)
                ? (bool) $validated['never_expires']
                : empty($validated['end_date']);

            $nextBillDate = $validated['next_bill_date']
                ?? $this->computeNextDate($validated['start_date'], $validated['repeat_every']);

            $primaryCurrency = $validated['currency'] ?? ($validated['items'][0]['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId));

            $profile = AccountsRecurringBill::create([
                'company_id' => $companyId,
                'vendor_id' => $vendorData['vendor_id'],
                'vendor_name' => $vendorData['vendor_name'],
                'vendor_email' => $vendorData['vendor_email'],
                'profile_name' => $validated['profile_name'],
                'repeat_every' => $validated['repeat_every'],
                'start_date' => $validated['start_date'],
                'end_date' => $neverExpires ? null : ($validated['end_date'] ?? null),
                'never_expires' => $neverExpires,
                'next_bill_date' => $nextBillDate,
                'accounts_payable' => $validated['accounts_payable'] ?? 'Accounts Payable',
                'payment_terms' => $validated['payment_terms'] ?? 'Due on Receipt',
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
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            $this->syncLineItems($profile, $totals['items']);

            return $profile->load(['items', 'vendor']);
        });

        return $this->success($profile, 'Recurring bill profile created successfully', 201);
    }

    /**
     * Show a single recurring bill profile with items, vendor, and generated bills.
     */
    public function show($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringBill::with(['items', 'vendor', 'childBills', 'creator:id,username,email', 'updater:id,username,email']);
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring bill profile not found', 404);
        }

        return $this->success($profile);
    }

    /**
     * Update an existing recurring bill profile and its line items.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringBill::query();
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring bill profile not found', 404);
        }

        $this->normalizeRequestInputs($request);
        $companyId = $profile->company_id;

        $validated = $request->validate([
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'vendor_name' => 'nullable|string|max:255',
            'vendor_email' => 'nullable|email|max:255',
            'profile_name' => 'nullable|string|max:255',
            'repeat_every' => ['nullable', Rule::in(self::REPEAT_OPTIONS)],
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'never_expires' => 'nullable|boolean',
            'next_bill_date' => 'nullable|date',
            'accounts_payable' => 'nullable|string|max:150',
            'payment_terms' => 'nullable|string|max:100',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'currency' => 'nullable|string|max:20',
            'discount' => 'nullable|numeric|min:0',
            'discount_type' => ['nullable', Rule::in(['percentage', 'amount'])],
            'adjustment' => 'nullable|numeric',
            'notes' => 'nullable|string',
            'items' => 'nullable|array|min:1',
            'items.*.item_id' => 'nullable|exists:accounts_items,id',
            'items.*.name' => 'required_with:items|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.account' => 'nullable|string|max:150',
            'items.*.qty' => 'required_with:items|numeric|min:0',
            'items.*.rate' => 'required_with:items|numeric|min:0',
            'items.*.currency' => 'nullable|string|max:20',
            'items.*.tax' => 'nullable|numeric|min:0|max:100',
        ]);

        $updated = DB::transaction(function () use ($validated, $profile, $user, $companyId) {
            $vendorData = $this->resolveVendor($validated, $companyId, $profile);

            $itemsInput = $validated['items'] ?? $profile->items()->get()->map(fn ($i) => [
                'item_id' => $i->item_id,
                'name' => $i->name,
                'description' => $i->description,
                'account' => $i->account,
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
                : $profile->never_expires;

            $profile->update([
                'vendor_id' => $vendorData['vendor_id'],
                'vendor_name' => $vendorData['vendor_name'],
                'vendor_email' => $vendorData['vendor_email'],
                'profile_name' => $validated['profile_name'] ?? $profile->profile_name,
                'repeat_every' => $validated['repeat_every'] ?? $profile->repeat_every,
                'start_date' => $validated['start_date'] ?? $profile->start_date,
                'end_date' => $neverExpires ? null : (array_key_exists('end_date', $validated) ? $validated['end_date'] : $profile->end_date),
                'never_expires' => $neverExpires,
                'next_bill_date' => array_key_exists('next_bill_date', $validated) ? $validated['next_bill_date'] : $profile->next_bill_date,
                'accounts_payable' => $validated['accounts_payable'] ?? $profile->accounts_payable,
                'payment_terms' => $validated['payment_terms'] ?? $profile->payment_terms,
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
                'updated_by' => $user?->id,
            ]);

            if (array_key_exists('items', $validated)) {
                $this->syncLineItems($profile, $totals['items']);
            }

            return $profile->fresh(['items', 'vendor']);
        });

        return $this->success($updated, 'Recurring bill profile updated successfully');
    }

    /**
     * Soft-delete a recurring bill profile.
     */
    public function destroy($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringBill::query();
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring bill profile not found', 404);
        }

        $profile->delete();
        return $this->success(null, 'Recurring bill profile deleted successfully');
    }

    /**
     * Update only the recurring bill profile status (Active / Stopped / Draft).
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringBill::query();
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring bill profile not found', 404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(self::VALID_STATUSES)],
        ]);

        $profile->update([
            'status' => $validated['status'],
            'updated_by' => $user?->id,
        ]);

        return $this->success($profile->fresh(), 'Recurring bill status updated successfully');
    }

    /**
     * Generate a concrete AccountsBill from this recurring profile and advance next_bill_date.
     */
    public function generateBill($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsRecurringBill::with('items');
        $this->scopeCompany($query, $user);

        $profile = $query->find($id);
        if (!$profile) {
            return $this->error('Recurring bill profile not found', 404);
        }

        $bill = DB::transaction(function () use ($profile, $user) {
            $setting = AccountsTransactionNumberSetting::forModule($profile->company_id, 'bill', 'BILL-');
            $billNumber = $setting->formatNextNumber();
            $setting->incrementNextNumber();

            $billDate = $profile->next_bill_date ? $profile->next_bill_date->format('Y-m-d') : Carbon::today()->toDateString();
            $dueDate = $this->computeDueDate($billDate, $profile->payment_terms);

            $bill = AccountsBill::create([
                'company_id' => $profile->company_id,
                'vendor_id' => $profile->vendor_id,
                'recurring_bill_id' => $profile->id,
                'vendor_name' => $profile->vendor_name,
                'vendor_email' => $profile->vendor_email,
                'bill_number' => $billNumber,
                'bill_date' => $billDate,
                'due_date' => $dueDate,
                'payment_terms' => $profile->payment_terms,
                'accounts_payable' => $profile->accounts_payable,
                'status' => 'Open',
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
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            foreach ($profile->items()->get() as $item) {
                $bill->items()->create([
                    'item_id' => $item->item_id,
                    'name' => $item->name,
                    'description' => $item->description,
                    'account' => $item->account,
                    'qty' => $item->qty,
                    'rate' => $item->rate,
                    'discount' => 0,
                    'currency' => $item->currency,
                    'tax' => $item->tax,
                    'tax_amount' => $item->tax_amount,
                    'amount' => $item->amount,
                    'sort_order' => $item->sort_order,
                ]);
            }

            $nextDate = $this->computeNextDate($billDate, $profile->repeat_every);
            $newStatus = $profile->status;
            if (!$profile->never_expires && $profile->end_date && Carbon::parse($nextDate)->gt($profile->end_date)) {
                $newStatus = 'Stopped';
            }

            $profile->update([
                'next_bill_date' => $nextDate,
                'last_generated_at' => now(),
                'status' => $newStatus,
                'updated_by' => $user?->id,
            ]);

            return $bill->load(['items', 'vendor']);
        });

        return $this->success([
            'bill' => $bill,
            'recurring_bill' => $profile->fresh(['items', 'vendor', 'childBills']),
        ], 'Bill generated from recurring profile successfully', 201);
    }

    /* ── Private Helpers ────────────────────────────────────────────────────── */

    private function buildFilteredQuery(Request $request)
    {
        $user = auth('api')->user();
        $query = AccountsRecurringBill::with(['items', 'vendor:id,name,company_name,email']);
        $this->scopeCompany($query, $user);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('profile_name', 'like', "%{$search}%")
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
            'date_asc' => $query->orderBy('next_bill_date', 'asc')->orderBy('id', 'asc'),
            'date_desc' => $query->orderBy('next_bill_date', 'desc')->orderBy('id', 'desc'),
            'amount_desc' => $query->orderBy('total', 'desc'),
            'amount_asc' => $query->orderBy('total', 'asc'),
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
                $p->vendor_name,
                $p->vendor_email ?? '',
                $p->repeat_every,
                $p->start_date ? $p->start_date->format('Y-m-d') : '',
                $p->end_date ? $p->end_date->format('Y-m-d') : '',
                $p->never_expires ? 'Yes' : 'No',
                $p->next_bill_date ? $p->next_bill_date->format('Y-m-d') : '',
                $p->accounts_payable ?? 'Accounts Payable',
                $p->payment_terms ?? 'Due on Receipt',
                $p->status ?? 'Active',
                $p->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                number_format((float) $p->subtotal, 2, '.', ''),
                number_format((float) $p->total, 2, '.', ''),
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
            'vendorId' => 'vendor_id',
            'vendorName' => 'vendor_name',
            'vendor' => 'vendor_name',
            'vendorEmail' => 'vendor_email',
            'profileName' => 'profile_name',
            'repeatEvery' => 'repeat_every',
            'startOn' => 'start_date',
            'startDate' => 'start_date',
            'endsOn' => 'end_date',
            'endDate' => 'end_date',
            'neverExpires' => 'never_expires',
            'nextBillDate' => 'next_bill_date',
            'accountsPayable' => 'accounts_payable',
            'paymentTerms' => 'payment_terms',
            'discountType' => 'discount_type',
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
                }
                $normalizedItems[] = $item;
            }
            $merged['items'] = $normalizedItems;
        }

        if (!empty($merged)) {
            $request->merge($merged);
        }
    }

    private function resolveVendor(array $validated, ?int $companyId, ?AccountsRecurringBill $existing = null): array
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

    private function calculateTotals(array $items, float $discount, string $discountType, float $adjustment): array
    {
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
                'account' => $item['account'] ?? null,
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

    private function syncLineItems(AccountsRecurringBill $profile, array $preparedItems): void
    {
        $profile->items()->delete();
        $profile->items()->createMany($preparedItems);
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

    private function computeDueDate(string $billDate, ?string $paymentTerms): string
    {
        $date = Carbon::parse($billDate);
        return match ($paymentTerms) {
            'Net 15' => $date->addDays(15)->toDateString(),
            'Net 30' => $date->addDays(30)->toDateString(),
            'Net 45' => $date->addDays(45)->toDateString(),
            'Net 60' => $date->addDays(60)->toDateString(),
            default => $date->toDateString(),
        };
    }
}

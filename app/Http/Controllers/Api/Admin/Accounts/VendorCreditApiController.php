<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsVendorCreditExport;
use App\Http\Controllers\Api\Admin\Accounts\Concerns\HandlesDocumentAttachments;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsVendorCreditImport;
use App\Models\AccountsBill;
use App\Models\AccountsItem;
use App\Models\AccountsTransactionNumberSetting;
use App\Models\AccountsVendor;
use App\Models\AccountsVendorCredit;
use App\Models\AccountsVendorCreditAttachment;
use App\Models\AccountsVendorCreditBill;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class VendorCreditApiController extends ApiController
{
    use HandlesDocumentAttachments;

    private const VALID_STATUSES = [
        AccountsVendorCredit::STATUS_DRAFT,
        AccountsVendorCredit::STATUS_OPEN,
        AccountsVendorCredit::STATUS_CLOSED,
    ];

    private const CURRENCIES = [
        'INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY',
    ];

    private const ACCOUNTS_PAYABLE = [
        'Accounts Payable',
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

    private const TDS_TAXES = [
        ['name' => '194C - Individual / HUF (1%)', 'rate' => 1.00],
        ['name' => '194C - Others (2%)', 'rate' => 2.00],
        ['name' => '194H - Commission / Brokerage (5%)', 'rate' => 5.00],
        ['name' => '194I - Rent (10%)', 'rate' => 10.00],
        ['name' => '194J - Professional / Technical Fees (10%)', 'rate' => 10.00],
    ];

    private const TCS_TAXES = [
        ['name' => '206C(1H) - Sale of Goods (0.1%)', 'rate' => 0.10],
        ['name' => '206C(1) - Scrap (1%)', 'rate' => 1.00],
        ['name' => '206C(1) - Timber / Forest Produce (2.5%)', 'rate' => 2.50],
        ['name' => '206C(1) - Tendu Leaves (5%)', 'rate' => 5.00],
    ];

    /**
     * List vendor credits with search, status/vendor/date filters, sorting, pagination, and KPI summary.
     */
    public function index(Request $request): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $query = $this->buildFilteredQuery($request, $companyId);

        $perPage = max(1, (int) $request->input('per_page', 15));
        $vendorCredits = $query->paginate($perPage);

        $statusCounts = AccountsVendorCredit::forCompany($companyId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $totalValue = (float) AccountsVendorCredit::forCompany($companyId)->sum('total');
        $openCreditsRemaining = (float) AccountsVendorCredit::forCompany($companyId)
            ->where('status', AccountsVendorCredit::STATUS_OPEN)
            ->sum('credits_remaining');

        $paginated = $vendorCredits->toArray();
        $paginated['summary'] = [
            'total_credits' => (int) $statusCounts->sum(),
            'open' => (int) ($statusCounts[AccountsVendorCredit::STATUS_OPEN] ?? 0),
            'draft' => (int) ($statusCounts[AccountsVendorCredit::STATUS_DRAFT] ?? 0),
            'closed' => (int) ($statusCounts[AccountsVendorCredit::STATUS_CLOSED] ?? 0),
            'total_value' => round($totalValue, 2),
            'total_credits_remaining' => round($openCreditsRemaining, 2),
        ];

        return $this->success($paginated);
    }

    /**
     * Dropdown options, tax presets, defaults, and auto-number preview for Create/Edit Vendor Credit.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $vendors = AccountsVendor::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status'))
            ->select('id', 'name', 'company_name', 'email', 'currency')
            ->orderBy('name')
            ->get();

        $items = AccountsItem::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('status', 'active')
            ->select('id', 'name', 'cost_price', 'cost_currency', 'purchase_description', 'purchase_account')
            ->orderBy('name')
            ->get();

        $numberSetting = AccountsTransactionNumberSetting::forModule($companyId, 'vendor_credit', 'VC-');

        return $this->success([
            'vendors' => $vendors,
            'items' => $items,
            'accounts' => self::EXPENSE_ACCOUNTS,
            'accounts_payable' => self::ACCOUNTS_PAYABLE,
            'currencies' => self::CURRENCIES,
            'statuses' => self::VALID_STATUSES,
            'tax_types' => ['TDS', 'TCS'],
            'tds_taxes' => self::TDS_TAXES,
            'tcs_taxes' => self::TCS_TAXES,
            'number_settings' => $numberSetting,
            'next_credit_note_number' => $numberSetting->auto_generate ? $numberSetting->formatNextNumber() : '',
            'sort_options' => [
                ['value' => 'newest', 'label' => 'Newest First'],
                ['value' => 'oldest', 'label' => 'Oldest First'],
                ['value' => 'highest_amount', 'label' => 'Highest Amount'],
                ['value' => 'lowest_amount', 'label' => 'Lowest Amount'],
            ],
            'defaults' => [
                'vendor_credit_date' => now()->format('Y-m-d'),
                'accounts_payable' => 'Accounts Payable',
                'currency' => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'discount_type' => 'percentage',
                'tax_type' => 'TDS',
            ],
        ]);
    }

    /**
     * Create a new vendor credit (defaults to Draft).
     */
    public function store(Request $request): JsonResponse
    {
        $this->prepareRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $validated = $this->validateVendorCreditRequest($request, $companyId);

        $attachmentDocument = null;
        if (!empty($validated['attachment_document_id'])) {
            $attachmentDocument = $this->resolveAccessibleDocument((int) $validated['attachment_document_id'], $user);
            if (!$attachmentDocument) {
                return $this->error('Selected document was not found or is not accessible.', 422);
            }
        }

        $creditDate = $this->parseDateInput($validated['vendor_credit_date'] ?? null) ?? now()->format('Y-m-d');
        $discountType = $this->normalizeDiscountType($validated['discount_type'] ?? 'percentage');
        $discount = (float) ($validated['discount'] ?? 0);
        $taxType = $validated['tax_type'] ?? null;
        $taxRate = (float) ($validated['tax_rate'] ?? 0);
        $adjustment = (float) ($validated['adjustment'] ?? 0);

        $totals = $this->calculateTotals($validated['items'], $discount, $discountType, $taxType, $taxRate, $adjustment);
        if ($totals['total'] < 0) {
            return $this->error('Vendor credit total cannot be negative.', 422);
        }

        $status = $this->normalizeStatus($validated['status'] ?? AccountsVendorCredit::STATUS_DRAFT);
        $creditsRemaining = AccountsVendorCredit::computeCreditsRemaining($status, $totals['total'], 0.00);

        $vendorCredit = DB::transaction(function () use (
            $request,
            $validated,
            $user,
            $companyId,
            $creditDate,
            $discountType,
            $discount,
            $taxType,
            $taxRate,
            $adjustment,
            $totals,
            $status,
            $creditsRemaining,
            $attachmentDocument
        ) {
            $numberSetting = AccountsTransactionNumberSetting::forModule($companyId, 'vendor_credit', 'VC-');
            $creditNumber = !empty($validated['credit_note_number'])
                ? trim((string) $validated['credit_note_number'])
                : $numberSetting->formatNextNumber();

            $vendorData = $this->resolveVendor($validated, $companyId);
            $currency = strtoupper((string) ($validated['currency'] ?? $vendorData['currency'] ?? ($totals['items'][0]['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId))));

            $vendorCredit = AccountsVendorCredit::create([
                'company_id' => $companyId,
                'vendor_id' => $vendorData['vendor_id'],
                'vendor_name' => $vendorData['vendor_name'],
                'vendor_email' => $vendorData['vendor_email'],
                'credit_note_number' => $creditNumber,
                'order_number' => $validated['order_number'] ?? null,
                'subject' => $validated['subject'] ?? null,
                'vendor_credit_date' => $creditDate,
                'accounts_payable' => $validated['accounts_payable'] ?? 'Accounts Payable',
                'status' => $status,
                'currency' => $currency,
                'subtotal' => $totals['subtotal'],
                'discount' => $discount,
                'discount_type' => $discountType,
                'discount_amount' => $totals['discount_amount'],
                'tax_type' => $taxType,
                'tax_name' => $validated['tax_name'] ?? null,
                'tax_rate' => $taxRate,
                'tax_amount' => $totals['tax_amount'],
                'adjustment' => $adjustment,
                'total' => $totals['total'],
                'credits_used' => 0.00,
                'credits_remaining' => $creditsRemaining,
                'internal_notes' => $validated['internal_notes'] ?? null,
                'source' => 'user',
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            $this->syncLineItems($vendorCredit, $totals['items']);
            $this->storeAttachments($request, $vendorCredit, $user?->id);
            if ($attachmentDocument) {
                $this->syncAttachmentDocument($vendorCredit, $attachmentDocument->id, $user?->id);
            }

            if ($numberSetting->auto_generate && $creditNumber === $numberSetting->formatNextNumber()) {
                $numberSetting->incrementNextNumber();
            }

            return $vendorCredit->load(['items', 'attachments', 'documents', 'appliedBills.bill', 'vendor', 'company']);
        });

        return $this->success($this->appendJournalPreview($vendorCredit), 'Vendor credit created successfully', 201);
    }

    /**
     * Show a single vendor credit with line items, attachments, applied bills, vendor, company, and journal preview.
     */
    public function show($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $vendorCredit = AccountsVendorCredit::with([
            'items.item',
            'attachments',
            'documents',
            'appliedBills.bill',
            'vendor',
            'company',
            'creator:id,username,email',
            'updater:id,username,email',
        ])
            ->forCompany($companyId)
            ->find($id);

        if (!$vendorCredit) {
            return $this->error('Vendor credit not found', 404);
        }

        return $this->success($this->appendJournalPreview($vendorCredit));
    }

    /**
     * Update an existing vendor credit, its line items, and attachments.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $vendorCredit = AccountsVendorCredit::forCompany($companyId)->find($id);
        if (!$vendorCredit) {
            return $this->error('Vendor credit not found', 404);
        }

        if ($vendorCredit->status === AccountsVendorCredit::STATUS_CLOSED) {
            return $this->error("Cannot edit a vendor credit in 'Closed' status.", 422);
        }

        $this->prepareRequestInputs($request);
        $validated = $this->validateVendorCreditRequest($request, $vendorCredit->company_id, $vendorCredit->id);

        $hasDocumentParam = array_key_exists('attachment_document_id', $validated);
        $attachmentDocumentId = $hasDocumentParam ? ($validated['attachment_document_id'] ? (int) $validated['attachment_document_id'] : null) : null;
        if ($attachmentDocumentId !== null && !$this->resolveAccessibleDocument($attachmentDocumentId, $user)) {
            return $this->error('Selected document was not found or is not accessible.', 422);
        }

        if ($request->hasFile('attachments')) {
            $existingCount = $vendorCredit->attachments()->count();
            $incomingCount = count($request->file('attachments'));
            if ($existingCount + $incomingCount > 5) {
                return $this->error('A vendor credit can have at most 5 attachments.', 422);
            }
        }

        $itemsInput = $validated['items'] ?? $vendorCredit->items()->get()->map(fn ($i) => [
            'item_id' => $i->item_id,
            'name' => $i->name,
            'description' => $i->description,
            'account' => $i->account,
            'qty' => (float) $i->qty,
            'rate' => (float) $i->rate,
            'currency' => $i->currency,
        ])->toArray();

        $discountType = array_key_exists('discount_type', $validated)
            ? $this->normalizeDiscountType($validated['discount_type'])
            : $vendorCredit->discount_type;
        $discount = array_key_exists('discount', $validated) ? (float) $validated['discount'] : (float) $vendorCredit->discount;
        $taxType = array_key_exists('tax_type', $validated) ? $validated['tax_type'] : $vendorCredit->tax_type;
        $taxRate = array_key_exists('tax_rate', $validated) ? (float) $validated['tax_rate'] : (float) $vendorCredit->tax_rate;
        $adjustment = array_key_exists('adjustment', $validated) ? (float) $validated['adjustment'] : (float) $vendorCredit->adjustment;

        $totals = $this->calculateTotals($itemsInput, $discount, $discountType, $taxType, $taxRate, $adjustment);
        if ($totals['total'] < 0) {
            return $this->error('Vendor credit total cannot be negative.', 422);
        }

        $creditsUsed = (float) $vendorCredit->credits_used;
        if ($totals['total'] < $creditsUsed) {
            return $this->error('Total cannot be less than credits already used (' . number_format($creditsUsed, 2) . ').', 422);
        }

        $newStatus = isset($validated['status'])
            ? $this->normalizeStatus($validated['status'])
            : $vendorCredit->status;

        if ($newStatus !== $vendorCredit->status && !$vendorCredit->canTransitionTo($newStatus)) {
            return $this->error("Cannot change vendor credit status from '{$vendorCredit->status}' to '{$newStatus}'.", 422);
        }

        if ($newStatus === AccountsVendorCredit::STATUS_DRAFT && $creditsUsed > 0) {
            return $this->error('Cannot change status to Draft after credits have been applied to bills.', 422);
        }

        $newRemaining = AccountsVendorCredit::computeCreditsRemaining($newStatus, $totals['total'], $creditsUsed);
        if ($newStatus === AccountsVendorCredit::STATUS_OPEN && $creditsUsed > 0 && $newRemaining <= 0) {
            $newStatus = AccountsVendorCredit::STATUS_CLOSED;
            $newRemaining = 0.00;
        }

        $creditDate = array_key_exists('vendor_credit_date', $validated) && $validated['vendor_credit_date']
            ? ($this->parseDateInput($validated['vendor_credit_date']) ?? $vendorCredit->vendor_credit_date?->format('Y-m-d'))
            : $vendorCredit->vendor_credit_date?->format('Y-m-d');

        $updated = DB::transaction(function () use (
            $request,
            $validated,
            $vendorCredit,
            $user,
            $creditDate,
            $discountType,
            $discount,
            $taxType,
            $taxRate,
            $adjustment,
            $totals,
            $newStatus,
            $newRemaining,
            $hasDocumentParam,
            $attachmentDocumentId
        ) {
            $vendorData = $this->resolveVendor($validated, $vendorCredit->company_id, $vendorCredit);

            $vendorCredit->update([
                'vendor_id' => $vendorData['vendor_id'],
                'vendor_name' => $vendorData['vendor_name'],
                'vendor_email' => $vendorData['vendor_email'],
                'credit_note_number' => !empty($validated['credit_note_number'])
                    ? trim((string) $validated['credit_note_number'])
                    : $vendorCredit->credit_note_number,
                'order_number' => array_key_exists('order_number', $validated) ? $validated['order_number'] : $vendorCredit->order_number,
                'subject' => array_key_exists('subject', $validated) ? $validated['subject'] : $vendorCredit->subject,
                'vendor_credit_date' => $creditDate,
                'accounts_payable' => $validated['accounts_payable'] ?? $vendorCredit->accounts_payable,
                'status' => $newStatus,
                'currency' => strtoupper((string) ($validated['currency'] ?? $vendorCredit->currency)),
                'subtotal' => $totals['subtotal'],
                'discount' => $discount,
                'discount_type' => $discountType,
                'discount_amount' => $totals['discount_amount'],
                'tax_type' => $taxType,
                'tax_name' => array_key_exists('tax_name', $validated) ? $validated['tax_name'] : $vendorCredit->tax_name,
                'tax_rate' => $taxRate,
                'tax_amount' => $totals['tax_amount'],
                'adjustment' => $adjustment,
                'total' => $totals['total'],
                'credits_remaining' => $newRemaining,
                'internal_notes' => array_key_exists('internal_notes', $validated) ? $validated['internal_notes'] : $vendorCredit->internal_notes,
                'updated_by' => $user?->id,
            ]);

            if (array_key_exists('items', $validated)) {
                $this->syncLineItems($vendorCredit, $totals['items']);
            }

            $this->storeAttachments($request, $vendorCredit, $user?->id);
            if ($hasDocumentParam) {
                $this->syncAttachmentDocument($vendorCredit, $attachmentDocumentId, $user?->id, true);
            }

            return $vendorCredit->fresh(['items', 'attachments', 'documents', 'appliedBills.bill', 'vendor', 'company']);
        });

        return $this->success($this->appendJournalPreview($updated), 'Vendor credit updated successfully');
    }

    /**
     * Soft-delete a vendor credit (blocked if applied to bills).
     */
    public function destroy($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $vendorCredit = AccountsVendorCredit::forCompany($companyId)->find($id);
        if (!$vendorCredit) {
            return $this->error('Vendor credit not found', 404);
        }

        if ((float) $vendorCredit->credits_used > 0 || $vendorCredit->appliedBills()->exists()) {
            return $this->error('Cannot delete a vendor credit that has been applied to bills. Unapply credits first.', 422);
        }

        $vendorCredit->delete();
        return $this->success(null, 'Vendor credit deleted successfully');
    }

    /**
     * Update only the vendor credit status (e.g., Draft -> Open).
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $vendorCredit = AccountsVendorCredit::forCompany($companyId)->find($id);
        if (!$vendorCredit) {
            return $this->error('Vendor credit not found', 404);
        }

        $request->validate([
            'status' => ['required', 'string'],
        ]);

        $newStatus = $this->normalizeStatus((string) $request->input('status'));
        if (!in_array($newStatus, self::VALID_STATUSES, true)) {
            return $this->error('Invalid vendor credit status.', 422);
        }

        if (!$vendorCredit->canTransitionTo($newStatus)) {
            return $this->error("Cannot change vendor credit status from '{$vendorCredit->status}' to '{$newStatus}'.", 422);
        }

        $creditsUsed = (float) $vendorCredit->credits_used;
        $total = (float) $vendorCredit->total;

        if ($newStatus === AccountsVendorCredit::STATUS_DRAFT && $creditsUsed > 0) {
            return $this->error('Cannot change status to Draft after credits have been applied to bills.', 422);
        }

        if ($vendorCredit->status === AccountsVendorCredit::STATUS_CLOSED && $newStatus === AccountsVendorCredit::STATUS_OPEN && $creditsUsed >= $total && $total > 0) {
            return $this->error('Cannot reopen a fully utilized vendor credit.', 422);
        }

        $newRemaining = AccountsVendorCredit::computeCreditsRemaining($newStatus, $total, $creditsUsed);

        $vendorCredit->update([
            'status' => $newStatus,
            'credits_remaining' => $newRemaining,
            'updated_by' => $user?->id,
        ]);

        $fresh = $vendorCredit->fresh(['items', 'attachments', 'appliedBills.bill', 'vendor', 'company']);
        return $this->success($this->appendJournalPreview($fresh), 'Vendor credit status updated successfully');
    }

    /**
     * Delete a single attachment from a vendor credit.
     */
    public function deleteAttachment($id, $attachmentId): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $vendorCredit = AccountsVendorCredit::forCompany($companyId)->find($id);
        if (!$vendorCredit) {
            return $this->error('Vendor credit not found', 404);
        }

        $attachment = AccountsVendorCreditAttachment::where('vendor_credit_id', $vendorCredit->id)->find($attachmentId);
        if ($attachment) {
            if ($attachment->file_path && Storage::disk('public')->exists($attachment->file_path)) {
                Storage::disk('public')->delete($attachment->file_path);
            }

            $attachment->delete();
            return $this->success(null, 'Attachment deleted successfully');
        }

        if ($this->unlinkDocumentAttachment($vendorCredit, $attachmentId)) {
            return $this->success(null, 'Attachment unlinked successfully');
        }

        return $this->error('Attachment not found', 404);
    }

    /**
     * Get Vendor Credit Number Preferences.
     */
    public function getNumberSettings(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $setting = AccountsTransactionNumberSetting::forModule($companyId, 'vendor_credit', 'VC-');

        return $this->success([
            'auto_generate' => $setting->auto_generate,
            'prefix' => $setting->prefix,
            'next_number' => $setting->next_number,
            'restart_fiscal_year' => $setting->restart_fiscal_year,
            'preview' => $setting->auto_generate ? $setting->formatNextNumber() : '',
        ]);
    }

    /**
     * Update Vendor Credit Number Preferences.
     */
    public function updateNumberSettings(Request $request): JsonResponse
    {
        $map = [
            'autoGenerate' => 'auto_generate',
            'isAutoGenerate' => 'auto_generate',
            'is_auto_generate' => 'auto_generate',
            'nextNumber' => 'next_number',
            'restartFiscalYear' => 'restart_fiscal_year',
        ];
        foreach ($map as $alias => $snake) {
            if ($request->has($alias) && !$request->has($snake)) {
                $request->merge([$snake => $request->input($alias)]);
            }
        }

        $validated = $request->validate([
            'auto_generate' => 'required|boolean',
            'prefix' => 'nullable|string|max:30',
            'next_number' => 'nullable|string|max:30',
            'restart_fiscal_year' => 'nullable|boolean',
        ]);

        $user = auth('api')->user();
        $setting = AccountsTransactionNumberSetting::forModule($user?->company_id, 'vendor_credit', 'VC-');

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
        ], 'Vendor credit number settings updated successfully');
    }

    /**
     * List unpaid/open bills for a vendor so the Apply to Bills modal can allocate credits.
     */
    public function vendorUnpaidBills($vendorId): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $bills = AccountsBill::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('vendor_id', $vendorId)
            ->where('balance_due', '>', 0)
            ->whereNotIn('status', ['Draft', 'Paid', 'Closed'])
            ->select([
                'id',
                'vendor_id',
                'bill_number',
                'order_number',
                'bill_date',
                'due_date',
                'total',
                'amount_paid',
                'balance_due',
                'currency',
                'status',
            ])
            ->orderBy('bill_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        return $this->success([
            'bills' => $bills,
            'total_balance_due' => round((float) $bills->sum('balance_due'), 2),
        ]);
    }

    /**
     * List bills that have had this vendor credit applied.
     */
    public function appliedBills($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $vendorCredit = AccountsVendorCredit::forCompany($companyId)->find($id);

        if (!$vendorCredit) {
            return $this->error('Vendor credit not found', 404);
        }

        return $this->success($vendorCredit->appliedBills()->with('bill')->get());
    }

    /**
     * Apply an Open vendor credit to one or more unpaid bills for the same vendor.
     */
    public function applyToBills(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $request->validate([
            'bills' => 'required|array|min:1',
            'bills.*.bill_id' => 'required|exists:accounts_bills,id',
            'bills.*.amount_applied' => 'required|numeric|min:0.01',
            'bills.*.applied_date' => 'nullable|date',
        ]);

        try {
            $updated = DB::transaction(function () use ($id, $companyId, $validated, $user) {
                $vendorCredit = AccountsVendorCredit::forCompany($companyId)->lockForUpdate()->find($id);
                if (!$vendorCredit) {
                    throw new \RuntimeException('Vendor credit not found.', 404);
                }

                if ($vendorCredit->status !== AccountsVendorCredit::STATUS_OPEN) {
                    throw new \RuntimeException('Only Open vendor credits can be applied to bills.', 422);
                }

                $available = round((float) $vendorCredit->credits_remaining, 2);
                if ($available <= 0) {
                    throw new \RuntimeException('This vendor credit has no remaining credits.', 422);
                }

                $totalApplying = round(array_sum(array_map(fn ($b) => (float) $b['amount_applied'], $validated['bills'])), 2);
                if ($totalApplying > $available + 0.0001) {
                    throw new \RuntimeException("Total applied amount ({$totalApplying}) exceeds credits remaining ({$available}).", 422);
                }

                foreach ($validated['bills'] as $row) {
                    $amount = round((float) $row['amount_applied'], 2);
                    $bill = AccountsBill::lockForUpdate()->find($row['bill_id']);

                    if (!$bill) {
                        throw new \RuntimeException('Selected bill not found.', 404);
                    }
                    if ($vendorCredit->vendor_id && $bill->vendor_id && (int) $bill->vendor_id !== (int) $vendorCredit->vendor_id) {
                        throw new \RuntimeException("Bill {$bill->bill_number} belongs to a different vendor.", 422);
                    }
                    if ($bill->status === 'Draft') {
                        throw new \RuntimeException("Cannot apply credit to Draft bill {$bill->bill_number}.", 422);
                    }

                    $balanceDue = round((float) $bill->balance_due, 2);
                    if ($amount > $balanceDue + 0.0001) {
                        throw new \RuntimeException("Applied amount ({$amount}) exceeds balance due ({$balanceDue}) for bill {$bill->bill_number}.", 422);
                    }

                    AccountsVendorCreditBill::create([
                        'company_id' => $vendorCredit->company_id,
                        'vendor_credit_id' => $vendorCredit->id,
                        'bill_id' => $bill->id,
                        'bill_number' => $bill->bill_number,
                        'bill_date' => $bill->bill_date?->format('Y-m-d'),
                        'applied_date' => $row['applied_date'] ?? now()->format('Y-m-d'),
                        'amount_applied' => $amount,
                        'created_by' => $user?->id,
                    ]);

                    $newAmountPaid = round(((float) $bill->amount_paid) + $amount, 2);
                    $newBalanceDue = round(max(0.0, ((float) $bill->total) - $newAmountPaid), 2);
                    $bill->update([
                        'amount_paid' => $newAmountPaid,
                        'balance_due' => $newBalanceDue,
                        'status' => $newBalanceDue <= 0 ? 'Paid' : 'Partially Paid',
                        'updated_by' => $user?->id,
                    ]);
                }

                $newUsed = round(((float) $vendorCredit->credits_used) + $totalApplying, 2);
                $newRemaining = round(max(0.0, ((float) $vendorCredit->total) - $newUsed), 2);
                $newStatus = $newRemaining <= 0 ? AccountsVendorCredit::STATUS_CLOSED : AccountsVendorCredit::STATUS_OPEN;

                $vendorCredit->update([
                    'credits_used' => $newUsed,
                    'credits_remaining' => $newRemaining,
                    'status' => $newStatus,
                    'updated_by' => $user?->id,
                ]);

                return $vendorCredit->fresh(['items', 'attachments', 'appliedBills.bill', 'vendor', 'company']);
            });

            return $this->success($this->appendJournalPreview($updated), 'Vendor credit applied to bills successfully');
        } catch (\RuntimeException $e) {
            $code = in_array($e->getCode(), [404, 422], true) ? $e->getCode() : 422;
            return $this->error($e->getMessage(), $code);
        }
    }

    /**
     * Unapply a previously applied credit allocation from a bill and restore balances.
     */
    public function unapplyBill($id, $appliedBillId): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        try {
            $updated = DB::transaction(function () use ($id, $appliedBillId, $companyId, $user) {
                $vendorCredit = AccountsVendorCredit::forCompany($companyId)->lockForUpdate()->find($id);
                if (!$vendorCredit) {
                    throw new \RuntimeException('Vendor credit not found.', 404);
                }

                $allocation = AccountsVendorCreditBill::where('vendor_credit_id', $vendorCredit->id)
                    ->lockForUpdate()
                    ->find($appliedBillId);

                if (!$allocation) {
                    throw new \RuntimeException('Applied bill allocation not found.', 404);
                }

                $amount = round((float) $allocation->amount_applied, 2);

                if ($allocation->bill_id) {
                    $bill = AccountsBill::lockForUpdate()->find($allocation->bill_id);
                    if ($bill) {
                        $newAmountPaid = round(max(0.0, ((float) $bill->amount_paid) - $amount), 2);
                        $newBalanceDue = round(max(0.0, ((float) $bill->total) - $newAmountPaid), 2);
                        $bill->update([
                            'amount_paid' => $newAmountPaid,
                            'balance_due' => $newBalanceDue,
                            'status' => $newAmountPaid <= 0 ? 'Open' : ($newBalanceDue > 0 ? 'Partially Paid' : 'Paid'),
                            'updated_by' => $user?->id,
                        ]);
                    }
                }

                $allocation->delete();

                $newUsed = round((float) $vendorCredit->appliedBills()->sum('amount_applied'), 2);
                $newRemaining = round(max(0.0, ((float) $vendorCredit->total) - $newUsed), 2);
                $newStatus = $vendorCredit->status === AccountsVendorCredit::STATUS_CLOSED && $newRemaining > 0
                    ? AccountsVendorCredit::STATUS_OPEN
                    : $vendorCredit->status;

                $vendorCredit->update([
                    'credits_used' => $newUsed,
                    'credits_remaining' => $newRemaining,
                    'status' => $newStatus,
                    'updated_by' => $user?->id,
                ]);

                return $vendorCredit->fresh(['items', 'attachments', 'appliedBills.bill', 'vendor', 'company']);
            });

            return $this->success($this->appendJournalPreview($updated), 'Credit allocation removed from bill successfully');
        } catch (\RuntimeException $e) {
            $code = in_array($e->getCode(), [404, 422], true) ? $e->getCode() : 422;
            return $this->error($e->getMessage(), $code);
        }
    }

    /**
     * Download or stream printable Vendor Credit PDF (excludes internal_notes).
     */
    public function downloadPdf(Request $request, $id)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        $vendorCredit = AccountsVendorCredit::with(['items', 'vendor', 'company'])
            ->forCompany($companyId)
            ->find($id);

        if (!$vendorCredit) {
            return $this->error('Vendor credit not found', 404);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $pdf = Pdf::loadView('pdf.vendor_credit', [
            'vendorCredit' => $vendorCredit,
        ])->setPaper('a4', 'portrait');

        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '_', $vendorCredit->credit_note_number ?: (string) $vendorCredit->id);
        $filename = "VendorCredit_{$safeNumber}.pdf";

        if ($request->boolean('preview')) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    /**
     * Unified export (xlsx, csv, pdf).
     */
    public function export(Request $request)
    {
        $this->authenticateFromToken($request);

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'pdf') {
            return $this->exportPdf($request);
        }

        return $this->exportExcel($request);
    }

    /**
     * Export Vendor Credits to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        $credits = $this->buildFilteredQuery($request, $companyId)->get();
        [$headings, $rows] = $this->resolveExportDataset($credits, $request->input('columns'));
        $filename = 'accounts_vendor_credits_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsVendorCreditExport($rows, $headings), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsVendorCreditExport($rows, $headings), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Vendor Credits to PDF.
     */
    public function exportPdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $credits = $this->buildFilteredQuery($request, $companyId)->get();
        [$headings, $rows] = $this->resolveExportDataset($credits, $request->input('columns'));

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data' => $rows,
            'headings' => $headings ?? (new AccountsVendorCreditExport([]))->headings(),
            'title' => 'Vendor Credits Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download('accounts_vendor_credits_' . now()->format('YmdHis') . '.pdf');
    }

    /**
     * Download sample import template (CSV or XLSX).
     */
    public function downloadTemplate(Request $request)
    {
        $sampleRows = [[
            'VC-000001',
            'LocalFix',
            'vendor@localfix.com',
            'ORD-1001',
            'Damaged goods return',
            now()->format('Y-m-d'),
            'Accounts Payable',
            'Draft',
            \App\Models\RegionalSetting::getDefaultCurrency(),
            '3334.00',
            '0.00',
            '',
            '',
            '0.00',
            '0.00',
            '0.00',
            '3334.00',
            '0.00',
            '3334.00',
        ]];

        $format = strtolower((string) $request->input('format', 'csv'));
        if ($format === 'xlsx') {
            return Excel::download(new AccountsVendorCreditExport($sampleRows), 'vendor_credits_import_template.xlsx', \Maatwebsite\Excel\Excel::XLSX);
        }

        return Excel::download(new AccountsVendorCreditExport($sampleRows), 'vendor_credits_import_template.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    /**
     * Import Vendor Credits from Excel or CSV.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsVendorCreditImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count' => $importer->getSkippedCount(),
                'errors' => $importer->getErrors(),
            ], 'Vendor credits imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import vendor credits: ' . $e->getMessage(), 422);
        }
    }

    /* ── Private Helpers ────────────────────────────────────────────────────── */

    private function buildFilteredQuery(Request $request, ?int $companyId)
    {
        $query = AccountsVendorCredit::with(['items', 'attachments', 'documents', 'vendor:id,name,company_name,email'])
            ->forCompany($companyId);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('credit_note_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%")
                    ->orWhereHas('vendor', function ($vq) use ($search) {
                        $vq->where('name', 'like', "%{$search}%")
                            ->orWhere('company_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status')) {
            $statusFilter = strtolower(trim((string) $request->input('status')));
            if (!in_array($statusFilter, ['any', 'all'], true)) {
                $query->where('status', $this->normalizeStatus($statusFilter));
            }
        }

        if ($vendorId = $request->input('vendor_id')) {
            $query->where('vendor_id', $vendorId);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('vendor_credit_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('vendor_credit_date', '<=', $request->input('date_to'));
        }

        $sortBy = $request->input('sort_by');
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $columnMap = [
            'credit_note_number' => 'credit_note_number',
            'number' => 'credit_note_number',
            'vendor_name' => 'vendor_name',
            'vendor' => 'vendor_name',
            'vendor_credit_date' => 'vendor_credit_date',
            'date' => 'vendor_credit_date',
            'total' => 'total',
            'amount' => 'total',
            'status' => 'status',
            'created_at' => 'created_at',
        ];

        $mappedColumn = $sortBy ? ($columnMap[strtolower((string) $sortBy)] ?? null) : null;
        if ($mappedColumn) {
            return $query->orderBy($mappedColumn, $sortDir)->orderBy('id', $sortDir);
        }

        $sort = strtolower((string) $request->input('sort', $sortBy ?: 'newest'));
        match ($sort) {
            'oldest', 'oldest_first', 'date_asc' => $query->orderBy('vendor_credit_date', 'asc')->orderBy('id', 'asc'),
            'highest_amount', 'highest', 'amount_desc' => $query->orderBy('total', 'desc')->orderBy('id', 'desc'),
            'lowest_amount', 'lowest', 'amount_asc' => $query->orderBy('total', 'asc')->orderBy('id', 'asc'),
            default => $query->orderBy('vendor_credit_date', 'desc')->orderBy('id', 'desc'),
        };

        return $query;
    }

    private function prepareRequestInputs(Request $request): void
    {
        if ($request->has('items') && is_string($request->input('items'))) {
            $decoded = json_decode($request->input('items'), true);
            if (is_array($decoded)) {
                $request->merge(['items' => $decoded]);
            }
        }

        $aliases = [
            'vendorId' => 'vendor_id',
            'vendorName' => 'vendor_name',
            'vendor' => 'vendor_name',
            'vendorEmail' => 'vendor_email',
            'creditNoteNumber' => 'credit_note_number',
            'orderNumber' => 'order_number',
            'vendorCreditDate' => 'vendor_credit_date',
            'date' => 'vendor_credit_date',
            'accountsPayable' => 'accounts_payable',
            'discountType' => 'discount_type',
            'discountValue' => 'discount',
            'discount_value' => 'discount',
            'taxType' => 'tax_type',
            'taxName' => 'tax_name',
            'taxRate' => 'tax_rate',
            'internalNotes' => 'internal_notes',
            'attachmentDocumentId' => 'attachment_document_id',
        ];

        $merged = [];
        foreach ($aliases as $alias => $snake) {
            if ($request->has($alias) && !$request->has($snake)) {
                $merged[$snake] = $request->input($alias);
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
                    if (isset($item['item_name']) && !isset($item['name'])) {
                        $item['name'] = $item['item_name'];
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

    private function validateVendorCreditRequest(Request $request, ?int $companyId, ?int $ignoreId = null): array
    {
        $isUpdate = $ignoreId !== null;
        $uniqueNumberRule = Rule::unique('accounts_vendor_credits', 'credit_note_number')
            ->where(function ($q) use ($companyId) {
                $q->whereNull('deleted_at');
                $companyId === null ? $q->whereNull('company_id') : $q->where('company_id', $companyId);
            });

        if ($ignoreId !== null) {
            $uniqueNumberRule->ignore($ignoreId);
        }

        return $request->validate([
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'vendor_name' => $isUpdate ? 'nullable|string|max:255' : 'required_without:vendor_id|string|max:255',
            'vendor_email' => 'nullable|email|max:255',
            'credit_note_number' => ['nullable', 'string', 'max:100', $uniqueNumberRule],
            'order_number' => 'nullable|string|max:100',
            'subject' => 'nullable|string|max:250',
            'vendor_credit_date' => ($isUpdate ? 'nullable' : 'required') . '|string',
            'accounts_payable' => 'nullable|string|max:150',
            'status' => 'nullable|string|max:30',
            'currency' => 'nullable|string|max:20',
            'discount' => 'nullable|numeric|min:0',
            'discount_type' => 'nullable|string|max:20',
            'tax_type' => ['nullable', Rule::in(['TDS', 'TCS'])],
            'tax_name' => 'nullable|string|max:100',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'adjustment' => 'nullable|numeric',
            'internal_notes' => 'nullable|string',
            'items' => ($isUpdate ? 'nullable' : 'required') . '|array|min:1',
            'items.*.item_id' => 'nullable|exists:accounts_items,id',
            'items.*.name' => ($isUpdate ? 'required_with:items' : 'required') . '|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.account' => 'nullable|string|max:150',
            'items.*.qty' => ($isUpdate ? 'required_with:items' : 'required') . '|numeric|min:0',
            'items.*.rate' => ($isUpdate ? 'required_with:items' : 'required') . '|numeric|min:0',
            'items.*.currency' => 'nullable|string|max:20',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|max:10240',
            'attachment_document_id' => 'nullable|integer|exists:accounts_documents,id',
        ]);
    }

    private function resolveVendor(array $validated, ?int $companyId, ?AccountsVendorCredit $existing = null): array
    {
        $vendorId = $validated['vendor_id'] ?? $existing?->vendor_id;
        $vendorName = $validated['vendor_name'] ?? $existing?->vendor_name ?? '';
        $vendorEmail = $validated['vendor_email'] ?? $existing?->vendor_email;
        $currency = $existing?->currency;

        if ($vendorId) {
            $vendor = AccountsVendor::find($vendorId);
            if ($vendor) {
                $vendorName = $vendor->name ?: ($vendor->company_name ?? $vendorName);
                $vendorEmail = $vendorEmail ?? $vendor->email;
                $currency = $vendor->currency ?? $currency;
            }
        } elseif ($vendorName !== '') {
            $vendor = AccountsVendor::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where(fn ($q) => $q->where('name', $vendorName)->orWhere('company_name', $vendorName))
                ->first();

            if ($vendor) {
                $vendorId = $vendor->id;
                $vendorEmail = $vendorEmail ?? $vendor->email;
                $currency = $vendor->currency ?? $currency;
            }
        }

        return [
            'vendor_id' => $vendorId,
            'vendor_name' => $vendorName,
            'vendor_email' => $vendorEmail,
            'currency' => $currency,
        ];
    }

    private function calculateTotals(
        array $items,
        float $discount,
        string $discountType,
        ?string $taxType,
        float $taxRate,
        float $adjustment
    ): array {
        $subtotal = 0.0;
        $preparedItems = [];

        foreach ($items as $index => $item) {
            $qty = (float) ($item['qty'] ?? 0);
            $rate = (float) ($item['rate'] ?? 0);
            $lineAmount = round($qty * $rate, 2);
            $subtotal += $lineAmount;

            $preparedItems[] = [
                'item_id' => $item['item_id'] ?? null,
                'name' => $item['name'],
                'description' => $item['description'] ?? null,
                'account' => $item['account'] ?? null,
                'qty' => $qty,
                'rate' => $rate,
                'currency' => $item['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                'amount' => $lineAmount,
                'sort_order' => $index,
            ];
        }

        $subtotal = round($subtotal, 2);
        $discountAmount = $discountType === 'percentage'
            ? round($subtotal * ($discount / 100), 2)
            : round($discount, 2);

        $taxableBase = max(0, $subtotal - $discountAmount);
        $taxAmount = $taxRate > 0 ? round($taxableBase * ($taxRate / 100), 2) : 0.0;
        $signedTax = $taxType === 'TDS' ? -$taxAmount : $taxAmount;

        $total = round($subtotal - $discountAmount + $signedTax + $adjustment, 2);

        return [
            'items' => $preparedItems,
            'subtotal' => $subtotal,
            'discount_amount' => $discountAmount,
            'tax_amount' => $taxAmount,
            'total' => $total,
        ];
    }

    private function syncLineItems(AccountsVendorCredit $vendorCredit, array $preparedItems): void
    {
        $vendorCredit->items()->delete();
        $vendorCredit->items()->createMany($preparedItems);
    }

    private function storeAttachments(Request $request, AccountsVendorCredit $vendorCredit, ?int $userId): void
    {
        if (!$request->hasFile('attachments')) {
            return;
        }

        foreach ($request->file('attachments') as $file) {
            $path = $file->store("accounts/vendor-credits/{$vendorCredit->id}", 'public');
            $vendorCredit->attachments()->create([
                'file_name' => $file->getClientOriginalName(),
                'file_path' => $path,
                'mime_type' => $file->getClientMimeType(),
                'file_size' => $file->getSize(),
                'uploaded_by' => $userId,
            ]);
        }
    }

    private function appendJournalPreview(AccountsVendorCredit $vendorCredit): AccountsVendorCredit
    {
        $entries = [];

        if ($vendorCredit->status !== AccountsVendorCredit::STATUS_DRAFT) {
            $total = round((float) $vendorCredit->total, 2);
            $apAccount = $vendorCredit->accounts_payable ?: 'Accounts Payable';
            $entries[] = ['account' => $apAccount, 'debit' => $total, 'credit' => 0.00];

            $taxAmount = round((float) $vendorCredit->tax_amount, 2);
            if ($vendorCredit->tax_type === 'TDS' && $taxAmount > 0) {
                $entries[] = ['account' => 'TDS Payable', 'debit' => $taxAmount, 'credit' => 0.00];
            }

            $subtotal = (float) $vendorCredit->subtotal;
            $discountAmount = (float) $vendorCredit->discount_amount;
            $netRatio = $subtotal > 0 ? max(0.0, ($subtotal - $discountAmount) / $subtotal) : 1.0;

            $accountTotals = [];
            foreach ($vendorCredit->items as $item) {
                $acc = $item->account ?: 'Other Expenses';
                $accountTotals[$acc] = ($accountTotals[$acc] ?? 0.0) + round((float) $item->amount * $netRatio, 2);
            }

            $expectedNetItems = round(max(0.0, $subtotal - $discountAmount), 2);
            $allocatedSum = round(array_sum($accountTotals), 2);
            if (!empty($accountTotals) && abs($expectedNetItems - $allocatedSum) >= 0.01) {
                $firstKey = array_key_first($accountTotals);
                $accountTotals[$firstKey] = round($accountTotals[$firstKey] + ($expectedNetItems - $allocatedSum), 2);
            }

            foreach ($accountTotals as $acc => $amt) {
                if ($amt > 0) {
                    $entries[] = ['account' => $acc, 'debit' => 0.00, 'credit' => round($amt, 2)];
                }
            }

            if ($vendorCredit->tax_type === 'TCS' && $taxAmount > 0) {
                $entries[] = ['account' => 'TCS Payable', 'debit' => 0.00, 'credit' => $taxAmount];
            }

            $adjustment = round((float) $vendorCredit->adjustment, 2);
            if ($adjustment > 0) {
                $entries[] = ['account' => 'Other Expenses', 'debit' => 0.00, 'credit' => $adjustment];
            } elseif ($adjustment < 0) {
                $entries[] = ['account' => 'Other Expenses', 'debit' => abs($adjustment), 'credit' => 0.00];
            }
        }

        $vendorCredit->setAttribute('journal_entries', $entries);
        return $vendorCredit;
    }

    private function resolveExportDataset($credits, $requestedColumns): array
    {
        if (!empty($requestedColumns) && is_array($requestedColumns)) {
            $headings = [];
            $keys = [];
            foreach ($requestedColumns as $col) {
                $name = trim((string) $col);
                if ($name === '') {
                    continue;
                }
                $headings[] = $name;
                $keys[] = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $name));
            }

            if (!empty($headings)) {
                $rows = [];
                foreach ($credits as $vc) {
                    $row = [];
                    foreach ($keys as $key) {
                        $row[] = match ($key) {
                            'creditnote', 'creditnotenumber', 'creditnoteno', 'number' => $vc->credit_note_number,
                            'vendor', 'vendorname' => $vc->vendor_name,
                            'vendoremail', 'email' => $vc->vendor_email ?? '',
                            'order', 'ordernumber' => $vc->order_number ?? '',
                            'subject' => $vc->subject ?? '',
                            'date', 'vendorcreditdate' => $vc->vendor_credit_date?->format('Y-m-d') ?? '',
                            'accountspayable' => $vc->accounts_payable ?? 'Accounts Payable',
                            'status' => $vc->status,
                            'currency' => $vc->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                            'subtotal' => number_format((float) $vc->subtotal, 2, '.', ''),
                            'discount', 'discountamount' => number_format((float) $vc->discount_amount, 2, '.', ''),
                            'taxtype' => $vc->tax_type ?? '',
                            'taxamount', 'tax' => number_format((float) $vc->tax_amount, 2, '.', ''),
                            'adjustment' => number_format((float) $vc->adjustment, 2, '.', ''),
                            'amount', 'total' => number_format((float) $vc->total, 2, '.', ''),
                            'creditsused' => number_format((float) $vc->credits_used, 2, '.', ''),
                            'creditsremaining', 'remaining' => number_format((float) $vc->credits_remaining, 2, '.', ''),
                            default => $vc->{$key} ?? '-',
                        };
                    }
                    $rows[] = $row;
                }

                return [$headings, $rows];
            }
        }

        $rows = [];
        foreach ($credits as $vc) {
            $rows[] = [
                $vc->credit_note_number,
                $vc->vendor_name,
                $vc->vendor_email ?? '',
                $vc->order_number ?? '',
                $vc->subject ?? '',
                $vc->vendor_credit_date?->format('Y-m-d') ?? '',
                $vc->accounts_payable ?? 'Accounts Payable',
                $vc->status,
                $vc->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                number_format((float) $vc->subtotal, 2, '.', ''),
                number_format((float) $vc->discount_amount, 2, '.', ''),
                $vc->tax_type ?? '',
                $vc->tax_name ?? '',
                number_format((float) $vc->tax_rate, 2, '.', ''),
                number_format((float) $vc->tax_amount, 2, '.', ''),
                number_format((float) $vc->adjustment, 2, '.', ''),
                number_format((float) $vc->total, 2, '.', ''),
                number_format((float) $vc->credits_used, 2, '.', ''),
                number_format((float) $vc->credits_remaining, 2, '.', ''),
            ];
        }

        return [null, $rows];
    }

    private function normalizeDiscountType(?string $type): string
    {
        $clean = strtolower(trim((string) $type));
        return in_array($clean, ['amount', 'fixed'], true) ? 'amount' : 'percentage';
    }

    private function normalizeStatus(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'open' => AccountsVendorCredit::STATUS_OPEN,
            'closed' => AccountsVendorCredit::STATUS_CLOSED,
            default => AccountsVendorCredit::STATUS_DRAFT,
        };
    }

    private function parseDateInput(?string $date): ?string
    {
        if (empty($date)) {
            return null;
        }

        try {
            if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', trim($date))) {
                return Carbon::createFromFormat('d/m/Y', trim($date))->format('Y-m-d');
            }
            return Carbon::parse($date)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function authenticateFromToken(Request $request): void
    {
        if (!$request->bearerToken() && $request->has('token')) {
            try {
                $user = auth('api')->setToken($request->token)->user();
                if ($user) {
                    auth('api')->setUser($user);
                }
            } catch (\Throwable $e) {
            }
        }

        if (!auth('api')->check()) {
            abort(403, 'Forbidden - Access denied. Please provide a valid token.');
        }
    }
}

<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoiceItem;
use App\Models\AccountsInvoiceNumberPreference;
use App\Models\AccountsItem;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InvoiceApiController extends ApiController
{
    /**
     * List invoices with search, status filter, sorting, pagination, and KPI summary.
     */
    public function index(Request $request): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $query = $this->buildFilteredQuery($request, $companyId);

        $perPage = max(1, (int) $request->input('per_page', 15));
        $invoices = $query->paginate($perPage);

        $statusCounts = AccountsInvoice::forCompany($companyId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $totalReceivable = (float) AccountsInvoice::forCompany($companyId)
            ->whereNotIn('status', [AccountsInvoice::STATUS_VOID, AccountsInvoice::STATUS_PAID])
            ->sum('balance_due');

        $summary = [
            'total_invoices'   => (int) $statusCounts->sum(),
            'drafts'           => (int) ($statusCounts[AccountsInvoice::STATUS_DRAFT] ?? 0),
            'sent'             => (int) ($statusCounts[AccountsInvoice::STATUS_SENT] ?? 0),
            'unpaid'           => (int) ($statusCounts[AccountsInvoice::STATUS_UNPAID] ?? 0),
            'partially_paid'   => (int) ($statusCounts[AccountsInvoice::STATUS_PARTIALLY_PAID] ?? 0),
            'paid'             => (int) ($statusCounts[AccountsInvoice::STATUS_PAID] ?? 0),
            'overdue'          => (int) ($statusCounts[AccountsInvoice::STATUS_OVERDUE] ?? 0),
            'void'             => (int) ($statusCounts[AccountsInvoice::STATUS_VOID] ?? 0),
            'total_receivable' => round($totalReceivable, 2),
        ];

        $paginated = $invoices->toArray();
        $paginated['summary'] = $summary;

        return $this->success($paginated);
    }

    /**
     * Form options for creating/editing an invoice.
     */
    public function formOptions(Request $request): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $customers = AccountsCustomer::query()
            ->where(function ($q) use ($companyId) {
                if ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                }
            })
            ->where('status', 'active')
            ->orderBy('display_name')
            ->select(['id', 'customer_type', 'display_name', 'company_name', 'email', 'base_currency', 'payment_terms'])
            ->get();

        $items = AccountsItem::query()
            ->where(function ($q) use ($companyId) {
                if ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                }
            })
            ->where('status', 'active')
            ->orderBy('name')
            ->select(['id', 'name', 'type', 'usage_unit', 'selling_price', 'selling_currency', 'sales_description'])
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
            'customers'           => $customers,
            'items'               => $items,
            'next_invoice_number' => $pref->is_auto_generate ? $pref->formatNumber() : '',
            'number_preferences'  => [
                'is_auto_generate'        => $pref->is_auto_generate,
                'prefix'                  => $pref->prefix,
                'next_number'             => $pref->formattedNextSequence(),
                'restart_fiscal_year'     => $pref->restart_fiscal_year,
                'fiscal_year_start_month' => $pref->fiscal_year_start_month,
            ],
            'currencies' => ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'],
            'statuses'   => AccountsInvoice::STATUSES,
            'defaults'   => [
                'invoice_date'   => now()->format('Y-m-d'),
                'due_date'       => now()->addDays(30)->format('Y-m-d'),
                'payment_terms'  => 'Due on receipt',
                'currency'       => 'INR',
                'discount_type'  => 'fixed',
                'customer_notes' => 'Thank you for your business.',
            ],
        ]);
    }

    public function numberPreferences(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $pref = AccountsInvoiceNumberPreference::getOrCreateForCompany($companyId);

        return $this->success([
            'is_auto_generate'        => $pref->is_auto_generate,
            'prefix'                  => $pref->prefix,
            'next_number'             => $pref->formattedNextSequence(),
            'next_invoice_number'     => $pref->is_auto_generate ? $pref->formatNumber() : '',
            'restart_fiscal_year'     => $pref->restart_fiscal_year,
            'fiscal_year_start_month' => $pref->fiscal_year_start_month,
        ]);
    }

    public function updateNumberPreferences(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $isAuto = $request->has('is_auto_generate')
            ? $request->boolean('is_auto_generate')
            : ($request->has('isAutoGenerate') ? $request->boolean('isAutoGenerate') : true);

        $request->validate([
            'is_auto_generate'        => 'nullable|boolean',
            'isAutoGenerate'          => 'nullable|boolean',
            'prefix'                  => 'nullable|string|max:30',
            'next_number'             => 'nullable|string|max:20|regex:/^[0-9]+$/',
            'nextNumber'              => 'nullable|string|max:20|regex:/^[0-9]+$/',
            'restart_fiscal_year'     => 'nullable|boolean',
            'restartFiscalYear'       => 'nullable|boolean',
            'fiscal_year_start_month' => 'nullable|integer|min:1|max:12',
        ]);

        $pref = AccountsInvoiceNumberPreference::getOrCreateForCompany($companyId);
        $nextNumberInput = $request->input('next_number') ?? $request->input('nextNumber');
        $nextNumber = $nextNumberInput !== null ? max(1, (int) ltrim($nextNumberInput, '0') ?: 1) : $pref->next_number;

        $restartFy = $request->has('restart_fiscal_year')
            ? $request->boolean('restart_fiscal_year')
            : ($request->has('restartFiscalYear') ? $request->boolean('restartFiscalYear') : $pref->restart_fiscal_year);

        $pref->update([
            'is_auto_generate'        => $isAuto,
            'prefix'                  => $request->input('prefix', $pref->prefix) ?? AccountsInvoiceNumberPreference::DEFAULT_PREFIX,
            'next_number'             => $nextNumber,
            'restart_fiscal_year'     => $restartFy,
            'fiscal_year_start_month' => (int) $request->input('fiscal_year_start_month', $pref->fiscal_year_start_month),
            'updated_by'              => $user?->id,
        ]);

        $fresh = $pref->fresh();

        return $this->success([
            'is_auto_generate'        => $fresh->is_auto_generate,
            'prefix'                  => $fresh->prefix,
            'next_number'             => $fresh->formattedNextSequence(),
            'next_invoice_number'     => $fresh->is_auto_generate ? $fresh->formatNumber() : '',
            'restart_fiscal_year'     => $fresh->restart_fiscal_year,
            'fiscal_year_start_month' => $fresh->fiscal_year_start_month,
        ], 'Invoice number preferences updated successfully');
    }

    /**
     * Store a newly created invoice.
     */
    public function store(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $this->validateInvoiceRequest($request, $companyId);

        $customerId = $request->input('customer_id') ?? $request->input('customerId');
        $customer = AccountsCustomer::where(function ($q) use ($companyId) {
            if ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            }
        })->find($customerId);

        if (!$customer) {
            return $this->error('Selected customer not found', 404);
        }

        $invoiceDate = $this->parseDateInput($request->input('invoice_date') ?? $request->input('invoiceDate')) ?? now()->format('Y-m-d');
        $dueDate = $this->parseDateInput($request->input('due_date') ?? $request->input('dueDate'));

        $pref = AccountsInvoiceNumberPreference::getOrCreateForCompany($companyId);
        $manualNumber = trim((string) ($request->input('invoice_number') ?? $request->input('invoiceNumber') ?? ''));

        if (!$pref->is_auto_generate && $manualNumber === '') {
            return $this->error('Invoice number is required when manual numbering is enabled.', 422);
        }

        $itemsInput = $request->input('items', []);
        $currency = strtoupper($request->input('currency', $customer->base_currency ?? 'INR'));
        $discountType = $this->normalizeDiscountType($request->input('discount_type') ?? $request->input('discountType'));
        $discountValue = (float) ($request->input('discount_value') ?? $request->input('discountValue') ?? $request->input('discount') ?? 0);
        $adjustment = (float) ($request->input('adjustment', 0));

        $computed = $this->computeTotals($itemsInput, $discountType, $discountValue, $adjustment, $currency);

        $status = strtolower((string) $request->input('status', AccountsInvoice::STATUS_DRAFT));
        if (!in_array($status, AccountsInvoice::STATUSES, true)) {
            $status = AccountsInvoice::STATUS_DRAFT;
        }

        $amountPaid = $status === AccountsInvoice::STATUS_PAID
            ? $computed['total']
            : min($computed['total'], max(0, (float) $request->input('amount_paid', 0)));
        $balanceDue = round(max(0, $computed['total'] - $amountPaid), 2);

        try {
            $invoice = DB::transaction(function () use (
                $companyId,
                $user,
                $customer,
                $pref,
                $manualNumber,
                $request,
                $invoiceDate,
                $dueDate,
                $currency,
                $discountType,
                $discountValue,
                $adjustment,
                $computed,
                $amountPaid,
                $balanceDue,
                $status
            ) {
                $invoiceNumber = ($pref->is_auto_generate && ($manualNumber === '' || $manualNumber === $pref->formatNumber()))
                    ? AccountsInvoiceNumberPreference::generateAndIncrement($companyId, Carbon::parse($invoiceDate))
                    : $manualNumber;

                $invoice = AccountsInvoice::create([
                    'company_id'           => $companyId,
                    'customer_id'          => $customer->id,
                    'customer_name'        => $customer->display_name,
                    'quote_id'             => $request->input('quote_id') ?? $request->input('quoteId'),
                    'sales_order_id'       => $request->input('sales_order_id') ?? $request->input('salesOrderId'),
                    'invoice_number'       => $invoiceNumber,
                    'reference_number'     => $request->input('reference_number') ?? $request->input('referenceNumber'),
                    'subject'              => $request->input('subject'),
                    'invoice_date'         => $invoiceDate,
                    'due_date'             => $dueDate,
                    'payment_terms'        => $request->input('payment_terms') ?? $request->input('paymentTerms') ?? $customer->payment_terms ?? 'Due on receipt',
                    'currency'             => $currency,
                    'subtotal'             => $computed['subtotal'],
                    'discount_type'        => $discountType,
                    'discount_value'       => $discountValue,
                    'discount_amount'      => $computed['discount_amount'],
                    'gst_total'            => $computed['gst_total'],
                    'adjustment'           => $adjustment,
                    'total'                => $computed['total'],
                    'amount_paid'          => $amountPaid,
                    'balance_due'          => $balanceDue,
                    'status'               => $status,
                    'customer_notes'       => $request->input('customer_notes') ?? $request->input('customerNotes') ?? 'Thank you for your business.',
                    'terms_and_conditions' => $request->input('terms_and_conditions') ?? $request->input('termsAndConditions'),
                    'source'               => 'user',
                    'created_by'           => $user?->id,
                    'updated_by'           => $user?->id,
                ]);

                $this->syncInvoiceItems($invoice, $computed['items']);

                return $invoice->load(['customer', 'items']);
            });

            return $this->success($invoice, 'Invoice created successfully', 201);
        } catch (\Throwable $e) {
            return $this->error('Failed to create invoice: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Display a specific invoice with customer and line items.
     */
    public function show($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $invoice = AccountsInvoice::with(['customer.contactPersons', 'items.item', 'quote', 'salesOrder', 'creator', 'updater'])
            ->forCompany($companyId)
            ->find($id);

        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        return $this->success($invoice);
    }

    /**
     * Update an existing invoice.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $invoice = AccountsInvoice::forCompany($companyId)->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        $this->validateInvoiceRequest($request, $companyId, $invoice->id);

        $customerId = $request->input('customer_id') ?? $request->input('customerId') ?? $invoice->customer_id;
        $customer = AccountsCustomer::withTrashed()
            ->where(function ($q) use ($companyId) {
                if ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                }
            })->find($customerId);

        if (!$customer) {
            return $this->error('Selected customer not found', 404);
        }

        $invoiceDate = $this->parseDateInput($request->input('invoice_date') ?? $request->input('invoiceDate'))
            ?? $invoice->invoice_date?->format('Y-m-d');
        $dueDate = $request->has('due_date') || $request->has('dueDate')
            ? $this->parseDateInput($request->input('due_date') ?? $request->input('dueDate'))
            : $invoice->due_date?->format('Y-m-d');

        $currency = strtoupper($request->input('currency', $invoice->currency ?? 'INR'));
        $discountType = $request->has('discount_type') || $request->has('discountType')
            ? $this->normalizeDiscountType($request->input('discount_type') ?? $request->input('discountType'))
            : $invoice->discount_type;
        $discountValue = (float) ($request->input('discount_value') ?? $request->input('discountValue') ?? $request->input('discount') ?? $invoice->discount_value);
        $adjustment = $request->has('adjustment') ? (float) $request->input('adjustment') : (float) $invoice->adjustment;

        if ($request->has('items')) {
            $computed = $this->computeTotals($request->input('items', []), $discountType, $discountValue, $adjustment, $currency);
        } else {
            $subtotal = (float) $invoice->subtotal;
            $gstTotal = (float) $invoice->gst_total;
            $discountAmount = $discountType === 'percent'
                ? round($subtotal * (min(100, max(0, $discountValue)) / 100), 2)
                : round(min($subtotal, max(0, $discountValue)), 2);

            $computed = [
                'items'           => [],
                'subtotal'        => $subtotal,
                'discount_amount' => $discountAmount,
                'gst_total'       => $gstTotal,
                'total'           => round($subtotal - $discountAmount + $gstTotal + $adjustment, 2),
            ];
        }

        $status = $request->filled('status')
            ? strtolower((string) $request->input('status'))
            : $invoice->status;

        if (!in_array($status, AccountsInvoice::STATUSES, true)) {
            return $this->error('Invalid invoice status.', 422);
        }

        if (!$invoice->canTransitionTo($status)) {
            return $this->error("Cannot transition invoice status from {$invoice->status} to {$status}.", 422);
        }

        $amountPaid = $request->has('amount_paid')
            ? min($computed['total'], max(0, (float) $request->input('amount_paid')))
            : ($status === AccountsInvoice::STATUS_PAID ? $computed['total'] : (float) $invoice->amount_paid);
        $balanceDue = round(max(0, $computed['total'] - $amountPaid), 2);

        try {
            $updated = DB::transaction(function () use (
                $invoice,
                $request,
                $user,
                $customer,
                $invoiceDate,
                $dueDate,
                $currency,
                $discountType,
                $discountValue,
                $adjustment,
                $computed,
                $amountPaid,
                $balanceDue,
                $status
            ) {
                $invoice->update([
                    'customer_id'          => $customer->id,
                    'customer_name'        => $customer->display_name,
                    'invoice_number'       => trim((string) ($request->input('invoice_number') ?? $request->input('invoiceNumber') ?? $invoice->invoice_number)),
                    'reference_number'     => $request->has('reference_number') || $request->has('referenceNumber')
                        ? ($request->input('reference_number') ?? $request->input('referenceNumber'))
                        : $invoice->reference_number,
                    'subject'              => $request->has('subject') ? $request->input('subject') : $invoice->subject,
                    'invoice_date'         => $invoiceDate,
                    'due_date'             => $dueDate,
                    'payment_terms'        => $request->input('payment_terms') ?? $request->input('paymentTerms') ?? $invoice->payment_terms,
                    'currency'             => $currency,
                    'subtotal'             => $computed['subtotal'],
                    'discount_type'        => $discountType,
                    'discount_value'       => $discountValue,
                    'discount_amount'      => $computed['discount_amount'],
                    'gst_total'            => $computed['gst_total'],
                    'adjustment'           => $adjustment,
                    'total'                => $computed['total'],
                    'amount_paid'          => $amountPaid,
                    'balance_due'          => $balanceDue,
                    'status'               => $status,
                    'customer_notes'       => $request->has('customer_notes') || $request->has('customerNotes')
                        ? ($request->input('customer_notes') ?? $request->input('customerNotes'))
                        : $invoice->customer_notes,
                    'terms_and_conditions' => $request->has('terms_and_conditions') || $request->has('termsAndConditions')
                        ? ($request->input('terms_and_conditions') ?? $request->input('termsAndConditions'))
                        : $invoice->terms_and_conditions,
                    'updated_by'           => $user?->id,
                ]);

                if ($request->has('items')) {
                    $this->syncInvoiceItems($invoice, $computed['items']);
                }

                return $invoice->fresh(['customer', 'items']);
            });

            return $this->success($updated, 'Invoice updated successfully');
        } catch (\Throwable $e) {
            return $this->error('Failed to update invoice: ' . $e->getMessage(), 422);
        }
    }

    public function updateStatus(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $invoice = AccountsInvoice::forCompany($companyId)->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        $request->validate([
            'status' => ['required', 'string', Rule::in(AccountsInvoice::STATUSES)],
        ]);

        $newStatus = strtolower((string) $request->input('status'));
        if (!$invoice->canTransitionTo($newStatus)) {
            return $this->error("Cannot transition invoice status from {$invoice->status} to {$newStatus}.", 422);
        }

        $updates = [
            'status'     => $newStatus,
            'updated_by' => $user?->id,
        ];

        if ($newStatus === AccountsInvoice::STATUS_PAID) {
            $updates['amount_paid'] = $invoice->total;
            $updates['balance_due'] = 0.00;
        }

        $invoice->update($updates);

        return $this->success($invoice->fresh(['customer', 'items']), 'Invoice status updated successfully');
    }

    public function destroy($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $invoice = AccountsInvoice::forCompany($companyId)->find($id);
        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        $invoice->delete();

        return $this->success(null, 'Invoice deleted successfully');
    }

    public function downloadPdf(Request $request, $id)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        $invoice = AccountsInvoice::with(['customer', 'items'])
            ->forCompany($companyId)
            ->find($id);

        if (!$invoice) {
            return $this->error('Invoice not found', 404);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $pdf = Pdf::loadView('pdf.accounts_invoice', ['invoice' => $invoice])
            ->setPaper('a4', 'portrait');

        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '_', $invoice->invoice_number);
        return $pdf->download("invoice_{$safeNumber}.pdf");
    }

    // ── Private Helpers ────────────────────────────────────────────────────────

    private function buildFilteredQuery(Request $request, ?int $companyId)
    {
        $query = AccountsInvoice::with(['customer:id,display_name,company_name,email'])
            ->forCompany($companyId);

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('display_name', 'like', "%{$search}%")
                            ->orWhere('company_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status') && strtolower((string) $request->input('status')) !== 'any') {
            $query->where('status', strtolower((string) $request->input('status')));
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->input('customer_id'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('invoice_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('invoice_date', '<=', $request->input('date_to'));
        }

        $sort = strtolower((string) $request->input('sort', 'newest'));
        $sortBy = $request->input('sort_by');
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        if ($sortBy && in_array($sortBy, ['invoice_number', 'customer_name', 'invoice_date', 'due_date', 'total', 'balance_due', 'status', 'created_at'], true)) {
            $query->orderBy($sortBy, $sortDir);
        } else {
            match ($sort) {
                'oldest', 'oldest_first'    => $query->orderBy('invoice_date', 'asc')->orderBy('id', 'asc'),
                'highest_amount', 'highest' => $query->orderBy('total', 'desc')->orderBy('id', 'desc'),
                'lowest_amount', 'lowest'   => $query->orderBy('total', 'asc')->orderBy('id', 'asc'),
                default                     => $query->orderBy('invoice_date', 'desc')->orderBy('id', 'desc'),
            };
        }

        return $query;
    }

    private function validateInvoiceRequest(Request $request, ?int $companyId, ?int $ignoreId = null): void
    {
        $uniqueNumberRule = Rule::unique('accounts_invoices', 'invoice_number')
            ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at'));

        if ($ignoreId) {
            $uniqueNumberRule->ignore($ignoreId);
        }

        $isCreate = $ignoreId === null;

        $request->validate([
            'customer_id'          => ($isCreate ? 'required_without:customerId|' : 'nullable|') . 'integer',
            'customerId'           => 'nullable|integer',
            'invoice_number'       => ['nullable', 'string', 'max:50', $uniqueNumberRule],
            'invoiceNumber'        => ['nullable', 'string', 'max:50', $uniqueNumberRule],
            'reference_number'     => 'nullable|string|max:100',
            'referenceNumber'      => 'nullable|string|max:100',
            'subject'              => 'nullable|string|max:500',
            'invoice_date'         => 'nullable|string',
            'invoiceDate'          => 'nullable|string',
            'due_date'             => 'nullable|string',
            'dueDate'              => 'nullable|string',
            'payment_terms'        => 'nullable|string|max:100',
            'paymentTerms'         => 'nullable|string|max:100',
            'currency'             => 'nullable|string|max:20',
            'discount_type'        => 'nullable|string|max:20',
            'discountType'         => 'nullable|string|max:20',
            'discount_value'       => 'nullable|numeric|min:0',
            'discountValue'        => 'nullable|numeric|min:0',
            'discount'             => 'nullable|numeric|min:0',
            'adjustment'           => 'nullable|numeric',
            'amount_paid'          => 'nullable|numeric|min:0',
            'status'               => ['nullable', 'string', Rule::in(AccountsInvoice::STATUSES)],
            'customer_notes'       => 'nullable|string',
            'customerNotes'        => 'nullable|string',
            'terms_and_conditions' => 'nullable|string',
            'termsAndConditions'   => 'nullable|string',
            'items'                => ($isCreate ? 'required|' : 'sometimes|') . 'array|min:1',
            'items.*.item_id'      => 'nullable|integer',
            'items.*.itemId'       => 'nullable|integer',
            'items.*.item_name'    => 'required_without:items.*.itemName|string|max:255',
            'items.*.itemName'     => 'nullable|string|max:255',
            'items.*.description'  => 'nullable|string',
            'items.*.quantity'     => 'nullable|numeric|min:0.01',
            'items.*.qty'          => 'nullable|numeric|min:0.01',
            'items.*.rate'         => 'nullable|numeric|min:0',
            'items.*.currency'     => 'nullable|string|max:20',
            'items.*.gst_percent'  => 'nullable|numeric|min:0|max:100',
            'items.*.gstPercent'   => 'nullable|numeric|min:0|max:100',
        ]);
    }

    private function computeTotals(
        array $itemsInput,
        string $discountType,
        float $discountValue,
        float $adjustment,
        string $defaultCurrency
    ): array {
        $subtotal = 0.00;
        $gstTotal = 0.00;
        $normalizedItems = [];

        foreach ($itemsInput as $index => $row) {
            $qty = (float) ($row['quantity'] ?? $row['qty'] ?? 1);
            $rate = (float) ($row['rate'] ?? 0);
            $gstPercent = (float) ($row['gst_percent'] ?? $row['gstPercent'] ?? 0);
            $itemCurrency = strtoupper((string) ($row['currency'] ?? $defaultCurrency));

            $amount = round($qty * $rate, 2);
            $gstAmount = round($amount * ($gstPercent / 100), 2);

            $subtotal += $amount;
            $gstTotal += $gstAmount;

            $normalizedItems[] = [
                'item_id'     => $row['item_id'] ?? $row['itemId'] ?? null,
                'item_name'   => trim((string) ($row['item_name'] ?? $row['itemName'] ?? 'Item')),
                'description' => $row['description'] ?? null,
                'quantity'    => $qty,
                'rate'        => $rate,
                'currency'    => $itemCurrency,
                'gst_percent' => $gstPercent,
                'gst_amount'  => $gstAmount,
                'amount'      => $amount,
                'sort_order'  => $index,
            ];
        }

        $subtotal = round($subtotal, 2);
        $gstTotal = round($gstTotal, 2);

        $discountAmount = $discountType === 'percent'
            ? round($subtotal * (min(100, max(0, $discountValue)) / 100), 2)
            : round(min($subtotal, max(0, $discountValue)), 2);

        $total = round($subtotal - $discountAmount + $gstTotal + $adjustment, 2);

        return [
            'items'           => $normalizedItems,
            'subtotal'        => $subtotal,
            'discount_amount' => $discountAmount,
            'gst_total'       => $gstTotal,
            'total'           => $total,
        ];
    }

    private function syncInvoiceItems(AccountsInvoice $invoice, array $items): void
    {
        $invoice->items()->delete();
        foreach ($items as $item) {
            AccountsInvoiceItem::create(array_merge($item, ['invoice_id' => $invoice->id]));
        }
    }

    private function normalizeDiscountType(?string $type): string
    {
        $t = strtolower(trim((string) $type));
        return in_array($t, ['percent', 'percentage', '%'], true) ? 'percent' : 'fixed';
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

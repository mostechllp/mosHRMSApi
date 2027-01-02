<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsQuoteExport;
use App\Http\Controllers\Api\Admin\Accounts\Concerns\HandlesDocumentAttachments;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsQuoteImport;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoiceItem;
use App\Models\AccountsItem;
use App\Models\AccountsQuote;
use App\Models\AccountsQuoteItem;
use App\Models\AccountsQuoteNumberPreference;
use App\Models\AccountsSalesOrder;
use App\Models\AccountsSalesOrderItem;
use App\Models\AccountsSalesOrderNumberPreference;
use App\Models\AccountsTransactionNumberSetting;
use App\Mail\AccountsQuoteMail;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class QuoteApiController extends ApiController
{
    use HandlesDocumentAttachments;

    /**
     * List quotes with search, status filter, sorting, pagination, and KPI summary.
     */
    public function index(Request $request): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $query = $this->buildFilteredQuery($request, $companyId);

        $perPage = max(1, (int) $request->input('per_page', 15));
        $quotes = $query->paginate($perPage);
        $quotes->getCollection()->transform(fn (AccountsQuote $quote) => $this->appendConversionStatus($quote));

        // Single-query aggregate for the 4 KPI summary cards (+ declined/expired)
        $statusCounts = AccountsQuote::forCompany($companyId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $summary = [
            'total_quotes' => (int) $statusCounts->sum(),
            'sent'         => (int) ($statusCounts[AccountsQuote::STATUS_SENT] ?? 0),
            'accepted'     => (int) ($statusCounts[AccountsQuote::STATUS_ACCEPTED] ?? 0),
            'drafts'       => (int) ($statusCounts[AccountsQuote::STATUS_DRAFT] ?? 0),
            'declined'     => (int) ($statusCounts[AccountsQuote::STATUS_DECLINED] ?? 0),
            'expired'      => (int) ($statusCounts[AccountsQuote::STATUS_EXPIRED] ?? 0),
        ];

        $paginated = $quotes->toArray();
        $paginated['summary'] = $summary;

        return $this->success($paginated);
    }

    /**
     * Form options for creating/editing a quote:
     * active customers, active items, numbering preferences, next quote #, currencies, defaults.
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
            ->select([
                'id',
                'customer_type',
                'display_name',
                'company_name',
                'email',
                'work_phone',
                'mobile',
                'gstin_pan',
                'base_currency',
                'currencies',
                'exchange_rates',
                'payment_terms',
                'billing_attention',
                'billing_country',
                'billing_street1',
                'billing_street2',
                'billing_city',
                'billing_state',
                'billing_pin_code',
                'billing_phone',
                'shipping_attention',
                'shipping_country',
                'shipping_street1',
                'shipping_street2',
                'shipping_city',
                'shipping_state',
                'shipping_pin_code',
                'shipping_phone',
            ])
            ->get();

        $itemsQuery = AccountsItem::query()
            ->where(function ($q) use ($companyId) {
                if ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                }
            })
            ->where('status', 'active')
            ->orderBy('name');

        if ($request->filled('item_type')) {
            $itemsQuery->where('type', ucfirst(strtolower($request->item_type)));
        }

        $items = $itemsQuery->select([
            'id',
            'name',
            'type',
            'usage_unit',
            'selling_price',
            'selling_currency',
            'sales_description',
        ])->get();

        $pref = AccountsQuoteNumberPreference::getOrCreateForCompany($companyId);

        return $this->success([
            'customers'          => $customers,
            'items'              => $items,
            'next_quote_number'  => $pref->is_auto_generate ? $pref->formatNumber() : '',
            'number_preferences' => [
                'is_auto_generate'        => $pref->is_auto_generate,
                'prefix'                  => $pref->prefix,
                'next_number'             => $pref->formattedNextSequence(),
                'restart_fiscal_year'     => $pref->restart_fiscal_year,
                'fiscal_year_start_month' => $pref->fiscal_year_start_month,
            ],
            'currencies' => ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'],
            'statuses'   => AccountsQuote::STATUSES,
            'sort_options' => [
                ['value' => 'newest', 'label' => 'Newest First'],
                ['value' => 'oldest', 'label' => 'Oldest First'],
                ['value' => 'highest_amount', 'label' => 'Highest Amount'],
                ['value' => 'lowest_amount', 'label' => 'Lowest Amount'],
            ],
            'defaults' => [
                'quote_date'     => now()->format('Y-m-d'),
                'expiry_date'    => now()->addDays(30)->format('Y-m-d'),
                'currency'       => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'discount_type'  => 'fixed',
                'customer_notes' => 'Looking forward to your business.',
            ],
        ]);
    }

    /**
     * Fetch full customer details when selecting a customer on the Quote form.
     */
    public function customerDetails($customerId): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $customer = AccountsCustomer::with('contactPersons')
            ->where(function ($q) use ($companyId) {
                if ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                }
            })
            ->find($customerId);

        if (!$customer) {
            return $this->error('Customer not found', 404);
        }

        return $this->success([
            'id'               => $customer->id,
            'display_name'     => $customer->display_name,
            'company_name'     => $customer->company_name,
            'email'            => $customer->email,
            'work_phone'       => $customer->work_phone,
            'mobile'           => $customer->mobile,
            'gstin_pan'        => $customer->gstin_pan,
            'base_currency'    => $customer->base_currency,
            'currencies'       => $customer->currencies,
            'exchange_rates'   => $customer->exchange_rates,
            'payment_terms'    => $customer->payment_terms,
            'billing_address'  => $customer->billing_address,
            'shipping_address' => $customer->shipping_address,
            'contact_persons'  => $customer->contactPersons,
        ]);
    }

    /**
     * Get quote numbering preferences for the current company.
     */
    public function numberPreferences(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $pref = AccountsQuoteNumberPreference::getOrCreateForCompany($companyId);

        return $this->success([
            'is_auto_generate'        => $pref->is_auto_generate,
            'prefix'                  => $pref->prefix,
            'next_number'             => $pref->formattedNextSequence(),
            'next_quote_number'       => $pref->is_auto_generate ? $pref->formatNumber() : '',
            'restart_fiscal_year'     => $pref->restart_fiscal_year,
            'fiscal_year_start_month' => $pref->fiscal_year_start_month,
        ]);
    }

    /**
     * Update quote numbering preferences (Configure Quote Number Preferences modal).
     */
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

        $pref = AccountsQuoteNumberPreference::getOrCreateForCompany($companyId);

        $nextNumberInput = $request->input('next_number') ?? $request->input('nextNumber');
        $nextNumber = $nextNumberInput !== null ? max(1, (int) ltrim($nextNumberInput, '0') ?: 1) : $pref->next_number;

        $restartFy = $request->has('restart_fiscal_year')
            ? $request->boolean('restart_fiscal_year')
            : ($request->has('restartFiscalYear') ? $request->boolean('restartFiscalYear') : $pref->restart_fiscal_year);

        $pref->update([
            'is_auto_generate'        => $isAuto,
            'prefix'                  => $request->input('prefix', $pref->prefix) ?? AccountsQuoteNumberPreference::DEFAULT_PREFIX,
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
            'next_quote_number'       => $fresh->is_auto_generate ? $fresh->formatNumber() : '',
            'restart_fiscal_year'     => $fresh->restart_fiscal_year,
            'fiscal_year_start_month' => $fresh->fiscal_year_start_month,
        ], 'Quote number preferences updated successfully');
    }

    /**
     * Store a newly created quote.
     */
    public function store(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $this->normalizeDocumentAttachmentInput($request);
        $this->validateQuoteRequest($request, $companyId);

        $attachmentDocument = null;
        if ($request->filled('attachment_document_id')) {
            $attachmentDocument = $this->resolveAccessibleDocument((int) $request->input('attachment_document_id'), $user);
            if (!$attachmentDocument) {
                return $this->error('Selected document was not found or is not accessible.', 422);
            }
        }

        $customerId = $request->input('customer_id') ?? $request->input('customerId');
        $customer = AccountsCustomer::where(function ($q) use ($companyId) {
            if ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            }
        })->find($customerId);

        if (!$customer) {
            return $this->error('Selected customer not found', 404);
        }

        $quoteDate = $this->parseDateInput($request->input('quote_date') ?? $request->input('quoteDate')) ?? now()->format('Y-m-d');
        $expiryDate = $this->parseDateInput($request->input('expiry_date') ?? $request->input('expiryDate'));

        $pref = AccountsQuoteNumberPreference::getOrCreateForCompany($companyId);
        $manualNumber = trim((string) ($request->input('quote_number') ?? $request->input('quoteNumber') ?? ''));

        if (!$pref->is_auto_generate && $manualNumber === '') {
            return $this->error('Quote number is required when manual numbering is enabled.', 422);
        }

        $itemsInput = $request->input('items', []);
        $currency = strtoupper($request->input('currency', $customer->base_currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
        $discountType = $this->normalizeDiscountType($request->input('discount_type') ?? $request->input('discountType'));
        $discountValue = (float) ($request->input('discount_value') ?? $request->input('discountValue') ?? $request->input('discount') ?? 0);
        $adjustment = (float) ($request->input('adjustment', 0));

        $computed = $this->computeTotals($itemsInput, $discountType, $discountValue, $adjustment, $currency);

        $status = strtolower((string) $request->input('status', AccountsQuote::STATUS_DRAFT));
        if (!in_array($status, AccountsQuote::STATUSES, true)) {
            $status = AccountsQuote::STATUS_DRAFT;
        }

        try {
            $quote = DB::transaction(function () use (
                $companyId,
                $user,
                $customer,
                $pref,
                $manualNumber,
                $request,
                $quoteDate,
                $expiryDate,
                $currency,
                $discountType,
                $discountValue,
                $adjustment,
                $computed,
                $status,
                $attachmentDocument
            ) {
                $quoteNumber = ($pref->is_auto_generate && ($manualNumber === '' || $manualNumber === $pref->formatNumber()))
                    ? AccountsQuoteNumberPreference::generateAndIncrement($companyId, Carbon::parse($quoteDate))
                    : $manualNumber;

                $quote = AccountsQuote::create([
                    'company_id'           => $companyId,
                    'customer_id'          => $customer->id,
                    'customer_name'        => $customer->display_name,
                    'quote_number'         => $quoteNumber,
                    'reference_number'     => $request->input('reference_number') ?? $request->input('referenceNumber'),
                    'quote_date'           => $quoteDate,
                    'expiry_date'          => $expiryDate,
                    'currency'             => $currency,
                    'subtotal'             => $computed['subtotal'],
                    'discount_type'        => $discountType,
                    'discount_value'       => $discountValue,
                    'discount_amount'      => $computed['discount_amount'],
                    'gst_total'            => $computed['gst_total'],
                    'adjustment'           => $adjustment,
                    'total'                => $computed['total'],
                    'status'               => $status,
                    'customer_notes'       => $request->input('customer_notes') ?? $request->input('customerNotes') ?? 'Looking forward to your business.',
                    'terms_and_conditions' => $request->input('terms_and_conditions') ?? $request->input('termsAndConditions'),
                    'source'               => 'user',
                    'created_by'           => $user?->id,
                    'updated_by'           => $user?->id,
                ]);

                $this->syncQuoteItems($quote, $computed['items']);

                if ($attachmentDocument) {
                    $this->syncAttachmentDocument($quote, $attachmentDocument->id, $user?->id);
                }

                return $quote->load(['customer', 'items', 'documents']);
            });

            return $this->success($quote, 'Quote created successfully', 201);
        } catch (\Throwable $e) {
            return $this->error('Failed to create quote: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Display a specific quote with customer and line items.
     */
    public function show($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $relations = array_merge(
            ['customer.contactPersons', 'items.item', 'documents', 'creator', 'updater'],
            $this->conversionRelations()
        );

        $quote = AccountsQuote::with($relations)
            ->forCompany($companyId)
            ->find($id);

        if (!$quote) {
            return $this->error('Quote not found', 404);
        }

        return $this->success($this->appendConversionStatus($quote));
    }

    /**
     * Update an existing quote and its line items.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $quote = AccountsQuote::forCompany($companyId)->find($id);
        if (!$quote) {
            return $this->error('Quote not found', 404);
        }

        $this->normalizeDocumentAttachmentInput($request);
        $this->validateQuoteRequest($request, $companyId, $quote->id);

        $hasDocumentParam = $request->exists('attachment_document_id');
        $attachmentDocumentId = $hasDocumentParam ? ($request->input('attachment_document_id') ? (int) $request->input('attachment_document_id') : null) : null;
        if ($attachmentDocumentId !== null && !$this->resolveAccessibleDocument($attachmentDocumentId, $user)) {
            return $this->error('Selected document was not found or is not accessible.', 422);
        }

        $customerId = $request->input('customer_id') ?? $request->input('customerId') ?? $quote->customer_id;
        $customer = AccountsCustomer::withTrashed()
            ->where(function ($q) use ($companyId) {
                if ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                }
            })->find($customerId);

        if (!$customer) {
            return $this->error('Selected customer not found', 404);
        }

        $quoteDate = $this->parseDateInput($request->input('quote_date') ?? $request->input('quoteDate'))
            ?? $quote->quote_date?->format('Y-m-d');
        $expiryDate = $request->has('expiry_date') || $request->has('expiryDate')
            ? $this->parseDateInput($request->input('expiry_date') ?? $request->input('expiryDate'))
            : $quote->expiry_date?->format('Y-m-d');

        $currency = strtoupper($request->input('currency', $quote->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
        $discountType = $request->has('discount_type') || $request->has('discountType')
            ? $this->normalizeDiscountType($request->input('discount_type') ?? $request->input('discountType'))
            : $quote->discount_type;
        $discountValue = (float) ($request->input('discount_value') ?? $request->input('discountValue') ?? $request->input('discount') ?? $quote->discount_value);
        $adjustment = $request->has('adjustment') ? (float) $request->input('adjustment') : (float) $quote->adjustment;

        if ($request->has('items')) {
            $itemsInput = $request->input('items', []);
            $computed = $this->computeTotals($itemsInput, $discountType, $discountValue, $adjustment, $currency);
        } else {
            $subtotal = (float) $quote->subtotal;
            $gstTotal = (float) $quote->gst_total;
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
            : $quote->status;

        if (!in_array($status, AccountsQuote::STATUSES, true)) {
            return $this->error('Invalid quote status.', 422);
        }

        // Enforce transition rules — same as updateStatus(), even on full update
        if ($status !== $quote->status && !$quote->canTransitionTo($status)) {
            return $this->error("Cannot change quote status from '{$quote->status}' to '{$status}'.", 422);
        }

        try {
            $updated = DB::transaction(function () use (
                $quote,
                $user,
                $customer,
                $request,
                $quoteDate,
                $expiryDate,
                $currency,
                $discountType,
                $discountValue,
                $adjustment,
                $computed,
                $status,
                $hasDocumentParam,
                $attachmentDocumentId
            ) {
                $quote->update([
                    'customer_id'          => $customer->id,
                    'customer_name'        => $customer->display_name,
                    'quote_number'         => trim((string) ($request->input('quote_number') ?? $request->input('quoteNumber') ?? $quote->quote_number)),
                    'reference_number'     => $request->input('reference_number') ?? $request->input('referenceNumber') ?? $quote->reference_number,
                    'quote_date'           => $quoteDate,
                    'expiry_date'          => $expiryDate,
                    'currency'             => $currency,
                    'subtotal'             => $computed['subtotal'],
                    'discount_type'        => $discountType,
                    'discount_value'       => $discountValue,
                    'discount_amount'      => $computed['discount_amount'],
                    'gst_total'            => $computed['gst_total'],
                    'adjustment'           => $adjustment,
                    'total'                => $computed['total'],
                    'status'               => $status,
                    'customer_notes'       => $request->input('customer_notes') ?? $request->input('customerNotes') ?? $quote->customer_notes,
                    'terms_and_conditions' => $request->input('terms_and_conditions') ?? $request->input('termsAndConditions') ?? $quote->terms_and_conditions,
                    'updated_by'           => $user?->id,
                ]);

                if ($request->has('items')) {
                    $this->syncQuoteItems($quote, $computed['items']);
                }

                if ($hasDocumentParam) {
                    $this->syncAttachmentDocument($quote, $attachmentDocumentId, $user?->id, true);
                }

                return $quote->fresh(['customer', 'items', 'documents']);
            });

            return $this->success($updated, 'Quote updated successfully');
        } catch (\Throwable $e) {
            return $this->error('Failed to update quote: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Update only the quote status with transition validation.
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $quote = AccountsQuote::forCompany($companyId)->find($id);
        if (!$quote) {
            return $this->error('Quote not found', 404);
        }

        $request->validate([
            'status' => ['required', 'string', Rule::in(AccountsQuote::STATUSES)],
        ]);

        $newStatus = strtolower((string) $request->input('status'));

        if (!$quote->canTransitionTo($newStatus)) {
            return $this->error("Cannot change quote status from '{$quote->status}' to '{$newStatus}'.", 422);
        }

        $quote->update([
            'status'     => $newStatus,
            'updated_by' => $user?->id,
        ]);

        return $this->success($quote->fresh(), 'Quote status updated successfully');
    }

    /**
     * Soft delete a quote.
     */
    public function destroy($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $quote = AccountsQuote::forCompany($companyId)->find($id);
        if (!$quote) {
            return $this->error('Quote not found', 404);
        }

        $quote->delete();

        return $this->success(null, 'Quote deleted successfully');
    }

    /**
     * Download single printable Quote PDF.
     */
    public function downloadPdf(Request $request, $id)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        $quote = AccountsQuote::with(['customer', 'items'])
            ->forCompany($companyId)
            ->find($id);

        if (!$quote) {
            return $this->error('Quote not found', 404);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $pdf = Pdf::loadView('pdf.accounts_quote', ['quote' => $quote])
            ->setPaper('a4', 'portrait');

        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '_', $quote->quote_number);
        return $pdf->download("quote_{$safeNumber}.pdf");
    }

    /**
     * Convert an existing Quote into a Sales Order.
     */
    public function convertToSalesOrder(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $quote = AccountsQuote::with(['customer', 'items'])
            ->forCompany($companyId)
            ->find($id);

        if (!$quote) {
            return $this->error('Quote not found', 404);
        }

        if (in_array($quote->status, [AccountsQuote::STATUS_DECLINED, AccountsQuote::STATUS_EXPIRED], true)) {
            return $this->error('Declined or expired quotes cannot be converted to a sales order.', 422);
        }

        $existingOrder = AccountsSalesOrder::where('quote_id', $quote->id)->first();
        if ($existingOrder) {
            return $this->error(
                "This quote has already been converted to Sales Order {$existingOrder->sales_order_number}.",
                422,
                ['sales_order_id' => $existingOrder->id, 'sales_order_number' => $existingOrder->sales_order_number]
            );
        }

        $request->validate([
            'order_date'       => 'nullable|string',
            'orderDate'        => 'nullable|string',
            'shipment_date'    => 'nullable|string',
            'shipmentDate'     => 'nullable|string',
            'payment_terms'    => 'nullable|string|max:100',
            'paymentTerms'     => 'nullable|string|max:100',
            'delivery_method'  => 'nullable|string|max:150',
            'deliveryMethod'   => 'nullable|string|max:150',
            'reference_number' => 'nullable|string|max:100',
            'referenceNumber'  => 'nullable|string|max:100',
            'status'           => ['nullable', 'string', Rule::in([AccountsSalesOrder::STATUS_DRAFT, AccountsSalesOrder::STATUS_CONFIRMED])],
        ]);

        $orderDate = $this->parseDateInput($request->input('order_date') ?? $request->input('orderDate')) ?? now()->format('Y-m-d');
        $shipmentDate = $this->parseDateInput($request->input('shipment_date') ?? $request->input('shipmentDate'));
        $paymentTerms = $request->input('payment_terms') ?? $request->input('paymentTerms') ?? $quote->customer?->payment_terms ?? 'Due on receipt';
        $deliveryMethod = $request->input('delivery_method') ?? $request->input('deliveryMethod');
        $referenceNumber = $request->input('reference_number') ?? $request->input('referenceNumber') ?? $quote->reference_number;
        $soStatus = strtolower((string) $request->input('status', AccountsSalesOrder::STATUS_DRAFT));
        if (!in_array($soStatus, [AccountsSalesOrder::STATUS_DRAFT, AccountsSalesOrder::STATUS_CONFIRMED], true)) {
            $soStatus = AccountsSalesOrder::STATUS_DRAFT;
        }

        try {
            $salesOrder = DB::transaction(function () use (
                $companyId,
                $user,
                $quote,
                $orderDate,
                $shipmentDate,
                $paymentTerms,
                $deliveryMethod,
                $referenceNumber,
                $soStatus
            ) {
                $soNumber = AccountsSalesOrderNumberPreference::generateAndIncrement($companyId, Carbon::parse($orderDate));

                $salesOrder = AccountsSalesOrder::create([
                    'company_id'           => $quote->company_id ?? $companyId,
                    'customer_id'          => $quote->customer_id,
                    'customer_name'        => $quote->customer_name,
                    'quote_id'             => $quote->id,
                    'sales_order_number'   => $soNumber,
                    'reference_number'     => $referenceNumber,
                    'order_date'           => $orderDate,
                    'shipment_date'        => $shipmentDate,
                    'payment_terms'        => $paymentTerms,
                    'delivery_method'      => $deliveryMethod,
                    'currency'             => $quote->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($targetCompanyId),
                    'subtotal'             => $quote->subtotal,
                    'discount_type'        => $quote->discount_type,
                    'discount_value'       => $quote->discount_value,
                    'discount_amount'      => $quote->discount_amount,
                    'gst_total'            => $quote->gst_total,
                    'adjustment'           => $quote->adjustment,
                    'total'                => $quote->total,
                    'status'               => $soStatus,
                    'customer_notes'       => $quote->customer_notes,
                    'terms_and_conditions' => $quote->terms_and_conditions,
                    'source'               => 'quote',
                    'created_by'           => $user?->id,
                    'updated_by'           => $user?->id,
                ]);

                foreach ($quote->items as $index => $item) {
                    AccountsSalesOrderItem::create([
                        'sales_order_id' => $salesOrder->id,
                        'item_id'        => $item->item_id,
                        'item_name'      => $item->item_name,
                        'description'    => $item->description,
                        'quantity'       => $item->quantity,
                        'rate'           => $item->rate,
                        'currency'       => $item->currency,
                        'gst_percent'    => $item->gst_percent,
                        'gst_amount'     => $item->gst_amount,
                        'amount'         => $item->amount,
                        'sort_order'     => $item->sort_order ?? $index,
                    ]);
                }

                if ($quote->status !== AccountsQuote::STATUS_ACCEPTED) {
                    $quote->update([
                        'status'     => AccountsQuote::STATUS_ACCEPTED,
                        'updated_by' => $user?->id,
                    ]);
                }

                return $salesOrder->load(['customer', 'items', 'quote']);
            });

            return $this->success($salesOrder, 'Quote converted to sales order successfully', 201);
        } catch (\Throwable $e) {
            return $this->error('Failed to convert quote to sales order: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Convert an existing Quote directly into an Invoice.
     */
    public function convertToInvoice(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $quote = AccountsQuote::with(['customer', 'items'])
            ->forCompany($companyId)
            ->find($id);

        if (!$quote) {
            return $this->error('Quote not found', 404);
        }

        if (in_array($quote->status, [AccountsQuote::STATUS_DECLINED, AccountsQuote::STATUS_EXPIRED], true)) {
            return $this->error('Declined or expired quotes cannot be converted to an invoice.', 422);
        }

        $existingInvoice = AccountsInvoice::where('quote_id', $quote->id)->first();
        if ($existingInvoice) {
            return $this->error(
                "This quote has already been converted to Invoice {$existingInvoice->invoice_number}.",
                422,
                ['invoice_id' => $existingInvoice->id, 'invoice_number' => $existingInvoice->invoice_number]
            );
        }

        $request->validate([
            'invoice_date'     => 'nullable|string',
            'invoiceDate'      => 'nullable|string',
            'due_date'         => 'nullable|string',
            'dueDate'          => 'nullable|string',
            'payment_terms'    => 'nullable|string|max:100',
            'paymentTerms'     => 'nullable|string|max:100',
            'order_number'     => 'nullable|string|max:100',
            'orderNumber'      => 'nullable|string|max:100',
            'reference_number' => 'nullable|string|max:100',
            'referenceNumber'  => 'nullable|string|max:100',
            'subject'          => 'nullable|string',
            'status'           => ['nullable', 'string', Rule::in(['Draft', 'Sent', 'Unpaid', 'draft', 'sent', 'unpaid'])],
        ]);

        $invoiceDate = $this->parseDateInput($request->input('invoice_date') ?? $request->input('invoiceDate')) ?? now()->format('Y-m-d');
        $dueDate = $this->parseDateInput($request->input('due_date') ?? $request->input('dueDate'))
            ?? Carbon::parse($invoiceDate)->addDays(30)->format('Y-m-d');
        $paymentTerms = $request->input('payment_terms') ?? $request->input('paymentTerms') ?? $quote->customer?->payment_terms ?? 'Due on Receipt';
        $orderNumber = $request->input('order_number')
            ?? $request->input('orderNumber')
            ?? $request->input('reference_number')
            ?? $request->input('referenceNumber')
            ?? $quote->reference_number;
        $subject = $request->input('subject');

        $rawStatus = strtolower((string) $request->input('status', 'Draft'));
        $invoiceStatus = match ($rawStatus) {
            'sent'   => 'Sent',
            'unpaid' => 'Unpaid',
            default  => 'Draft',
        };

        $invoiceDiscountType = $quote->discount_type === 'percent' ? 'percentage' : 'amount';

        try {
            $invoice = DB::transaction(function () use (
                $companyId,
                $user,
                $quote,
                $invoiceDate,
                $dueDate,
                $paymentTerms,
                $orderNumber,
                $subject,
                $invoiceStatus,
                $invoiceDiscountType
            ) {
                $targetCompanyId = $quote->company_id ?? $companyId;
                $numberSetting = AccountsTransactionNumberSetting::forModule($targetCompanyId, 'invoice', 'INV-');
                $invoiceNumber = $numberSetting->formatNextNumber();
                $numberSetting->incrementNextNumber();

                $invoice = AccountsInvoice::create([
                    'company_id'          => $targetCompanyId,
                    'customer_id'         => $quote->customer_id,
                    'quote_id'            => $quote->id,
                    'customer_name'       => $quote->customer?->display_name ?? $quote->customer_name,
                    'customer_email'      => $quote->customer?->email,
                    'invoice_number'      => $invoiceNumber,
                    'order_number'        => $orderNumber,
                    'subject'             => $subject,
                    'invoice_date'        => $invoiceDate,
                    'due_date'            => $dueDate,
                    'payment_terms'       => $paymentTerms,
                    'accounts_receivable' => 'Accounts Receivable',
                    'status'              => $invoiceStatus,
                    'currency'            => $quote->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($targetCompanyId),
                    'subtotal'            => $quote->subtotal,
                    'discount'            => $quote->discount_value,
                    'discount_type'       => $invoiceDiscountType,
                    'discount_amount'     => $quote->discount_amount,
                    'tax_total'           => $quote->gst_total,
                    'adjustment'          => $quote->adjustment,
                    'total'               => $quote->total,
                    'amount_paid'         => 0.00,
                    'balance_due'         => $quote->total,
                    'notes'               => $quote->customer_notes,
                    'terms'               => $quote->terms_and_conditions,
                    'sent_at'             => $invoiceStatus === 'Sent' ? now() : null,
                    'created_by'          => $user?->id,
                    'updated_by'          => $user?->id,
                ]);

                foreach ($quote->items as $index => $item) {
                    AccountsInvoiceItem::create([
                        'invoice_id'  => $invoice->id,
                        'item_id'     => $item->item_id,
                        'name'        => $item->item_name,
                        'description' => $item->description,
                        'qty'         => $item->quantity,
                        'rate'        => $item->rate,
                        'currency'    => $item->currency ?? $quote->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($targetCompanyId),
                        'tax'         => $item->gst_percent,
                        'tax_amount'  => $item->gst_amount,
                        'amount'      => $item->amount,
                        'sort_order'  => $item->sort_order ?? $index,
                    ]);
                }

                if ($quote->status !== AccountsQuote::STATUS_ACCEPTED) {
                    $quote->update([
                        'status'     => AccountsQuote::STATUS_ACCEPTED,
                        'updated_by' => $user?->id,
                    ]);
                }

                return $invoice->load(['customer', 'items', 'quote']);
            });

            return $this->success($invoice, 'Quote converted to invoice successfully', 201);
        } catch (\Throwable $e) {
            return $this->error('Failed to convert quote to invoice: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Get pre-filled email metadata for sending a Quote.
     */
    public function emailPreview($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $quote = AccountsQuote::with('customer')
            ->forCompany($companyId)
            ->find($id);

        if (!$quote) {
            return $this->error('Quote not found', 404);
        }

        $quoteNumber = $quote->quote_number ?? ('#' . $quote->id);
        $customerName = $quote->customer?->display_name ?? $quote->customer_name;
        $toEmail = $quote->customer?->email ?? '';
        $dateFormatted = $quote->quote_date ? $quote->quote_date->format('d/m/Y') : now()->format('d/m/Y');
        $expiryFormatted = $quote->expiry_date ? $quote->expiry_date->format('d/m/Y') : null;

        $subject = "Quote {$quoteNumber}";
        $message = "Dear {$customerName},\n\n"
            . "Please find attached our quote {$quoteNumber} dated {$dateFormatted}.\n\n"
            . ($expiryFormatted ? "This quote is valid until {$expiryFormatted}.\n\n" : '')
            . "Kindly review and let us know if you have any questions.";

        return $this->success([
            'to'            => $toEmail,
            'cc'            => '',
            'subject'       => $subject,
            'message'       => $message,
            'attach_pdf'    => true,
            'quote_number'  => $quoteNumber,
            'customer_name' => $customerName,
            'quote_date'    => $dateFormatted,
            'expiry_date'   => $expiryFormatted,
        ]);
    }

    /**
     * Send Quote as email (with optional PDF attachment) and mark draft quotes as sent.
     */
    public function sendEmail(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $quote = AccountsQuote::with(['customer', 'items'])
            ->forCompany($companyId)
            ->find($id);

        if (!$quote) {
            return $this->error('Quote not found', 404);
        }

        $request->validate([
            'to'         => 'required',
            'cc'         => 'nullable',
            'subject'    => 'required|string|max:255',
            'message'    => 'required|string',
            'attach_pdf' => 'nullable',
        ]);

        $toEmails = $this->normalizeEmailList($request->input('to'));
        $ccEmails = $this->normalizeEmailList($request->input('cc'));

        if (empty($toEmails)) {
            return $this->error('Please provide at least one valid recipient email address (TO).', 422);
        }

        $attachPdf = filter_var($request->input('attach_pdf', true), FILTER_VALIDATE_BOOLEAN);
        $pdfContent = null;
        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '_', $quote->quote_number ?? (string) $quote->id);
        $pdfFilename = "Quote_{$safeNumber}.pdf";

        if ($attachPdf) {
            $pdf = Pdf::loadView('pdf.accounts_quote', ['quote' => $quote])
                ->setPaper('a4', 'portrait');
            $pdfContent = $pdf->output();
        }

        try {
            $mail = Mail::to($toEmails);
            if (!empty($ccEmails)) {
                $mail->cc($ccEmails);
            }

            $mail->send(new AccountsQuoteMail(
                $quote,
                (string) $request->input('subject'),
                (string) $request->input('message'),
                $pdfContent,
                $pdfFilename
            ));

            if ($quote->status === AccountsQuote::STATUS_DRAFT) {
                $quote->update([
                    'status'     => AccountsQuote::STATUS_SENT,
                    'updated_by' => $user?->id,
                ]);
            }

            return $this->success([
                'quote_id'     => $quote->id,
                'quote_number' => $quote->quote_number,
                'status'       => $quote->status,
                'to'           => $toEmails,
                'cc'           => $ccEmails,
            ], 'Quote email sent successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to send quote email: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Unified Export for Quotes list (xlsx, csv, pdf).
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
     * Export Quotes list to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        $quotes = $this->buildFilteredQuery($request, $companyId)->get();
        $rows = $this->prepareExportRows($quotes);
        $filename = 'accounts_quotes_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsQuoteExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsQuoteExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Quotes list to PDF (supports dynamic columns[]).
     */
    public function exportPdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $quotes = $this->buildFilteredQuery($request, $companyId)->get();
        $requestedColumns = $request->input('columns');

        if (!empty($requestedColumns) && is_array($requestedColumns)) {
            [$headings, $rows] = $this->prepareCustomPdfRows($quotes, $requestedColumns);
        } else {
            $export = new AccountsQuoteExport($this->prepareExportRows($quotes));
            $headings = $export->headings();
            $rows = $export->array();
        }

        $filename = 'accounts_quotes_' . now()->format('YmdHis') . '.pdf';

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data'     => $rows,
            'headings' => $headings,
            'title'    => 'Accounts Quotes Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    /**
     * Import Quotes from Excel/CSV.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsQuoteImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            $importedCount = $importer->getImportedCount();
            $skippedCount = $importer->getSkippedCount();
            $errors = $importer->getErrors();

            if ($importedCount === 0) {
                $message = $skippedCount > 0
                    ? 'No quotes were imported. All rows were skipped.'
                    : 'No quote rows found in the uploaded file.';

                return $this->error($message, 422, [
                    'imported_count' => $importedCount,
                    'skipped_count'  => $skippedCount,
                    'errors'         => $errors,
                ]);
            }

            $message = $skippedCount > 0
                ? "Imported {$importedCount} quote(s); {$skippedCount} row(s) skipped."
                : 'Quotes imported successfully.';

            return $this->success([
                'imported_count' => $importedCount,
                'skipped_count'  => $skippedCount,
                'errors'         => $errors,
            ], $message);
        } catch (\Throwable $e) {
            return $this->error('Failed to import quotes: ' . $e->getMessage(), 422);
        }
    }

    // ── Private Helpers ────────────────────────────────────────────────────────

    private function buildFilteredQuery(Request $request, ?int $companyId)
    {
        $relations = array_merge(
            ['customer:id,display_name,company_name,email', 'documents'],
            $this->conversionRelations()
        );

        $query = AccountsQuote::with($relations)
            ->forCompany($companyId);

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('quote_number', 'like', "%{$search}%")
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
            $query->whereDate('quote_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('quote_date', '<=', $request->input('date_to'));
        }

        $sort = strtolower((string) $request->input('sort', 'newest'));
        $sortBy = $request->input('sort_by');
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        if ($sortBy && in_array($sortBy, ['quote_number', 'customer_name', 'quote_date', 'expiry_date', 'total', 'status', 'created_at'], true)) {
            $query->orderBy($sortBy, $sortDir);
        } else {
            match ($sort) {
                'oldest', 'oldest_first'       => $query->orderBy('quote_date', 'asc')->orderBy('id', 'asc'),
                'highest_amount', 'highest'    => $query->orderBy('total', 'desc')->orderBy('id', 'desc'),
                'lowest_amount', 'lowest'      => $query->orderBy('total', 'asc')->orderBy('id', 'asc'),
                default                        => $query->orderBy('quote_date', 'desc')->orderBy('id', 'desc'),
            };
        }

        return $query;
    }

    private function validateQuoteRequest(Request $request, ?int $companyId, ?int $ignoreId = null): void
    {
        $uniqueNumberRule = Rule::unique('accounts_quotes', 'quote_number')
            ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at'));

        if ($ignoreId) {
            $uniqueNumberRule->ignore($ignoreId);
        }

        $isCreate = $ignoreId === null;

        $request->validate([
            'customer_id'          => ($isCreate ? 'required_without:customerId|' : 'nullable|') . 'integer',
            'customerId'           => 'nullable|integer',
            'quote_number'         => ['nullable', 'string', 'max:50', $uniqueNumberRule],
            'quoteNumber'          => ['nullable', 'string', 'max:50', $uniqueNumberRule],
            'reference_number'     => 'nullable|string|max:100',
            'referenceNumber'      => 'nullable|string|max:100',
            'quote_date'           => 'nullable|string',
            'quoteDate'            => 'nullable|string',
            'expiry_date'          => 'nullable|string',
            'expiryDate'           => 'nullable|string',
            'currency'             => 'nullable|string|max:20',
            'discount_type'        => 'nullable|string|max:20',
            'discountType'         => 'nullable|string|max:20',
            'discount_value'       => 'nullable|numeric|min:0',
            'discountValue'        => 'nullable|numeric|min:0',
            'discount'             => 'nullable|numeric|min:0',
            'adjustment'           => 'nullable|numeric', // Signed: allows positive and negative adjustments
            'status'               => ['nullable', 'string', Rule::in(AccountsQuote::STATUSES)],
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
            'attachment_document_id' => 'nullable|integer|exists:accounts_documents,id',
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

    private function syncQuoteItems(AccountsQuote $quote, array $items): void
    {
        $quote->items()->delete();
        foreach ($items as $item) {
            AccountsQuoteItem::create(array_merge($item, ['quote_id' => $quote->id]));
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
            // Support DD/MM/YYYY as shown in UI (e.g. 30/11/2026) and YYYY-MM-DD
            if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', trim($date))) {
                return Carbon::createFromFormat('d/m/Y', trim($date))->format('Y-m-d');
            }
            return Carbon::parse($date)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function prepareExportRows($quotes): array
    {
        $rows = [];
        foreach ($quotes as $q) {
            $rows[] = [
                $q->quote_number,
                $q->customer?->display_name ?? $q->customer_name,
                $q->reference_number ?? '-',
                $q->quote_date ? $q->quote_date->format('Y-m-d') : '-',
                $q->expiry_date ? $q->expiry_date->format('Y-m-d') : '-',
                $q->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                number_format((float) $q->subtotal, 2),
                number_format((float) $q->discount_amount, 2),
                number_format((float) $q->gst_total, 2),
                number_format((float) $q->adjustment, 2),
                number_format((float) $q->total, 2),
                ucfirst($q->status ?? 'draft'),
                $q->customer_notes ?? '',
                $q->terms_and_conditions ?? '',
            ];
        }
        return $rows;
    }

    private function prepareCustomPdfRows($quotes, array $requestedColumns): array
    {
        $headings = [];
        $columnKeys = [];

        foreach ($requestedColumns as $col) {
            $colName = trim((string) $col);
            if ($colName === '') {
                continue;
            }
            $headings[] = $colName;
            $columnKeys[] = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $colName));
        }

        if (empty($headings)) {
            $export = new AccountsQuoteExport($this->prepareExportRows($quotes));
            return [$export->headings(), $export->array()];
        }

        $rows = [];
        foreach ($quotes as $q) {
            $currency = strtoupper($q->currency ?? \App\Models\RegionalSetting::getDefaultCurrency());
            $row = [];
            foreach ($columnKeys as $normKey) {
                $row[] = match ($normKey) {
                    'quote', 'quotenumber', 'quoteno', 'number' => $q->quote_number,
                    'customer', 'customername'                 => $q->customer?->display_name ?? $q->customer_name,
                    'reference', 'referencenumber', 'ref'      => $q->reference_number ?? '-',
                    'date', 'quotedate'                        => $q->quote_date ? $q->quote_date->format('Y-m-d') : '-',
                    'expiry', 'expirydate'                     => $q->expiry_date ? $q->expiry_date->format('Y-m-d') : '-',
                    'currency'                                 => $currency,
                    'subtotal'                                 => $currency . ' ' . number_format((float) $q->subtotal, 2),
                    'discount', 'discountamount'               => $currency . ' ' . number_format((float) $q->discount_amount, 2),
                    'gst', 'gsttotal', 'vat', 'vattotal'         => $currency . ' ' . number_format((float) $q->gst_total, 2),
                    'adjustment'                               => $currency . ' ' . number_format((float) $q->adjustment, 2),
                    'amount', 'total', 'totalprice'            => $currency . ' ' . number_format((float) $q->total, 2),
                    'status'                                   => ucfirst($q->status ?? 'draft'),
                    'notes', 'customernotes'                   => $q->customer_notes ?? '',
                    'terms', 'termsandconditions'              => $q->terms_and_conditions ?? '',
                    default                                    => $q->{$normKey} ?? ($q->getAttribute($normKey) ?? '-')
                };
            }
            $rows[] = $row;
        }

        return [$headings, $rows];
    }

    private function conversionRelations(): array
    {
        $relations = [];

        if (Schema::hasColumn('accounts_sales_orders', 'quote_id')) {
            $relations[] = 'salesOrders:id,quote_id,sales_order_number';
        }

        if (Schema::hasColumn('accounts_invoices', 'quote_id')) {
            $relations[] = 'invoices:id,quote_id,invoice_number';
        }

        return $relations;
    }

    private function appendConversionStatus(AccountsQuote $quote): AccountsQuote
    {
        $salesOrder = $quote->relationLoaded('salesOrders') ? $quote->salesOrders->first() : null;
        $invoice = $quote->relationLoaded('invoices') ? $quote->invoices->first() : null;

        $quote->setAttribute('is_converted_to_sales_order', $salesOrder !== null);
        $quote->setAttribute('sales_order_id', $salesOrder?->id);
        $quote->setAttribute('sales_order_number', $salesOrder?->sales_order_number);

        $quote->setAttribute('is_converted_to_invoice', $invoice !== null);
        $quote->setAttribute('invoice_id', $invoice?->id);
        $quote->setAttribute('invoice_number', $invoice?->invoice_number);

        $quote->makeHidden(['salesOrders', 'invoices']);

        return $quote;
    }

    private function normalizeEmailList($input): array
    {
        if (empty($input)) {
            return [];
        }

        $items = is_array($input) ? $input : preg_split('/[,;\s]+/', (string) $input);
        $valid = [];

        foreach ($items as $email) {
            $trimmed = trim((string) $email);
            if ($trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
                $valid[] = $trimmed;
            }
        }

        return array_values(array_unique($valid));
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

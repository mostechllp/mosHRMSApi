<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsPurchaseOrderExport;
use App\Http\Controllers\Api\Admin\Accounts\Concerns\HandlesDocumentAttachments;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsPurchaseOrderImport;
use App\Mail\AccountsPurchaseOrderMail;
use App\Models\AccountsBill;
use App\Models\AccountsItem;
use App\Models\AccountsPurchaseOrder;
use App\Models\AccountsPurchaseOrderAttachment;
use App\Models\AccountsTransactionNumberSetting;
use App\Models\AccountsVendor;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class PurchaseOrderApiController extends ApiController
{
    use HandlesDocumentAttachments;

    private const VALID_STATUSES = [
        'Draft',
        'Issued',
        'Received',
        'Billed',
        'Closed',
        'Cancelled',
    ];

    private const PAYMENT_TERMS = [
        'Due on receipt',
        'Net 15',
        'Net 30',
        'Net 45',
        'Net 60',
    ];

    private const SHIPMENT_PREFERENCES = [
        'Courier',
        'Standard Shipping',
        'Express Shipping',
        'Air Freight',
        'Sea Freight',
        'Road Transport',
        'Self Pickup',
    ];

    private const CURRENCIES = [
        'INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY',
    ];

    private const EXPENSE_ACCOUNTS = [
        'Cost of Goods Sold',
        'Advertising and Marketing',
        'Automobile Expense',
        'Bad Debt',
        'Bank Fees and Charges',
        'Consultant Expense',
        'Contract Assets',
        'Credit Card Charges',
        'Depreciation Expense',
        'IT and Internet Expenses',
        'Janitorial Expense',
        'Lodging',
        'Meals and Entertainment',
        'Office Supplies',
        'Other Expenses',
        'Postage',
        'Printing and Stationery',
        'Rent Expense',
        'Repairs and Maintenance',
        'Salaries and Employee Wages',
        'Telephone Expense',
        'Travel Expense',
    ];

    /**
     * List purchase orders with search, status filter, vendor filter, sorting & summary counts.
     */
    public function index(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $query = $this->buildFilteredQuery($request);

        $perPage = max(1, (int) $request->input('per_page', 15));
        $orders = $query->paginate($perPage);
        $orders->getCollection()->transform(fn (AccountsPurchaseOrder $po) => $this->appendBillingMetadata($po));

        $countsQuery = AccountsPurchaseOrder::query();
        $this->scopeCompany($countsQuery, $user);
        $statusCounts = $countsQuery->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $paginated = $orders->toArray();
        $paginated['summary'] = [
            'total_orders' => (int) $statusCounts->sum(),
            'draft'        => (int) ($statusCounts['Draft'] ?? 0),
            'issued'       => (int) ($statusCounts['Issued'] ?? 0),
            'received'     => (int) ($statusCounts['Received'] ?? 0),
            'billed'       => (int) ($statusCounts['Billed'] ?? 0),
            'closed'       => (int) ($statusCounts['Closed'] ?? 0),
            'cancelled'    => (int) ($statusCounts['Cancelled'] ?? 0),
        ];

        return $this->success($paginated);
    }

    /**
     * Form dropdown options and auto-number preview for Create / Edit Purchase Order UI.
     */
    public function formOptions(): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $vendors = AccountsVendor::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status'))
            ->select('id', 'name', 'display_name', 'company_name', 'email', 'work_phone', 'phone', 'country', 'currency', 'payment_terms')
            ->orderBy('name')
            ->get();

        $items = AccountsItem::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('status', 'active')
            ->select('id', 'name', 'type', 'usage_unit', 'cost_price', 'cost_currency', 'purchase_description', 'purchase_account', 'preferred_vendor_id')
            ->orderBy('name')
            ->get();

        $numberSetting = AccountsTransactionNumberSetting::forModule($companyId, 'purchase_order', 'PO-');

        return $this->success([
            'vendors'              => $vendors,
            'items'                => $items,
            'accounts'             => self::EXPENSE_ACCOUNTS,
            'payment_terms'        => self::PAYMENT_TERMS,
            'shipment_preferences' => self::SHIPMENT_PREFERENCES,
            'currencies'           => self::CURRENCIES,
            'statuses'             => self::VALID_STATUSES,
            'tax_types'            => ['TDS', 'TCS'],
            'taxes'                => [
                ['name' => 'TDS 1% (Contractor - Individual)', 'type' => 'TDS', 'rate' => 1],
                ['name' => 'TDS 2% (Contractor - Company)', 'type' => 'TDS', 'rate' => 2],
                ['name' => 'TDS 5% (Commission / Brokerage)', 'type' => 'TDS', 'rate' => 5],
                ['name' => 'TDS 10% (Professional Fees)', 'type' => 'TDS', 'rate' => 10],
                ['name' => 'TCS 0.1% (Sale of Goods)', 'type' => 'TCS', 'rate' => 0.1],
                ['name' => 'TCS 1% (Standard)', 'type' => 'TCS', 'rate' => 1],
                ['name' => 'GST 5%', 'type' => 'TCS', 'rate' => 5],
                ['name' => 'GST 12%', 'type' => 'TCS', 'rate' => 12],
                ['name' => 'GST 18%', 'type' => 'TCS', 'rate' => 18],
                ['name' => 'GST 28%', 'type' => 'TCS', 'rate' => 28],
            ],
            'number_settings'      => $numberSetting,
            'next_po_number'       => $numberSetting->auto_generate ? $numberSetting->formatNextNumber() : '',
            'default_terms'        => 'Payment is due immediately upon receipt.',
        ]);
    }

    /**
     * Store a newly created purchase order with multiple items and optional attachments.
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $request->validate([
            'vendor_id'           => 'nullable|exists:accounts_vendors,id',
            'vendor_name'         => 'required_without:vendor_id|string|max:255',
            'vendor_email'        => 'nullable|email|max:255',
            'delivery_address'    => 'required|string',
            'po_number'           => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('accounts_purchase_orders', 'po_number')
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at')),
            ],
            'reference_number'    => 'nullable|string|max:100',
            'po_date'             => 'required|date',
            'delivery_date'       => 'nullable|date|after_or_equal:po_date',
            'payment_terms'       => 'nullable|string|max:100',
            'shipment_preference' => 'nullable|string|max:150',
            'status'              => ['nullable', Rule::in(self::VALID_STATUSES)],
            'currency'            => 'nullable|string|max:20',
            'discount'            => 'nullable|numeric|min:0',
            'discount_type'       => ['nullable', Rule::in(['percentage', 'amount'])],
            'tax_type'            => ['nullable', Rule::in(['TDS', 'TCS'])],
            'tax_name'            => 'nullable|string|max:100',
            'tax_rate'            => 'nullable|numeric|min:0|max:100',
            'adjustment'          => 'nullable|numeric',
            'notes'               => 'nullable|string',
            'terms'               => 'nullable|string',
            'items'               => 'required|array|min:1',
            'items.*.item_id'     => 'nullable|exists:accounts_items,id',
            'items.*.name'        => 'required|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.account'     => 'nullable|string|max:150',
            'items.*.qty'         => 'required|numeric|min:0.01',
            'items.*.rate'        => 'required|numeric|min:0',
            'items.*.discount'    => 'nullable|numeric|min:0|max:100',
            'items.*.currency'    => 'nullable|string|max:20',
            'items.*.tax'         => 'nullable|numeric|min:0|max:100',
            'attachments'         => 'nullable|array|max:10',
            'attachments.*'       => 'file|max:10240',
            'attachment_document_id' => 'nullable|integer|exists:accounts_documents,id',
        ]);

        $attachmentDocument = null;
        if (!empty($validated['attachment_document_id'])) {
            $attachmentDocument = $this->resolveAccessibleDocument((int) $validated['attachment_document_id'], $user);
            if (!$attachmentDocument) {
                return $this->error('Selected document was not found or is not accessible.', 422);
            }
        }

        $po = DB::transaction(function () use ($request, $validated, $user, $companyId, $attachmentDocument) {
            $numberSetting = AccountsTransactionNumberSetting::forModule($companyId, 'purchase_order', 'PO-');
            $poNumber = $validated['po_number'] ?? $numberSetting->formatNextNumber();

            $vendorData = $this->resolveVendor($validated, $companyId);
            $totals = $this->calculateTotals(
                $validated['items'],
                (float) ($validated['discount'] ?? 0),
                $validated['discount_type'] ?? 'percentage',
                $validated['tax_type'] ?? null,
                (float) ($validated['tax_rate'] ?? 0),
                (float) ($validated['adjustment'] ?? 0)
            );

            $primaryCurrency = strtoupper((string) ($validated['currency'] ?? ($validated['items'][0]['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId))));

            $po = AccountsPurchaseOrder::create([
                'company_id'          => $companyId,
                'vendor_id'           => $vendorData['vendor_id'],
                'vendor_name'         => $vendorData['vendor_name'],
                'vendor_email'        => $vendorData['vendor_email'],
                'delivery_address'    => $validated['delivery_address'],
                'po_number'           => $poNumber,
                'reference_number'    => $validated['reference_number'] ?? null,
                'po_date'             => Carbon::parse($validated['po_date'])->format('Y-m-d'),
                'delivery_date'       => !empty($validated['delivery_date']) ? Carbon::parse($validated['delivery_date'])->format('Y-m-d') : null,
                'payment_terms'       => $validated['payment_terms'] ?? 'Due on receipt',
                'shipment_preference' => $validated['shipment_preference'] ?? null,
                'status'              => $validated['status'] ?? 'Draft',
                'currency'            => $primaryCurrency,
                'source'              => 'user',
                'subtotal'            => $totals['subtotal'],
                'discount'            => (float) ($validated['discount'] ?? 0),
                'discount_type'       => $validated['discount_type'] ?? 'percentage',
                'discount_amount'     => $totals['discount_amount'],
                'tax_type'            => $validated['tax_type'] ?? null,
                'tax_name'            => $validated['tax_name'] ?? null,
                'tax_rate'            => (float) ($validated['tax_rate'] ?? 0),
                'tax_total'           => $totals['tax_total'],
                'adjustment'          => (float) ($validated['adjustment'] ?? 0),
                'total'               => $totals['total'],
                'notes'               => $validated['notes'] ?? null,
                'terms'               => $validated['terms'] ?? 'Payment is due immediately upon receipt.',
                'created_by'          => $user?->id,
                'updated_by'          => $user?->id,
            ]);

            $this->syncLineItems($po, $totals['items']);
            $this->storeAttachments($request, $po, $user?->id);
            if ($attachmentDocument) {
                $this->syncAttachmentDocument($po, $attachmentDocument->id, $user?->id);
            }

            if ($numberSetting->auto_generate && $poNumber === $numberSetting->formatNextNumber()) {
                $numberSetting->incrementNextNumber();
            }

            return $po->load(['items', 'attachments', 'documents', 'vendor']);
        });

        return $this->success($po, 'Purchase order created successfully', 201);
    }

    /**
     * Show a single purchase order with items, attachments, and vendor details.
     */
    public function show($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsPurchaseOrder::with([
            'items.item',
            'items.billItems',
            'bills:id,purchase_order_id,bill_number',
            'attachments',
            'documents',
            'vendor',
            'creator:id,username,email',
            'updater:id,username,email',
        ]);
        $this->scopeCompany($query, $user);

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        return $this->success($this->appendBillingMetadata($po));
    }

    /**
     * Update an existing purchase order and re-sync multiple line items.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $query = AccountsPurchaseOrder::query();
        $this->scopeCompany($query, $user);

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        $this->normalizeRequestInputs($request);

        $validated = $request->validate([
            'vendor_id'           => 'nullable|exists:accounts_vendors,id',
            'vendor_name'         => 'nullable|string|max:255',
            'vendor_email'        => 'nullable|email|max:255',
            'delivery_address'    => 'nullable|string',
            'po_number'           => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('accounts_purchase_orders', 'po_number')
                    ->ignore($po->id)
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at')),
            ],
            'reference_number'    => 'nullable|string|max:100',
            'po_date'             => 'nullable|date',
            'delivery_date'       => 'nullable|date',
            'payment_terms'       => 'nullable|string|max:100',
            'shipment_preference' => 'nullable|string|max:150',
            'status'              => ['nullable', Rule::in(self::VALID_STATUSES)],
            'currency'            => 'nullable|string|max:20',
            'discount'            => 'nullable|numeric|min:0',
            'discount_type'       => ['nullable', Rule::in(['percentage', 'amount'])],
            'tax_type'            => ['nullable', Rule::in(['TDS', 'TCS'])],
            'tax_name'            => 'nullable|string|max:100',
            'tax_rate'            => 'nullable|numeric|min:0|max:100',
            'adjustment'          => 'nullable|numeric',
            'notes'               => 'nullable|string',
            'terms'               => 'nullable|string',
            'items'               => 'nullable|array|min:1',
            'items.*.item_id'     => 'nullable|exists:accounts_items,id',
            'items.*.name'        => 'required_with:items|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.account'     => 'nullable|string|max:150',
            'items.*.qty'         => 'required_with:items|numeric|min:0.01',
            'items.*.rate'        => 'required_with:items|numeric|min:0',
            'items.*.discount'    => 'nullable|numeric|min:0|max:100',
            'items.*.currency'    => 'nullable|string|max:20',
            'items.*.tax'         => 'nullable|numeric|min:0|max:100',
            'attachments'         => 'nullable|array|max:10',
            'attachments.*'       => 'file|max:10240',
            'attachment_document_id' => 'nullable|integer|exists:accounts_documents,id',
        ]);

        $hasDocumentParam = array_key_exists('attachment_document_id', $validated);
        $attachmentDocumentId = $hasDocumentParam ? ($validated['attachment_document_id'] ? (int) $validated['attachment_document_id'] : null) : null;
        if ($attachmentDocumentId !== null && !$this->resolveAccessibleDocument($attachmentDocumentId, $user)) {
            return $this->error('Selected document was not found or is not accessible.', 422);
        }

        $updatedPo = DB::transaction(function () use ($request, $validated, $po, $user, $companyId, $hasDocumentParam, $attachmentDocumentId) {
            $vendorData = $this->resolveVendor($validated, $companyId, $po);

            $itemsInput = $validated['items'] ?? $po->items->map(fn ($i) => $i->toArray())->toArray();
            $discount = array_key_exists('discount', $validated) ? (float) $validated['discount'] : (float) $po->discount;
            $discountType = $validated['discount_type'] ?? $po->discount_type ?? 'percentage';
            $taxType = array_key_exists('tax_type', $validated) ? $validated['tax_type'] : $po->tax_type;
            $taxRate = array_key_exists('tax_rate', $validated) ? (float) $validated['tax_rate'] : (float) $po->tax_rate;
            $adjustment = array_key_exists('adjustment', $validated) ? (float) $validated['adjustment'] : (float) $po->adjustment;

            $totals = $this->calculateTotals($itemsInput, $discount, $discountType, $taxType, $taxRate, $adjustment);

            $po->update([
                'vendor_id'           => $vendorData['vendor_id'],
                'vendor_name'         => $vendorData['vendor_name'],
                'vendor_email'        => $vendorData['vendor_email'],
                'delivery_address'    => $validated['delivery_address'] ?? $po->delivery_address,
                'po_number'           => $validated['po_number'] ?? $po->po_number,
                'reference_number'    => array_key_exists('reference_number', $validated) ? $validated['reference_number'] : $po->reference_number,
                'po_date'             => !empty($validated['po_date']) ? Carbon::parse($validated['po_date'])->format('Y-m-d') : $po->po_date,
                'delivery_date'       => array_key_exists('delivery_date', $validated)
                    ? (!empty($validated['delivery_date']) ? Carbon::parse($validated['delivery_date'])->format('Y-m-d') : null)
                    : $po->delivery_date,
                'payment_terms'       => $validated['payment_terms'] ?? $po->payment_terms,
                'shipment_preference' => array_key_exists('shipment_preference', $validated) ? $validated['shipment_preference'] : $po->shipment_preference,
                'status'              => $validated['status'] ?? $po->status,
                'currency'            => strtoupper((string) ($validated['currency'] ?? $po->currency)),
                'subtotal'            => $totals['subtotal'],
                'discount'            => $discount,
                'discount_type'       => $discountType,
                'discount_amount'     => $totals['discount_amount'],
                'tax_type'            => $taxType,
                'tax_name'            => array_key_exists('tax_name', $validated) ? $validated['tax_name'] : $po->tax_name,
                'tax_rate'            => $taxRate,
                'tax_total'           => $totals['tax_total'],
                'adjustment'          => $adjustment,
                'total'               => $totals['total'],
                'notes'               => array_key_exists('notes', $validated) ? $validated['notes'] : $po->notes,
                'terms'               => array_key_exists('terms', $validated) ? $validated['terms'] : $po->terms,
                'updated_by'          => $user?->id,
            ]);

            if (array_key_exists('items', $validated)) {
                $this->syncLineItems($po, $totals['items']);
            }

            $this->storeAttachments($request, $po, $user?->id);
            if ($hasDocumentParam) {
                $this->syncAttachmentDocument($po, $attachmentDocumentId, $user?->id, true);
            }

            return $po->fresh(['items', 'attachments', 'documents', 'vendor']);
        });

        return $this->success($updatedPo, 'Purchase order updated successfully');
    }

    /**
     * Soft delete the specified purchase order.
     */
    public function destroy($id): JsonResponse
    {
        $query = AccountsPurchaseOrder::query();
        $this->scopeCompany($query, auth('api')->user());

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        $po->delete();
        return $this->success(null, 'Purchase order deleted successfully');
    }

    /**
     * Update purchase order status (Draft, Issued, Received, Billed, Closed, Cancelled).
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsPurchaseOrder::query();
        $this->scopeCompany($query, $user);

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(self::VALID_STATUSES)],
        ]);

        $po->update([
            'status'     => $validated['status'],
            'updated_by' => $user?->id,
        ]);

        return $this->success($po->fresh(), 'Purchase order status updated successfully');
    }

    /**
     * Convert a Purchase Order into a Bill.
     */
    public function convertToBill($id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $query = AccountsPurchaseOrder::with(['items.billItems', 'vendor']);
        $this->scopeCompany($query, $user);

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        $remainingItems = $po->items->map(function ($item) {
            $billedQty = (float) $item->billItems->sum('qty');
            $remainingQty = max(0.0, (float) $item->qty - $billedQty);
            return ['item' => $item, 'remaining_qty' => $remainingQty];
        })->filter(fn ($entry) => $entry['remaining_qty'] > 0.0001)->values();

        if ($remainingItems->isEmpty()) {
            return $this->error('Purchase order is already fully billed', 422);
        }

        $bill = DB::transaction(function () use ($po, $remainingItems, $user, $companyId) {
            $billSetting = AccountsTransactionNumberSetting::forModule($companyId, 'bill', 'BILL-');
            $billNumber = $billSetting->formatNextNumber();

            $subtotal = 0.0;
            $lineTaxTotal = 0.0;
            $preparedItems = [];

            foreach ($remainingItems as $idx => $entry) {
                $item = $entry['item'];
                $qty = round($entry['remaining_qty'], 2);
                $rate = (float) $item->rate;
                $itemDiscountPct = (float) $item->discount;
                $taxPct = (float) $item->tax;

                $lineAmount = round($qty * $rate * (1 - ($itemDiscountPct / 100)), 2);
                $lineTax = round($lineAmount * ($taxPct / 100), 2);
                $subtotal += $lineAmount;
                $lineTaxTotal += $lineTax;

                $preparedItems[] = [
                    'item_id'                => $item->item_id,
                    'purchase_order_item_id' => $item->id,
                    'name'                   => $item->name,
                    'description'            => $item->description,
                    'account'                => $item->account ?? 'Cost of Goods Sold',
                    'qty'                    => $qty,
                    'rate'                   => $rate,
                    'discount'               => $itemDiscountPct,
                    'currency'               => $item->currency,
                    'tax'                    => $taxPct,
                    'tax_amount'             => $lineTax,
                    'amount'                 => $lineAmount,
                    'sort_order'             => $idx,
                ];
            }

            $discount = (float) $po->discount;
            $discountType = $po->discount_type ?? 'percentage';
            $isFirstBill = $po->bills()->count() === 0;
            $discountAmount = $discountType === 'percentage'
                ? round($subtotal * ($discount / 100), 2)
                : ($isFirstBill ? round($discount, 2) : 0.0);

            $taxRate = (float) $po->tax_rate;
            $taxableBase = max(0.0, $subtotal - $discountAmount);
            $billTaxAmount = $taxRate > 0 ? round($taxableBase * ($taxRate / 100), 2) : 0.0;
            $totalTax = round($lineTaxTotal + $billTaxAmount, 2);
            $signedBillTax = $po->tax_type === 'TDS' ? -$billTaxAmount : $billTaxAmount;
            $adjustment = $isFirstBill ? (float) $po->adjustment : 0.0;
            $total = round($subtotal - $discountAmount + $lineTaxTotal + $signedBillTax + $adjustment, 2);

            $bill = AccountsBill::create([
                'company_id'        => $companyId,
                'vendor_id'         => $po->vendor_id,
                'purchase_order_id' => $po->id,
                'vendor_name'       => $po->vendor_name,
                'vendor_email'      => $po->vendor_email,
                'bill_number'       => $billNumber,
                'order_number'      => $po->po_number,
                'subject'           => "Converted from Purchase Order {$po->po_number}",
                'bill_date'         => Carbon::today()->toDateString(),
                'due_date'          => $po->delivery_date ? $po->delivery_date->format('Y-m-d') : null,
                'payment_terms'     => $po->payment_terms ?? 'Due on receipt',
                'accounts_payable'  => 'Accounts Payable',
                'status'            => 'Draft',
                'currency'          => $po->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($po->company_id),
                'subtotal'          => round($subtotal, 2),
                'discount'          => $discountType === 'percentage' ? $discount : ($isFirstBill ? $discount : 0.0),
                'discount_type'     => $discountType,
                'discount_amount'   => $discountAmount,
                'tax_type'          => $po->tax_type,
                'tax_name'          => $po->tax_name,
                'tax_rate'          => $taxRate,
                'tax_total'         => $totalTax,
                'adjustment'        => $adjustment,
                'total'             => $total,
                'amount_paid'       => 0.00,
                'balance_due'       => $total,
                'notes'             => $po->notes,
                'terms'             => $po->terms,
                'created_by'        => $user?->id,
                'updated_by'        => $user?->id,
            ]);

            $bill->items()->createMany($preparedItems);

            if ($billSetting->auto_generate) {
                $billSetting->incrementNextNumber();
            }

            $po->refresh()->syncBillingStatus($user?->id);

            return $bill->load(['items', 'vendor']);
        });

        return $this->success($bill, 'Purchase order converted to bill successfully', 201);
    }

    /**
     * Upload additional attachments to a purchase order.
     */
    public function uploadAttachments(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsPurchaseOrder::query();
        $this->scopeCompany($query, $user);

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        $request->validate([
            'attachments'   => 'required|array|max:10',
            'attachments.*' => 'file|max:10240',
        ]);

        $existingCount = $po->attachments()->count();
        $incomingCount = count($request->file('attachments', []));
        if (($existingCount + $incomingCount) > 10) {
            return $this->error('Maximum 10 attachments are allowed per purchase order.', 422);
        }

        $this->storeAttachments($request, $po, $user?->id);

        return $this->success($po->fresh(['attachments'])->attachments, 'Attachments uploaded successfully');
    }

    /**
     * Delete a single attachment from a purchase order.
     */
    public function deleteAttachment($id, $attachmentId): JsonResponse
    {
        $query = AccountsPurchaseOrder::query();
        $this->scopeCompany($query, auth('api')->user());

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        $attachment = AccountsPurchaseOrderAttachment::where('purchase_order_id', $po->id)->find($attachmentId);
        if ($attachment) {
            if ($attachment->file_path && Storage::disk('public')->exists($attachment->file_path)) {
                Storage::disk('public')->delete($attachment->file_path);
            }

            $attachment->delete();
            return $this->success(null, 'Attachment deleted successfully');
        }

        if ($this->unlinkDocumentAttachment($po, $attachmentId)) {
            return $this->success(null, 'Attachment unlinked successfully');
        }

        return $this->error('Attachment not found', 404);
    }

    /**
     * Get Purchase Order Number Preferences.
     */
    public function getNumberSettings(): JsonResponse
    {
        $user = auth('api')->user();
        $setting = AccountsTransactionNumberSetting::forModule($user?->company_id, 'purchase_order', 'PO-');

        return $this->success([
            'auto_generate'       => $setting->auto_generate,
            'prefix'              => $setting->prefix,
            'next_number'         => $setting->next_number,
            'restart_fiscal_year' => $setting->restart_fiscal_year,
            'preview'             => $setting->auto_generate ? $setting->formatNextNumber() : '',
        ]);
    }

    /**
     * Update Purchase Order Number Preferences.
     */
    public function updateNumberSettings(Request $request): JsonResponse
    {
        $map = [
            'autoGenerate'      => 'auto_generate',
            'nextNumber'        => 'next_number',
            'restartFiscalYear' => 'restart_fiscal_year',
        ];
        foreach ($map as $camel => $snake) {
            if ($request->has($camel) && !$request->has($snake)) {
                $request->merge([$snake => $request->input($camel)]);
            }
        }

        $validated = $request->validate([
            'auto_generate'       => 'required|boolean',
            'prefix'              => 'nullable|string|max:30',
            'next_number'         => 'nullable|string|max:30',
            'restart_fiscal_year' => 'nullable|boolean',
        ]);

        $user = auth('api')->user();
        $setting = AccountsTransactionNumberSetting::forModule($user?->company_id, 'purchase_order', 'PO-');

        $setting->update([
            'auto_generate'       => $validated['auto_generate'],
            'prefix'              => $validated['prefix'] ?? $setting->prefix,
            'next_number'         => $validated['next_number'] ?? $setting->next_number,
            'restart_fiscal_year' => $validated['restart_fiscal_year'] ?? false,
            'updated_by'          => $user?->id,
        ]);

        return $this->success([
            'auto_generate'       => $setting->auto_generate,
            'prefix'              => $setting->prefix,
            'next_number'         => $setting->next_number,
            'restart_fiscal_year' => $setting->restart_fiscal_year,
            'preview'             => $setting->auto_generate ? $setting->formatNextNumber() : '',
        ], 'Purchase order number settings updated successfully');
    }

    /**
     * Download a single purchase order as PDF (or ?preview=1 to stream inline).
     */
    public function downloadPdf(Request $request, $id)
    {
        $this->authenticateFromToken($request);

        $query = AccountsPurchaseOrder::with(['items', 'vendor']);
        $this->scopeCompany($query, auth('api')->user());

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $pdf = Pdf::loadView('pdf.purchase_order', [
            'purchaseOrder' => $po,
        ])->setPaper('a4', 'portrait');

        $filename = 'PO_' . ($po->po_number ?: $po->id) . '.pdf';

        if ($request->boolean('preview')) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    /**
     * Get pre-filled email preview metadata for sending a Purchase Order.
     */
    public function emailPreview($id): JsonResponse
    {
        $query = AccountsPurchaseOrder::with('vendor');
        $this->scopeCompany($query, auth('api')->user());

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        $poNumber = $po->po_number ?? ('#' . $po->id);
        $vendorName = $po->vendor?->display_name ?: ($po->vendor?->name ?? $po->vendor_name);
        $toEmail = $po->vendor_email ?: ($po->vendor?->email ?? '');
        $dateFormatted = $po->po_date ? $po->po_date->format('d/m/Y') : now()->format('d/m/Y');
        $currency = $po->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($po->company_id);
        $totalFormatted = number_format((float) $po->total, 2);

        $subject = "Purchase Order {$poNumber}";
        $message = "Dear {$vendorName},\n\n"
            . "Please find attached Purchase Order {$poNumber} dated {$dateFormatted} for {$currency} {$totalFormatted}.\n\n"
            . "Kindly review and confirm the order at your earliest convenience.";

        return $this->success([
            'to'                 => $toEmail,
            'cc'                 => '',
            'subject'            => $subject,
            'message'            => $message,
            'attach_pdf'         => true,
            'include_share_link' => true,
            'share_url'          => $po->share_token ? url("/purchase-orders/share/{$po->share_token}") : null,
            'po_number'          => $poNumber,
            'vendor_name'        => $vendorName,
            'po_date'            => $dateFormatted,
            'total'              => (float) $po->total,
            'currency'           => $currency,
        ]);
    }

    /**
     * Send Purchase Order via email (with optional PDF attachment & online view link)
     * and transition Draft orders to Issued.
     */
    public function sendEmail(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsPurchaseOrder::with(['items', 'vendor', 'company']);
        $this->scopeCompany($query, $user);

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        $request->validate([
            'to'                 => 'nullable',
            'cc'                 => 'nullable',
            'subject'            => 'nullable|string|max:255',
            'message'            => 'nullable|string',
            'attach_pdf'         => 'nullable',
            'include_share_link' => 'nullable',
        ]);

        $rawTo = $request->input('to') ?: ($po->vendor_email ?: $po->vendor?->email);
        $toEmails = $this->normalizeEmailList($rawTo);
        $ccEmails = $this->normalizeEmailList($request->input('cc'));

        if (empty($toEmails)) {
            return $this->error('Please provide at least one valid recipient email address (vendor has no email on file).', 422);
        }

        $poNumber = $po->po_number ?? ('#' . $po->id);
        $vendorName = $po->vendor?->display_name ?: ($po->vendor?->name ?? $po->vendor_name);
        $dateFormatted = $po->po_date ? $po->po_date->format('d/m/Y') : now()->format('d/m/Y');
        $currency = $po->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($po->company_id);
        $totalFormatted = number_format((float) $po->total, 2);

        $subject = $request->filled('subject')
            ? (string) $request->input('subject')
            : "Purchase Order {$poNumber}";

        $messageBody = $request->filled('message')
            ? (string) $request->input('message')
            : "Dear {$vendorName},\n\nPlease find attached Purchase Order {$poNumber} dated {$dateFormatted} for {$currency} {$totalFormatted}.\n\nKindly review and confirm the order.";

        $attachPdf = filter_var($request->input('attach_pdf', true), FILTER_VALIDATE_BOOLEAN);
        $includeShareLink = filter_var($request->input('include_share_link', true), FILTER_VALIDATE_BOOLEAN);

        $shareUrl = null;
        if ($includeShareLink) {
            $token = $this->ensureShareToken($po);
            $shareUrl = url("/purchase-orders/share/{$token}");
        }

        $pdfContent = null;
        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '_', $po->po_number ?? (string) $po->id);
        $pdfFilename = "PO_{$safeNumber}.pdf";

        if ($attachPdf) {
            $pdfContent = Pdf::loadView('pdf.purchase_order', ['purchaseOrder' => $po])
                ->setPaper('a4', 'portrait')
                ->output();
        }

        try {
            $mail = Mail::to($toEmails);
            if (!empty($ccEmails)) {
                $mail->cc($ccEmails);
            }

            $mail->send(new AccountsPurchaseOrderMail(
                $po,
                $subject,
                $messageBody,
                $pdfContent,
                $pdfFilename,
                $shareUrl
            ));

            $updates = [
                'sent_at'    => now(),
                'updated_by' => $user?->id,
            ];
            if ($po->status === 'Draft') {
                $updates['status'] = 'Issued';
            }
            $po->update($updates);

            return $this->success([
                'po_id'      => $po->id,
                'po_number'  => $po->po_number,
                'status'     => $po->status,
                'sent_at'    => $po->sent_at,
                'to'         => $toEmails,
                'cc'         => $ccEmails,
                'share_url'  => $shareUrl,
            ], 'Purchase order sent successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to send purchase order email: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Generate or retrieve a public shareable link for a Purchase Order.
     */
    public function shareLink(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsPurchaseOrder::query();
        $this->scopeCompany($query, $user);

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        $request->validate([
            'regenerate'      => 'nullable|boolean',
            'expires_in_days' => 'nullable|integer|min:1|max:365',
        ]);

        $regenerate = $request->boolean('regenerate', false);
        $expiresInDays = $request->input('expires_in_days');

        $token = $this->ensureShareToken($po, $regenerate, $expiresInDays ? (int) $expiresInDays : null, $user?->id);

        return $this->success([
            'po_id'         => $po->id,
            'po_number'     => $po->po_number,
            'share_token'   => $token,
            'share_url'     => url("/purchase-orders/share/{$token}"),
            'api_share_url' => url("/api/public/purchase-orders/{$token}"),
            'pdf_url'       => url("/purchase-orders/share/{$token}/pdf"),
            'expires_at'    => $po->share_expires_at,
        ], 'Purchase order share link generated successfully.');
    }

    /**
     * Revoke an active share link for a Purchase Order.
     */
    public function revokeShareLink($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsPurchaseOrder::query();
        $this->scopeCompany($query, $user);

        $po = $query->find($id);
        if (!$po) {
            return $this->error('Purchase order not found', 404);
        }

        $po->update([
            'share_token'      => null,
            'share_expires_at' => null,
            'updated_by'       => $user?->id,
        ]);

        return $this->success(null, 'Purchase order share link revoked successfully.');
    }

    /**
     * Public Web View when opening the shared Purchase Order link in a browser.
     */
    public function viewPublic(string $token)
    {
        $po = AccountsPurchaseOrder::with(['items', 'vendor', 'company'])
            ->where('share_token', $token)
            ->first();

        if (!$po) {
            abort(404, 'Purchase order link is invalid or has been revoked.');
        }

        if ($po->share_expires_at && $po->share_expires_at->isPast()) {
            abort(410, 'This shared purchase order link has expired.');
        }

        return view('public.purchase_order', [
            'purchaseOrder' => $po,
        ]);
    }

    /**
     * Public JSON API for fetching a shared Purchase Order by token.
     */
    public function showPublic(string $token): JsonResponse
    {
        $po = AccountsPurchaseOrder::with(['items', 'vendor', 'company'])
            ->where('share_token', $token)
            ->first();

        if (!$po) {
            return $this->error('Purchase order link is invalid or has been revoked.', 404);
        }

        if ($po->share_expires_at && $po->share_expires_at->isPast()) {
            return $this->error('This shared purchase order link has expired.', 410);
        }

        return $this->success($po);
    }

    /**
     * Public PDF Download/Preview from the shared Purchase Order link.
     */
    public function downloadPublicPdf(Request $request, string $token)
    {
        $po = AccountsPurchaseOrder::with(['items', 'vendor', 'company'])
            ->where('share_token', $token)
            ->first();

        if (!$po) {
            abort(404, 'Purchase order link is invalid or has been revoked.');
        }

        if ($po->share_expires_at && $po->share_expires_at->isPast()) {
            abort(410, 'This shared purchase order link has expired.');
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $pdf = Pdf::loadView('pdf.purchase_order', [
            'purchaseOrder' => $po,
        ])->setPaper('a4', 'portrait');

        $filename = 'PO_' . ($po->po_number ?: $po->id) . '.pdf';

        if ($request->boolean('preview')) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    /**
     * Unified Export for Purchase Orders (supports format=xlsx, csv, pdf).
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
     * Export Purchase Orders to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $this->authenticateFromToken($request);

        $orders = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($orders);
        $filename = 'accounts_purchase_orders_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsPurchaseOrderExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsPurchaseOrderExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Purchase Orders to PDF.
     * Supports dynamic columns via columns[] parameter so PDF isn't congested.
     */
    public function exportPdf(Request $request)
    {
        $this->authenticateFromToken($request);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $orders = $this->buildFilteredQuery($request)->get();
        $requestedColumns = $request->input('columns');

        if (!empty($requestedColumns) && is_array($requestedColumns)) {
            [$headings, $rows] = $this->prepareCustomPdfRows($orders, $requestedColumns);
        } else {
            // Default clean summary PDF columns to keep A4 landscape readable
            $defaultPdfCols = [
                'PO #',
                'Date',
                'Delivery Date',
                'Vendor',
                'Reference #',
                'Items',
                'Subtotal',
                'Discount',
                'Tax',
                'Total',
                'Status',
            ];
            [$headings, $rows] = $this->prepareCustomPdfRows($orders, $defaultPdfCols);
        }

        $filename = 'accounts_purchase_orders_' . now()->format('YmdHis') . '.pdf';

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data'     => $rows,
            'headings' => $headings,
            'title'    => 'Purchase Orders Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    /**
     * Download sample import template (CSV or XLSX) with matching export headers.
     */
    public function downloadTemplate(Request $request)
    {
        $this->authenticateFromToken($request);

        $sampleRows = [
            [
                'PO-95930',
                now()->format('Y-m-d'),
                now()->addDays(7)->format('Y-m-d'),
                'Acme Supplies',
                'accounts@acmesupplies.com',
                'Warehouse 1, Industrial Estate, Mumbai',
                'REF-1001',
                'Due on receipt',
                'Courier',
                'Draft',
                \App\Models\RegionalSetting::getDefaultCurrency(),
                'Office Chair',
                'Ergonomic mesh chair',
                'Cost of Goods Sold',
                2,
                '4500.00',
                '9000.00',
                '9000.00',
                '0.00',
                'percentage',
                'TDS',
                'TDS 2%',
                '2.00',
                '180.00',
                '0.00',
                '8820.00',
                'Deliver between 10am-5pm',
                'Payment is due immediately upon receipt.',
            ],
        ];

        $format = strtolower((string) $request->input('format', 'csv'));
        if ($format === 'xlsx') {
            return Excel::download(new AccountsPurchaseOrderExport($sampleRows), 'purchase_orders_import_template.xlsx', \Maatwebsite\Excel\Excel::XLSX);
        }

        return Excel::download(new AccountsPurchaseOrderExport($sampleRows), 'purchase_orders_import_template.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    /**
     * Import Purchase Orders from Excel or CSV file.
     * Multiple item rows sharing the same PO # are grouped into one Purchase Order.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsPurchaseOrderImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count'  => $importer->getSkippedCount(),
                'errors'         => $importer->getErrors(),
            ], 'Purchase orders imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import purchase orders: ' . $e->getMessage(), 422);
        }
    }

    // ── Private Helpers ────────────────────────────────────────────────────────

    private function buildFilteredQuery(Request $request)
    {
        $user = auth('api')->user();
        $query = AccountsPurchaseOrder::with([
            'items.billItems',
            'bills:id,purchase_order_id,bill_number',
            'attachments',
            'documents',
            'vendor:id,name,display_name,company_name,email',
        ]);
        $this->scopeCompany($query, $user);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('po_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhere('delivery_address', 'like', "%{$search}%")
                    ->orWhereHas('items', fn ($iq) => $iq->where('name', 'like', "%{$search}%"));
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

        if ($request->filled('date_from')) {
            $query->whereDate('po_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('po_date', '<=', $request->date_to);
        }

        match ($request->input('sort_by', 'date_desc')) {
            'date_asc'    => $query->orderBy('po_date', 'asc')->orderBy('id', 'asc'),
            'amount_desc' => $query->orderBy('total', 'desc'),
            'amount_asc'  => $query->orderBy('total', 'asc'),
            default       => $query->orderBy('po_date', 'desc')->orderBy('id', 'desc'),
        };

        return $query;
    }

    private function appendBillingMetadata(AccountsPurchaseOrder $po): AccountsPurchaseOrder
    {
        $totalBilled = 0.0;
        $allBilled = $po->items->isNotEmpty();

        foreach ($po->items as $item) {
            $qty = (float) $item->qty;
            $billedQty = (float) $item->billItems->sum('qty');
            $remainingQty = max(0.0, $qty - $billedQty);

            $totalBilled += $billedQty;
            if ($remainingQty > 0.0001) {
                $allBilled = false;
            }

            $item->setAttribute('billed_qty', number_format($billedQty, 2, '.', ''));
            $item->setAttribute('remaining_qty', number_format($remainingQty, 2, '.', ''));
            $item->unsetRelation('billItems');
        }

        $billingStatus = 'not_billed';
        if ($totalBilled > 0.0001) {
            $billingStatus = $allBilled ? 'billed' : 'partially_billed';
        }

        $bills = $po->bills->map(fn ($b) => [
            'id'          => $b->id,
            'bill_number' => $b->bill_number,
        ])->values()->all();

        $po->unsetRelation('bills');
        $po->setAttribute('billing_status', $billingStatus);
        $po->setAttribute('bills', $bills);

        return $po;
    }

    private function scopeCompany($query, $user): void
    {
        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)
                    ->orWhereNull('company_id');
            });
        }
    }

    private function normalizeRequestInputs(Request $request): void
    {
        $aliases = [
            'vendorId'           => 'vendor_id',
            'vendorName'         => 'vendor_name',
            'vendorEmail'        => 'vendor_email',
            'deliveryAddress'    => 'delivery_address',
            'poNumber'           => 'po_number',
            'purchaseOrderNumber'=> 'po_number',
            'purchase_order_number' => 'po_number',
            'referenceNumber'    => 'reference_number',
            'poDate'             => 'po_date',
            'date'               => 'po_date',
            'deliveryDate'       => 'delivery_date',
            'paymentTerms'       => 'payment_terms',
            'shipmentPreference' => 'shipment_preference',
            'discountType'       => 'discount_type',
            'taxType'            => 'tax_type',
            'taxName'            => 'tax_name',
            'taxRate'            => 'tax_rate',
            'termsAndConditions' => 'terms',
            'terms_and_conditions' => 'terms',
            'attachmentDocumentId' => 'attachment_document_id',
        ];

        $merged = [];
        foreach ($aliases as $from => $to) {
            if ($request->has($from) && !$request->has($to)) {
                $merged[$to] = $request->input($from);
            }
        }

        if ($request->has('items') && is_array($request->input('items'))) {
            $normalizedItems = [];
            foreach ($request->input('items') as $item) {
                if (is_array($item)) {
                    if (isset($item['itemId']) && !isset($item['item_id'])) {
                        $item['item_id'] = $item['itemId'];
                    }
                    if (isset($item['itemName']) && !isset($item['name'])) {
                        $item['name'] = $item['itemName'];
                    }
                    if (isset($item['item_name']) && !isset($item['name'])) {
                        $item['name'] = $item['item_name'];
                    }
                    if (isset($item['quantity']) && !isset($item['qty'])) {
                        $item['qty'] = $item['quantity'];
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

    private function resolveVendor(array $validated, ?int $companyId, ?AccountsPurchaseOrder $existing = null): array
    {
        $vendorId = $validated['vendor_id'] ?? $existing?->vendor_id;
        $vendorName = $validated['vendor_name'] ?? $existing?->vendor_name ?? '';
        $vendorEmail = $validated['vendor_email'] ?? $existing?->vendor_email;

        if ($vendorId) {
            $vendor = AccountsVendor::find($vendorId);
            if ($vendor) {
                $vendorName = $vendor->display_name ?: ($vendor->name ?: ($vendor->company_name ?? $vendorName));
                $vendorEmail = $vendorEmail ?? $vendor->email;
            }
        } elseif ($vendorName !== '') {
            $vendor = AccountsVendor::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where(fn ($q) => $q->where('display_name', $vendorName)->orWhere('name', $vendorName)->orWhere('company_name', $vendorName))
                ->first();

            if ($vendor) {
                $vendorId = $vendor->id;
                $vendorEmail = $vendorEmail ?? $vendor->email;
            }
        }

        return [
            'vendor_id'    => $vendorId,
            'vendor_name'  => $vendorName,
            'vendor_email' => $vendorEmail,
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
        $lineTaxTotal = 0.0;
        $preparedItems = [];

        foreach ($items as $index => $item) {
            $qty = (float) ($item['qty'] ?? 1);
            $rate = (float) ($item['rate'] ?? 0);
            $itemDiscountPct = (float) ($item['discount'] ?? 0);
            $taxPct = (float) ($item['tax'] ?? 0);

            $lineAmount = round($qty * $rate * (1 - ($itemDiscountPct / 100)), 2);
            $lineTax = round($lineAmount * ($taxPct / 100), 2);

            $subtotal += $lineAmount;
            $lineTaxTotal += $lineTax;

            $preparedItems[] = [
                'item_id'     => $item['item_id'] ?? null,
                'name'        => $item['name'],
                'description' => $item['description'] ?? null,
                'account'     => $item['account'] ?? null,
                'qty'         => $qty,
                'rate'        => $rate,
                'discount'    => $itemDiscountPct,
                'currency'    => $item['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                'tax'         => $taxPct,
                'tax_amount'  => $lineTax,
                'amount'      => $lineAmount,
                'sort_order'  => $index,
            ];
        }

        $discountAmount = $discountType === 'percentage'
            ? round($subtotal * ($discount / 100), 2)
            : round($discount, 2);

        $taxableBase = max(0, $subtotal - $discountAmount);
        $poTaxAmount = $taxRate > 0 ? round($taxableBase * ($taxRate / 100), 2) : 0.0;

        $totalTax = round($lineTaxTotal + $poTaxAmount, 2);
        $signedPoTax = $taxType === 'TDS' ? -$poTaxAmount : $poTaxAmount;

        $total = round($subtotal - $discountAmount + $lineTaxTotal + $signedPoTax + $adjustment, 2);

        return [
            'items'           => $preparedItems,
            'subtotal'        => round($subtotal, 2),
            'discount_amount' => $discountAmount,
            'tax_total'       => $totalTax,
            'total'           => $total,
        ];
    }

    private function syncLineItems(AccountsPurchaseOrder $po, array $preparedItems): void
    {
        $po->items()->delete();
        $po->items()->createMany($preparedItems);
    }

    private function storeAttachments(Request $request, AccountsPurchaseOrder $po, ?int $userId): void
    {
        if (!$request->hasFile('attachments')) {
            return;
        }

        foreach ($request->file('attachments') as $file) {
            $path = $file->store("accounts/purchase_orders/{$po->id}", 'public');
            $po->attachments()->create([
                'file_name'   => $file->getClientOriginalName(),
                'file_path'   => $path,
                'mime_type'   => $file->getClientMimeType(),
                'file_size'   => $file->getSize(),
                'uploaded_by' => $userId,
            ]);
        }
    }

    private function prepareExportRows($orders): array
    {
        $rows = [];
        foreach ($orders as $po) {
            if ($po->items->isEmpty()) {
                $rows[] = $this->formatExportRow($po, null);
                continue;
            }

            foreach ($po->items as $item) {
                $rows[] = $this->formatExportRow($po, $item);
            }
        }

        return $rows;
    }

    private function formatExportRow(AccountsPurchaseOrder $po, $item): array
    {
        return [
            $po->po_number,
            $po->po_date ? $po->po_date->format('Y-m-d') : '',
            $po->delivery_date ? $po->delivery_date->format('Y-m-d') : '',
            $po->vendor_name,
            $po->vendor_email ?? '',
            $po->delivery_address ?? '',
            $po->reference_number ?? '',
            $po->payment_terms ?? 'Due on receipt',
            $po->shipment_preference ?? '',
            $po->status ?? 'Draft',
            $po->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($po->company_id),
            $item ? $item->name : '',
            $item ? ($item->description ?? '') : '',
            $item ? ($item->account ?? '') : '',
            $item ? number_format((float) $item->qty, 2, '.', '') : '0.00',
            $item ? number_format((float) $item->rate, 2, '.', '') : '0.00',
            $item ? number_format((float) $item->amount, 2, '.', '') : '0.00',
            number_format((float) $po->subtotal, 2, '.', ''),
            number_format((float) $po->discount_amount, 2, '.', ''),
            $po->discount_type ?? 'percentage',
            $po->tax_type ?? '',
            $po->tax_name ?? '',
            number_format((float) $po->tax_rate, 2, '.', ''),
            number_format((float) $po->tax_total, 2, '.', ''),
            number_format((float) $po->adjustment, 2, '.', ''),
            number_format((float) $po->total, 2, '.', ''),
            $po->notes ?? '',
            $po->terms ?? '',
        ];
    }

    private function prepareCustomPdfRows($orders, array $requestedColumns): array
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

        $rows = [];
        foreach ($orders as $po) {
            $sym = $this->getCurrencySymbol($po->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($po->company_id));
            $itemSummary = $po->items->map(fn ($it) => $it->name . ' (x' . (float) $it->qty . ')')->join(', ');

            $row = [];
            foreach ($columnKeys as $normKey) {
                $row[] = match ($normKey) {
                    'po', 'ponumber', 'purchaseorder', 'purchaseordernumber' => $po->po_number,
                    'date', 'podate' => $po->po_date ? $po->po_date->format('Y-m-d') : '-',
                    'deliverydate' => $po->delivery_date ? $po->delivery_date->format('Y-m-d') : '-',
                    'vendor', 'vendorname' => $po->vendor_name ?? '-',
                    'vendoremail', 'email' => $po->vendor_email ?? '',
                    'deliveryaddress', 'address' => $po->delivery_address ?? '',
                    'reference', 'referencenumber', 'ref' => $po->reference_number ?? '-',
                    'paymentterms' => $po->payment_terms ?? 'Due on receipt',
                    'shipmentpreference', 'shipment' => $po->shipment_preference ?? '-',
                    'items', 'itemsummary', 'itemname' => $itemSummary ?: '-',
                    'itemcount' => (string) $po->items->count(),
                    'subtotal' => $sym . number_format((float) $po->subtotal, 2),
                    'discount', 'discountamount' => $sym . number_format((float) $po->discount_amount, 2),
                    'tax', 'taxtotal', 'tdstcs' => ($po->tax_type === 'TDS' && (float) $po->tax_total > 0 ? '-' : '') . $sym . number_format((float) $po->tax_total, 2),
                    'adjustment' => $sym . number_format((float) $po->adjustment, 2),
                    'total', 'totalbcy', 'amount' => $sym . number_format((float) $po->total, 2),
                    'currency' => $po->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($po->company_id),
                    'status' => $po->status ?? 'Draft',
                    'source' => $po->source ?? 'user',
                    'notes' => $po->notes ?? '',
                    'terms', 'termsandconditions' => $po->terms ?? '',
                    default => $po->{$normKey} ?? ($po->getAttribute($normKey) ?? '-')
                };
            }
            $rows[] = $row;
        }

        return [$headings, $rows];
    }

    private function getCurrencySymbol(?string $currencyCode): string
    {
        return \App\Models\RegionalSetting::getCurrencySymbol($currencyCode);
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
                // Ignore
            }
        }

        if (!auth('api')->check()) {
            abort(403, 'Forbidden - Access denied. Please provide a valid token.');
        }
    }

    private function ensureShareToken(AccountsPurchaseOrder $po, bool $regenerate = false, ?int $expiresInDays = null, ?int $userId = null): string
    {
        $isExpired = $po->share_expires_at && $po->share_expires_at->isPast();

        if ($regenerate || empty($po->share_token) || $isExpired) {
            $token = Str::random(48);
            $expiresAt = $expiresInDays ? now()->addDays($expiresInDays) : null;

            $po->update([
                'share_token'      => $token,
                'share_expires_at' => $expiresAt,
                'updated_by'       => $userId ?? $po->updated_by,
            ]);

            $po->refresh();
            return $token;
        }

        if ($expiresInDays !== null) {
            $po->update([
                'share_expires_at' => now()->addDays($expiresInDays),
                'updated_by'       => $userId ?? $po->updated_by,
            ]);
            $po->refresh();
        }

        return $po->share_token;
    }

    private function normalizeEmailList($input): array
    {
        if (empty($input)) {
            return [];
        }

        $raw = is_array($input) ? $input : explode(',', (string) $input);
        $valid = [];

        foreach ($raw as $email) {
            $trimmed = trim((string) $email);
            if ($trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
                $valid[] = $trimmed;
            }
        }

        return array_values(array_unique($valid));
    }
}

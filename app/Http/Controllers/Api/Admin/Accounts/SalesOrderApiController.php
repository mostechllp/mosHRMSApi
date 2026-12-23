<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsSalesOrderExport;
use App\Http\Controllers\Api\Admin\Accounts\Concerns\HandlesDocumentAttachments;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsSalesOrderImport;
use App\Models\AccountsCustomer;
use App\Models\AccountsItem;
use App\Models\AccountsSalesOrder;
use App\Models\AccountsSalesOrderAttachment;
use App\Models\AccountsSalesOrderItem;
use App\Models\AccountsSalesOrderNumberPreference;
use App\Models\Employee;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class SalesOrderApiController extends ApiController
{
    use HandlesDocumentAttachments;

    private const DEFAULT_DELIVERY_METHODS = [
        'Courier',
        'Standard Shipping',
        'Express Shipping',
        'Hand Delivery',
        'Customer Pickup',
    ];

    private const DEFAULT_PAYMENT_TERMS = [
        'Due on receipt',
        'Net 15',
        'Net 30',
        'Net 45',
        'Net 60',
    ];

    /**
     * List sales orders with search, status filter, sorting, pagination, and KPI summary.
     */
    public function index(Request $request): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $query = $this->buildFilteredQuery($request, $companyId);

        $perPage = max(1, (int) $request->input('per_page', 15));
        $orders = $query->paginate($perPage);

        $statusCounts = AccountsSalesOrder::forCompany($companyId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $summary = [
            'total_orders' => (int) $statusCounts->sum(),
            'drafts'       => (int) ($statusCounts[AccountsSalesOrder::STATUS_DRAFT] ?? 0),
            'confirmed'    => (int) ($statusCounts[AccountsSalesOrder::STATUS_CONFIRMED] ?? 0),
            'invoiced'     => (int) ($statusCounts[AccountsSalesOrder::STATUS_INVOICED] ?? 0),
        ];

        $paginated = $orders->toArray();
        $paginated['summary'] = $summary;

        return $this->success($paginated);
    }

    /**
     * Form options for creating/editing a sales order.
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

        $salespersons = Employee::with('user:id,company_id')
            ->when($companyId, function ($q) use ($companyId) {
                $q->whereHas('user', fn ($uq) => $uq->where('company_id', $companyId));
            })
            ->when(Schema::hasColumn('employees', 'status'), function ($q) {
                $q->where(function ($sq) {
                    $sq->where('status', 'active')->orWhereNull('status');
                });
            })
            ->orderBy('first_name')
            ->select(['id', 'user_id', 'employee_id', 'first_name', 'last_name', 'company_email', 'personal_email'])
            ->get()
            ->map(function ($emp) {
                return [
                    'id'          => $emp->id,
                    'name'        => trim($emp->first_name . ' ' . ($emp->last_name ?? '')) ?: 'Employee #' . $emp->id,
                    'employee_id' => $emp->employee_id,
                    'email'       => $emp->company_email ?? $emp->personal_email,
                ];
            })
            ->values();

        $customDeliveryMethods = AccountsSalesOrder::forCompany($companyId)
            ->whereNotNull('delivery_method')
            ->where('delivery_method', '!=', '')
            ->distinct()
            ->pluck('delivery_method')
            ->toArray();

        $deliveryMethods = array_values(array_unique(array_merge(self::DEFAULT_DELIVERY_METHODS, $customDeliveryMethods)));

        $pref = AccountsSalesOrderNumberPreference::getOrCreateForCompany($companyId);

        return $this->success([
            'customers'               => $customers,
            'items'                   => $items,
            'salespersons'            => $salespersons,
            'payment_terms'           => self::DEFAULT_PAYMENT_TERMS,
            'delivery_methods'        => $deliveryMethods,
            'next_sales_order_number' => $pref->is_auto_generate ? $pref->formatNumber() : '',
            'number_preferences'      => [
                'is_auto_generate'        => $pref->is_auto_generate,
                'prefix'                  => $pref->prefix,
                'next_number'             => $pref->formattedNextSequence(),
                'restart_fiscal_year'     => $pref->restart_fiscal_year,
                'fiscal_year_start_month' => $pref->fiscal_year_start_month,
            ],
            'currencies'   => ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'],
            'statuses'     => AccountsSalesOrder::STATUSES,
            'sort_options' => [
                ['value' => 'newest', 'label' => 'Newest First'],
                ['value' => 'oldest', 'label' => 'Oldest First'],
                ['value' => 'highest_amount', 'label' => 'Highest Amount'],
                ['value' => 'lowest_amount', 'label' => 'Lowest Amount'],
            ],
            'attachment_limits' => [
                'max_files'    => AccountsSalesOrderAttachment::MAX_FILES,
                'max_size_mb'  => 5,
                'max_size_kb'  => AccountsSalesOrderAttachment::MAX_FILE_SIZE_KB,
            ],
            'defaults' => [
                'order_date'     => now()->format('Y-m-d'),
                'shipment_date'  => null,
                'payment_terms'  => 'Due on receipt',
                'currency'       => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'discount_type'  => 'percent',
                'customer_notes' => '',
            ],
        ]);
    }

    /**
     * Fetch full customer details when selecting a customer on the Sales Order form.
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
     * Get sales order numbering preferences for the current company.
     */
    public function numberPreferences(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $pref = AccountsSalesOrderNumberPreference::getOrCreateForCompany($companyId);

        return $this->success([
            'is_auto_generate'        => $pref->is_auto_generate,
            'prefix'                  => $pref->prefix,
            'next_number'             => $pref->formattedNextSequence(),
            'next_sales_order_number' => $pref->is_auto_generate ? $pref->formatNumber() : '',
            'restart_fiscal_year'     => $pref->restart_fiscal_year,
            'fiscal_year_start_month' => $pref->fiscal_year_start_month,
        ]);
    }

    /**
     * Update sales order numbering preferences.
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

        $pref = AccountsSalesOrderNumberPreference::getOrCreateForCompany($companyId);

        $nextNumberInput = $request->input('next_number') ?? $request->input('nextNumber');
        $nextNumber = $nextNumberInput !== null ? max(1, (int) ltrim($nextNumberInput, '0') ?: 1) : $pref->next_number;

        $restartFy = $request->has('restart_fiscal_year')
            ? $request->boolean('restart_fiscal_year')
            : ($request->has('restartFiscalYear') ? $request->boolean('restartFiscalYear') : $pref->restart_fiscal_year);

        $pref->update([
            'is_auto_generate'        => $isAuto,
            'prefix'                  => $request->input('prefix', $pref->prefix) ?? AccountsSalesOrderNumberPreference::DEFAULT_PREFIX,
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
            'next_sales_order_number' => $fresh->is_auto_generate ? $fresh->formatNumber() : '',
            'restart_fiscal_year'     => $fresh->restart_fiscal_year,
            'fiscal_year_start_month' => $fresh->fiscal_year_start_month,
        ], 'Sales order number preferences updated successfully');
    }

    /**
     * Store a newly created sales order (supports JSON or multipart/form-data with attachments).
     */
    public function store(Request $request): JsonResponse
    {
        $this->decodeMultipartJsonFields($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $this->validateSalesOrderRequest($request, $companyId);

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

        $rawOrderDate = $request->input('order_date') ?? $request->input('orderDate');
        $orderDate = $rawOrderDate ? $this->parseDateInput($rawOrderDate) : now()->format('Y-m-d');
        if ($rawOrderDate && !$orderDate) {
            return $this->error('Invalid order date format.', 422);
        }

        $rawShipmentDate = $request->input('shipment_date') ?? $request->input('shipmentDate');
        $shipmentDate = $this->parseDateInput($rawShipmentDate);
        if ($rawShipmentDate && !$shipmentDate) {
            return $this->error('Invalid shipment date format.', 422);
        }
        if ($shipmentDate && $orderDate && $shipmentDate < $orderDate) {
            return $this->error('Shipment date cannot be earlier than order date.', 422);
        }

        $pref = AccountsSalesOrderNumberPreference::getOrCreateForCompany($companyId);
        $manualNumber = trim((string) ($request->input('sales_order_number') ?? $request->input('salesOrderNumber') ?? ''));

        if (!$pref->is_auto_generate && $manualNumber === '') {
            return $this->error('Sales order number is required when manual numbering is enabled.', 422);
        }

        [$salespersonId, $salespersonName] = $this->resolveSalesperson($request, $companyId);

        $itemsInput = $request->input('items', []);
        $currency = strtoupper($request->input('currency', $customer->base_currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
        $discountType = $this->normalizeDiscountType($request->input('discount_type') ?? $request->input('discountType'));
        $discountValue = (float) ($request->input('discount_value') ?? $request->input('discountValue') ?? $request->input('discount') ?? 0);
        $adjustment = (float) ($request->input('adjustment', 0));

        $computed = $this->computeTotals($itemsInput, $discountType, $discountValue, $adjustment, $currency);

        $status = strtolower((string) $request->input('status', AccountsSalesOrder::STATUS_DRAFT));
        if (!in_array($status, AccountsSalesOrder::STATUSES, true)) {
            $status = AccountsSalesOrder::STATUS_DRAFT;
        }

        $storedPaths = [];

        try {
            $salesOrder = DB::transaction(function () use (
                $companyId,
                $user,
                $customer,
                $pref,
                $manualNumber,
                $request,
                $orderDate,
                $shipmentDate,
                $salespersonId,
                $salespersonName,
                $currency,
                $discountType,
                $discountValue,
                $adjustment,
                $computed,
                $status,
                &$storedPaths,
                $attachmentDocument
            ) {
                $soNumber = ($pref->is_auto_generate && ($manualNumber === '' || $manualNumber === $pref->formatNumber()))
                    ? AccountsSalesOrderNumberPreference::generateAndIncrement($companyId, Carbon::parse($orderDate))
                    : $manualNumber;

                $salesOrder = AccountsSalesOrder::create([
                    'company_id'           => $companyId,
                    'customer_id'          => $customer->id,
                    'customer_name'        => $customer->display_name,
                    'quote_id'             => $request->input('quote_id') ?? $request->input('quoteId'),
                    'sales_order_number'   => $soNumber,
                    'reference_number'     => $request->input('reference_number') ?? $request->input('referenceNumber'),
                    'order_date'           => $orderDate,
                    'shipment_date'        => $shipmentDate,
                    'payment_terms'        => $request->input('payment_terms') ?? $request->input('paymentTerms') ?? ($customer->payment_terms ?? 'Due on receipt'),
                    'delivery_method'      => $request->input('delivery_method') ?? $request->input('deliveryMethod'),
                    'salesperson_id'       => $salespersonId,
                    'salesperson_name'     => $salespersonName,
                    'currency'             => $currency,
                    'subtotal'             => $computed['subtotal'],
                    'discount_type'        => $discountType,
                    'discount_value'       => $discountValue,
                    'discount_amount'      => $computed['discount_amount'],
                    'gst_total'            => $computed['gst_total'],
                    'adjustment'           => $adjustment,
                    'total'                => $computed['total'],
                    'status'               => $status,
                    'customer_notes'       => $request->input('customer_notes') ?? $request->input('customerNotes'),
                    'terms_and_conditions' => $request->input('terms_and_conditions') ?? $request->input('termsAndConditions'),
                    'source'               => 'user',
                    'created_by'           => $user?->id,
                    'updated_by'           => $user?->id,
                ]);

                $this->syncOrderItems($salesOrder, $computed['items']);

                if ($request->hasFile('attachments')) {
                    $storedPaths = $this->storeAttachments($salesOrder, $request->file('attachments'), $user?->id);
                }

                if ($attachmentDocument) {
                    $this->syncAttachmentDocument($salesOrder, $attachmentDocument->id, $user?->id);
                }

                return $salesOrder->load(['customer', 'salesperson', 'items', 'attachments', 'documents']);
            });

            return $this->success($salesOrder, 'Sales order created successfully', 201);
        } catch (\Throwable $e) {
            foreach ($storedPaths as $path) {
                Storage::disk('public')->delete($path);
            }
            return $this->error('Failed to create sales order: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Display a specific sales order with customer, items, salesperson, and attachments.
     */
    public function show($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $salesOrder = AccountsSalesOrder::with([
            'customer.contactPersons',
            'salesperson',
            'items.item',
            'attachments',
            'documents',
            'creator',
            'updater',
        ])
            ->forCompany($companyId)
            ->find($id);

        if (!$salesOrder) {
            return $this->error('Sales order not found', 404);
        }

        return $this->success($salesOrder);
    }

    /**
     * Update an existing sales order, its line items, and optional attachments.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $this->decodeMultipartJsonFields($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $salesOrder = AccountsSalesOrder::with('attachments')->forCompany($companyId)->find($id);
        if (!$salesOrder) {
            return $this->error('Sales order not found', 404);
        }

        $this->validateSalesOrderRequest($request, $companyId, $salesOrder->id);

        $hasDocumentParam = $request->exists('attachment_document_id');
        $attachmentDocumentId = $hasDocumentParam ? ($request->input('attachment_document_id') ? (int) $request->input('attachment_document_id') : null) : null;
        if ($attachmentDocumentId !== null && !$this->resolveAccessibleDocument($attachmentDocumentId, $user)) {
            return $this->error('Selected document was not found or is not accessible.', 422);
        }

        $customerId = $request->input('customer_id') ?? $request->input('customerId') ?? $salesOrder->customer_id;
        $customer = AccountsCustomer::withTrashed()
            ->where(function ($q) use ($companyId) {
                if ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                }
            })->find($customerId);

        if (!$customer) {
            return $this->error('Selected customer not found', 404);
        }

        $rawOrderDate = $request->input('order_date') ?? $request->input('orderDate');
        $orderDate = $rawOrderDate !== null
            ? $this->parseDateInput($rawOrderDate)
            : $salesOrder->order_date?->format('Y-m-d');
        if ($rawOrderDate && !$orderDate) {
            return $this->error('Invalid order date format.', 422);
        }

        $hasShipmentInput = $request->has('shipment_date') || $request->has('shipmentDate');
        $rawShipmentDate = $request->input('shipment_date') ?? $request->input('shipmentDate');
        $shipmentDate = $hasShipmentInput
            ? $this->parseDateInput($rawShipmentDate)
            : $salesOrder->shipment_date?->format('Y-m-d');
        if ($hasShipmentInput && $rawShipmentDate && !$shipmentDate) {
            return $this->error('Invalid shipment date format.', 422);
        }
        if ($shipmentDate && $orderDate && $shipmentDate < $orderDate) {
            return $this->error('Shipment date cannot be earlier than order date.', 422);
        }

        $deletedAttachmentIds = array_filter((array) $request->input('deleted_attachment_ids', []));
        $incomingFiles = $request->hasFile('attachments') ? $request->file('attachments') : [];
        $remainingExistingCount = $salesOrder->attachments
            ->whereNotIn('id', $deletedAttachmentIds)
            ->count();

        if (($remainingExistingCount + count($incomingFiles)) > AccountsSalesOrderAttachment::MAX_FILES) {
            return $this->error('A sales order can have at most ' . AccountsSalesOrderAttachment::MAX_FILES . ' attachments.', 422);
        }

        [$salespersonId, $salespersonName] = $this->resolveSalesperson($request, $companyId, $salesOrder);

        $currency = strtoupper($request->input('currency', $salesOrder->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
        $discountType = $request->has('discount_type') || $request->has('discountType')
            ? $this->normalizeDiscountType($request->input('discount_type') ?? $request->input('discountType'))
            : $salesOrder->discount_type;
        $discountValue = (float) ($request->input('discount_value') ?? $request->input('discountValue') ?? $request->input('discount') ?? $salesOrder->discount_value);
        $adjustment = $request->has('adjustment') ? (float) $request->input('adjustment') : (float) $salesOrder->adjustment;

        $itemsInput = $request->has('items')
            ? $request->input('items', [])
            : $salesOrder->items()->get()->map(fn ($i) => [
                'item_id'     => $i->item_id,
                'item_name'   => $i->item_name,
                'description' => $i->description,
                'quantity'    => $i->quantity,
                'rate'        => $i->rate,
                'currency'    => $i->currency,
                'gst_percent' => $i->gst_percent,
            ])->toArray();

        $computed = $this->computeTotals($itemsInput, $discountType, $discountValue, $adjustment, $currency);

        $status = $request->filled('status')
            ? strtolower((string) $request->input('status'))
            : $salesOrder->status;

        if (!in_array($status, AccountsSalesOrder::STATUSES, true)) {
            return $this->error('Invalid sales order status.', 422);
        }

        if ($status !== $salesOrder->status && !$salesOrder->canTransitionTo($status)) {
            return $this->error("Cannot change sales order status from '{$salesOrder->status}' to '{$status}'.", 422);
        }

        $storedPaths = [];
        $pathsToDeleteAfterCommit = [];

        try {
            $updated = DB::transaction(function () use (
                $salesOrder,
                $user,
                $customer,
                $request,
                $orderDate,
                $shipmentDate,
                $salespersonId,
                $salespersonName,
                $currency,
                $discountType,
                $discountValue,
                $adjustment,
                $computed,
                $status,
                $deletedAttachmentIds,
                $incomingFiles,
                &$storedPaths,
                &$pathsToDeleteAfterCommit,
                $hasDocumentParam,
                $attachmentDocumentId
            ) {
                $salesOrder->update([
                    'customer_id'          => $customer->id,
                    'customer_name'        => $customer->display_name,
                    'sales_order_number'   => trim((string) ($request->input('sales_order_number') ?? $request->input('salesOrderNumber') ?? $salesOrder->sales_order_number)),
                    'reference_number'     => $request->has('reference_number') || $request->has('referenceNumber')
                        ? ($request->input('reference_number') ?? $request->input('referenceNumber'))
                        : $salesOrder->reference_number,
                    'order_date'           => $orderDate,
                    'shipment_date'        => $shipmentDate,
                    'payment_terms'        => $request->input('payment_terms') ?? $request->input('paymentTerms') ?? $salesOrder->payment_terms,
                    'delivery_method'      => $request->has('delivery_method') || $request->has('deliveryMethod')
                        ? ($request->input('delivery_method') ?? $request->input('deliveryMethod'))
                        : $salesOrder->delivery_method,
                    'salesperson_id'       => $salespersonId,
                    'salesperson_name'     => $salespersonName,
                    'currency'             => $currency,
                    'subtotal'             => $computed['subtotal'],
                    'discount_type'        => $discountType,
                    'discount_value'       => $discountValue,
                    'discount_amount'      => $computed['discount_amount'],
                    'gst_total'            => $computed['gst_total'],
                    'adjustment'           => $adjustment,
                    'total'                => $computed['total'],
                    'status'               => $status,
                    'customer_notes'       => $request->has('customer_notes') || $request->has('customerNotes')
                        ? ($request->input('customer_notes') ?? $request->input('customerNotes'))
                        : $salesOrder->customer_notes,
                    'terms_and_conditions' => $request->has('terms_and_conditions') || $request->has('termsAndConditions')
                        ? ($request->input('terms_and_conditions') ?? $request->input('termsAndConditions'))
                        : $salesOrder->terms_and_conditions,
                    'updated_by'           => $user?->id,
                ]);

                if ($request->has('items')) {
                    $this->syncOrderItems($salesOrder, $computed['items']);
                }

                if (!empty($deletedAttachmentIds)) {
                    $toDelete = $salesOrder->attachments()->whereIn('id', $deletedAttachmentIds)->get();
                    foreach ($toDelete as $att) {
                        if ($att->file_path) {
                            $pathsToDeleteAfterCommit[] = $att->file_path;
                        }
                        $att->delete();
                    }
                }

                if (!empty($incomingFiles)) {
                    $storedPaths = $this->storeAttachments($salesOrder, $incomingFiles, $user?->id);
                }

                if ($hasDocumentParam) {
                    $this->syncAttachmentDocument($salesOrder, $attachmentDocumentId, $user?->id, true);
                }

                return $salesOrder->fresh(['customer', 'salesperson', 'items', 'attachments', 'documents']);
            });

            foreach ($pathsToDeleteAfterCommit as $oldPath) {
                Storage::disk('public')->delete($oldPath);
            }

            return $this->success($updated, 'Sales order updated successfully');
        } catch (\Throwable $e) {
            foreach ($storedPaths as $path) {
                Storage::disk('public')->delete($path);
            }
            return $this->error('Failed to update sales order: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Update only the sales order status with transition validation.
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $salesOrder = AccountsSalesOrder::forCompany($companyId)->find($id);
        if (!$salesOrder) {
            return $this->error('Sales order not found', 404);
        }

        $request->validate([
            'status' => ['required', 'string', Rule::in(AccountsSalesOrder::STATUSES)],
        ]);

        $newStatus = strtolower((string) $request->input('status'));

        if (!$salesOrder->canTransitionTo($newStatus)) {
            return $this->error("Cannot change sales order status from '{$salesOrder->status}' to '{$newStatus}'.", 422);
        }

        $salesOrder->update([
            'status'     => $newStatus,
            'updated_by' => $user?->id,
        ]);

        return $this->success($salesOrder->fresh(), 'Sales order status updated successfully');
    }

    /**
     * Soft delete a sales order.
     */
    public function destroy($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $salesOrder = AccountsSalesOrder::forCompany($companyId)->find($id);
        if (!$salesOrder) {
            return $this->error('Sales order not found', 404);
        }

        $salesOrder->delete();

        return $this->success(null, 'Sales order deleted successfully');
    }

    /**
     * Upload additional attachments to a sales order (max 10 files total, 5 MB each).
     */
    public function uploadAttachments(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $salesOrder = AccountsSalesOrder::withCount('attachments')->forCompany($companyId)->find($id);
        if (!$salesOrder) {
            return $this->error('Sales order not found', 404);
        }

        $request->validate([
            'attachments'   => 'required|array|min:1|max:' . AccountsSalesOrderAttachment::MAX_FILES,
            'attachments.*' => 'file|max:' . AccountsSalesOrderAttachment::MAX_FILE_SIZE_KB . '|mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt',
        ]);

        $files = $request->file('attachments');
        if (($salesOrder->attachments_count + count($files)) > AccountsSalesOrderAttachment::MAX_FILES) {
            return $this->error('A sales order can have at most ' . AccountsSalesOrderAttachment::MAX_FILES . ' attachments.', 422);
        }

        $storedPaths = [];
        try {
            $uploaded = DB::transaction(function () use ($salesOrder, $files, $user, &$storedPaths) {
                $records = [];
                foreach ($files as $file) {
                    $storedPath = $file->store("accounts/sales-orders/attachments/{$salesOrder->id}", 'public');
                    $storedPaths[] = $storedPath;

                    $records[] = AccountsSalesOrderAttachment::create([
                        'sales_order_id' => $salesOrder->id,
                        'original_name'  => $file->getClientOriginalName(),
                        'file_name'      => basename($storedPath),
                        'file_path'      => $storedPath,
                        'file_size'      => $file->getSize(),
                        'mime_type'      => $file->getClientMimeType(),
                        'uploaded_by'    => $user?->id,
                    ]);
                }
                return $records;
            });

            return $this->success($uploaded, 'Attachments uploaded successfully', 201);
        } catch (\Throwable $e) {
            foreach ($storedPaths as $path) {
                Storage::disk('public')->delete($path);
            }
            return $this->error('Failed to upload attachments: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Delete a specific attachment from a sales order.
     */
    public function deleteAttachment($id, $attachmentId): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $salesOrder = AccountsSalesOrder::forCompany($companyId)->find($id);
        if (!$salesOrder) {
            return $this->error('Sales order not found', 404);
        }

        $attachment = AccountsSalesOrderAttachment::where('sales_order_id', $salesOrder->id)->find($attachmentId);
        if ($attachment) {
            if ($attachment->file_path && Storage::disk('public')->exists($attachment->file_path)) {
                Storage::disk('public')->delete($attachment->file_path);
            }

            $attachment->delete();

            return $this->success(null, 'Attachment deleted successfully');
        }

        if ($this->unlinkDocumentAttachment($salesOrder, $attachmentId)) {
            return $this->success(null, 'Attachment unlinked successfully');
        }

        return $this->error('Attachment not found for this sales order', 404);
    }

    /**
     * Download a specific attachment file.
     */
    public function downloadAttachment(Request $request, $id, $attachmentId)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        $salesOrder = AccountsSalesOrder::forCompany($companyId)->find($id);
        if (!$salesOrder) {
            abort(404, 'Sales order not found.');
        }

        $attachment = AccountsSalesOrderAttachment::where('sales_order_id', $salesOrder->id)->find($attachmentId);
        if (!$attachment) {
            abort(404, 'Attachment not found for this sales order.');
        }

        if (!Storage::disk('public')->exists($attachment->file_path)) {
            abort(404, 'File not found on server.');
        }

        return Storage::disk('public')->download($attachment->file_path, $attachment->original_name);
    }

    /**
     * Download single printable Sales Order PDF.
     */
    public function downloadPdf(Request $request, $id)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        $salesOrder = AccountsSalesOrder::with(['customer', 'items', 'salesperson'])
            ->forCompany($companyId)
            ->find($id);

        if (!$salesOrder) {
            return $this->error('Sales order not found', 404);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $pdf = Pdf::loadView('pdf.accounts_sales_order', ['salesOrder' => $salesOrder])
            ->setPaper('a4', 'portrait');

        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '_', $salesOrder->sales_order_number);
        return $pdf->download("sales_order_{$safeNumber}.pdf");
    }

    /**
     * Unified Export for Sales Orders list (xlsx, csv, pdf).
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
     * Export Sales Orders list to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        $orders = $this->buildFilteredQuery($request, $companyId)->get();
        $rows = $this->prepareExportRows($orders);
        $filename = 'accounts_sales_orders_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsSalesOrderExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsSalesOrderExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Sales Orders list to PDF (supports dynamic columns[]).
     */
    public function exportPdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $orders = $this->buildFilteredQuery($request, $companyId)->get();
        $requestedColumns = $request->input('columns');

        if (!empty($requestedColumns) && is_array($requestedColumns)) {
            [$headings, $rows] = $this->prepareCustomPdfRows($orders, $requestedColumns);
        } else {
            $export = new AccountsSalesOrderExport($this->prepareExportRows($orders));
            $headings = $export->headings();
            $rows = $export->array();
        }

        $filename = 'accounts_sales_orders_' . now()->format('YmdHis') . '.pdf';

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data'     => $rows,
            'headings' => $headings,
            'title'    => 'Accounts Sales Orders Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    /**
     * Import Sales Orders from Excel/CSV.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsSalesOrderImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count'  => $importer->getSkippedCount(),
                'errors'         => $importer->getErrors(),
            ], 'Sales orders imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import sales orders: ' . $e->getMessage(), 422);
        }
    }

    // ── Private Helpers ────────────────────────────────────────────────────────

    private function buildFilteredQuery(Request $request, ?int $companyId)
    {
        $query = AccountsSalesOrder::with([
            'customer:id,display_name,company_name,email',
            'salesperson:id,first_name,last_name',
            'attachments',
            'documents',
        ])
            ->withCount('attachments')
            ->forCompany($companyId);

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('sales_order_number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('salesperson_name', 'like', "%{$search}%")
                    ->orWhere('delivery_method', 'like', "%{$search}%")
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

        if ($request->filled('salesperson_id')) {
            $query->where('salesperson_id', $request->input('salesperson_id'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('order_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('order_date', '<=', $request->input('date_to'));
        }

        if ($request->filled('shipment_from')) {
            $query->whereDate('shipment_date', '>=', $request->input('shipment_from'));
        }

        if ($request->filled('shipment_to')) {
            $query->whereDate('shipment_date', '<=', $request->input('shipment_to'));
        }

        $sort = strtolower((string) $request->input('sort', 'newest'));
        $sortByRaw = $request->input('sort_by');
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $sortColumnMap = [
            'sales_order_number' => 'sales_order_number',
            'order_number'       => 'sales_order_number',
            'customer_name'      => 'customer_name',
            'customer'           => 'customer_name',
            'order_date'         => 'order_date',
            'shipment_date'      => 'shipment_date',
            'shipment'           => 'shipment_date',
            'total'              => 'total',
            'amount'             => 'total',
            'status'             => 'status',
            'created_at'         => 'created_at',
        ];

        $mappedColumn = $sortByRaw ? ($sortColumnMap[strtolower((string) $sortByRaw)] ?? null) : null;

        if ($mappedColumn) {
            $query->orderBy($mappedColumn, $sortDir)->orderBy('id', $sortDir);
        } else {
            match ($sort) {
                'oldest', 'oldest_first'    => $query->orderBy('order_date', 'asc')->orderBy('id', 'asc'),
                'highest_amount', 'highest' => $query->orderBy('total', 'desc')->orderBy('id', 'desc'),
                'lowest_amount', 'lowest'   => $query->orderBy('total', 'asc')->orderBy('id', 'asc'),
                default                     => $query->orderBy('order_date', 'desc')->orderBy('id', 'desc'),
            };
        }

        return $query;
    }

    private function validateSalesOrderRequest(Request $request, ?int $companyId, ?int $ignoreId = null): void
    {
        $uniqueNumberRule = Rule::unique('accounts_sales_orders', 'sales_order_number')
            ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at'));

        if ($ignoreId) {
            $uniqueNumberRule->ignore($ignoreId);
        }

        $isCreate = $ignoreId === null;

        $companyScopedExists = function (string $table) use ($companyId) {
            return Rule::exists($table, 'id')->where(function ($q) use ($companyId) {
                $q->whereNull('deleted_at');
                if ($companyId) {
                    $q->where(function ($sq) use ($companyId) {
                        $sq->where('company_id', $companyId)->orWhereNull('company_id');
                    });
                }
            });
        };

        $quoteExistsRule = $companyScopedExists('accounts_quotes');
        $itemExistsRule = $companyScopedExists('accounts_items');

        $request->validate([
            'customer_id'              => ($isCreate ? 'required_without:customerId|' : 'nullable|') . 'integer',
            'customerId'               => 'nullable|integer',
            'quote_id'                 => ['nullable', 'integer', $quoteExistsRule],
            'quoteId'                  => ['nullable', 'integer', $quoteExistsRule],
            'sales_order_number'       => ['nullable', 'string', 'max:50', $uniqueNumberRule],
            'salesOrderNumber'         => ['nullable', 'string', 'max:50', $uniqueNumberRule],
            'reference_number'         => 'nullable|string|max:100',
            'referenceNumber'          => 'nullable|string|max:100',
            'order_date'               => 'nullable|string',
            'orderDate'                => 'nullable|string',
            'shipment_date'            => 'nullable|string',
            'shipmentDate'             => 'nullable|string',
            'payment_terms'            => 'nullable|string|max:100',
            'paymentTerms'             => 'nullable|string|max:100',
            'delivery_method'          => 'nullable|string|max:150',
            'deliveryMethod'           => 'nullable|string|max:150',
            'salesperson_id'           => 'nullable|integer',
            'salespersonId'            => 'nullable|integer',
            'salesperson_name'         => 'nullable|string|max:255',
            'salespersonName'          => 'nullable|string|max:255',
            'currency'                 => 'nullable|string|max:20',
            'discount_type'            => 'nullable|string|max:20',
            'discountType'             => 'nullable|string|max:20',
            'discount_value'           => 'nullable|numeric|min:0',
            'discountValue'            => 'nullable|numeric|min:0',
            'discount'                 => 'nullable|numeric|min:0',
            'adjustment'               => 'nullable|numeric',
            'status'                   => ['nullable', 'string', Rule::in(AccountsSalesOrder::STATUSES)],
            'customer_notes'           => 'nullable|string',
            'customerNotes'            => 'nullable|string',
            'terms_and_conditions'     => 'nullable|string',
            'termsAndConditions'       => 'nullable|string',
            'items'                    => ($isCreate ? 'required|' : 'sometimes|') . 'array|min:1',
            'items.*.item_id'          => ['nullable', 'integer', $itemExistsRule],
            'items.*.itemId'           => ['nullable', 'integer', $itemExistsRule],
            'items.*.item_name'        => 'required_without:items.*.itemName|string|max:255',
            'items.*.itemName'         => 'nullable|string|max:255',
            'items.*.description'      => 'nullable|string',
            'items.*.quantity'         => 'nullable|numeric|min:0.01',
            'items.*.qty'              => 'nullable|numeric|min:0.01',
            'items.*.rate'             => 'nullable|numeric|min:0',
            'items.*.currency'         => 'nullable|string|max:20',
            'items.*.gst_percent'      => 'nullable|numeric|min:0|max:100',
            'items.*.gstPercent'       => 'nullable|numeric|min:0|max:100',
            'attachments'              => 'nullable|array|max:' . AccountsSalesOrderAttachment::MAX_FILES,
            'attachments.*'            => 'file|max:' . AccountsSalesOrderAttachment::MAX_FILE_SIZE_KB . '|mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt',
            'deleted_attachment_ids'   => 'nullable|array',
            'deleted_attachment_ids.*' => 'integer',
            'attachment_document_id'   => 'nullable|integer|exists:accounts_documents,id',
        ]);
    }

    private function decodeMultipartJsonFields(Request $request): void
    {
        $this->normalizeDocumentAttachmentInput($request);
        if (is_string($request->input('items'))) {
            $decoded = json_decode($request->input('items'), true);
            if (is_array($decoded)) {
                $request->merge(['items' => $decoded]);
            }
        }

        if (is_string($request->input('deleted_attachment_ids'))) {
            $decoded = json_decode($request->input('deleted_attachment_ids'), true);
            if (is_array($decoded)) {
                $request->merge(['deleted_attachment_ids' => $decoded]);
            }
        }
    }

    private function resolveSalesperson(Request $request, ?int $companyId, ?AccountsSalesOrder $existing = null): array
    {
        $hasId = $request->has('salesperson_id') || $request->has('salespersonId');
        $hasName = $request->has('salesperson_name') || $request->has('salespersonName') || $request->has('salesperson');

        $salespersonId = $hasId
            ? ($request->input('salesperson_id') ?? $request->input('salespersonId'))
            : $existing?->salesperson_id;

        $salespersonName = $hasName
            ? ($request->input('salesperson_name') ?? $request->input('salespersonName') ?? $request->input('salesperson'))
            : $existing?->salesperson_name;

        if ($salespersonId) {
            $emp = Employee::withInactive()
                ->when($companyId, function ($q) use ($companyId) {
                    $q->whereHas('user', fn ($uq) => $uq->where('company_id', $companyId));
                })
                ->find($salespersonId);

            if ($emp) {
                $salespersonName = trim($emp->first_name . ' ' . ($emp->last_name ?? '')) ?: $salespersonName;
            } else {
                $salespersonId = null;
            }
        }

        return [$salespersonId ? (int) $salespersonId : null, $salespersonName ? trim((string) $salespersonName) : null];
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

    private function syncOrderItems(AccountsSalesOrder $salesOrder, array $items): void
    {
        $salesOrder->items()->delete();
        foreach ($items as $item) {
            AccountsSalesOrderItem::create(array_merge($item, ['sales_order_id' => $salesOrder->id]));
        }
    }

    private function storeAttachments(AccountsSalesOrder $salesOrder, array $files, ?int $userId): array
    {
        $storedPaths = [];

        foreach ($files as $file) {
            $storedPath = $file->store("accounts/sales-orders/attachments/{$salesOrder->id}", 'public');
            $storedPaths[] = $storedPath;

            AccountsSalesOrderAttachment::create([
                'sales_order_id' => $salesOrder->id,
                'original_name'  => $file->getClientOriginalName(),
                'file_name'      => basename($storedPath),
                'file_path'      => $storedPath,
                'file_size'      => $file->getSize(),
                'mime_type'      => $file->getClientMimeType(),
                'uploaded_by'    => $userId,
            ]);
        }

        return $storedPaths;
    }

    private function normalizeDiscountType(?string $type): string
    {
        $t = strtolower(trim((string) $type));
        if ($t === '') {
            return 'percent';
        }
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

    private function prepareExportRows($orders): array
    {
        $rows = [];
        foreach ($orders as $o) {
            $rows[] = [
                $o->sales_order_number,
                $o->customer?->display_name ?? $o->customer_name,
                $o->reference_number ?? '-',
                $o->order_date ? $o->order_date->format('Y-m-d') : '-',
                $o->shipment_date ? $o->shipment_date->format('Y-m-d') : '-',
                $o->payment_terms ?? '-',
                $o->delivery_method ?? '-',
                $o->salesperson_name ?? '-',
                $o->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                number_format((float) $o->subtotal, 2),
                number_format((float) $o->discount_amount, 2),
                number_format((float) $o->gst_total, 2),
                number_format((float) $o->adjustment, 2),
                number_format((float) $o->total, 2),
                ucfirst($o->status ?? 'draft'),
                $o->customer_notes ?? '',
                $o->terms_and_conditions ?? '',
            ];
        }
        return $rows;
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

        if (empty($headings)) {
            $export = new AccountsSalesOrderExport($this->prepareExportRows($orders));
            return [$export->headings(), $export->array()];
        }

        $rows = [];
        foreach ($orders as $o) {
            $currency = strtoupper($o->currency ?? \App\Models\RegionalSetting::getDefaultCurrency());
            $row = [];
            foreach ($columnKeys as $normKey) {
                $row[] = match ($normKey) {
                    'order', 'ordernumber', 'orderno', 'salesorder', 'salesordernumber', 'number' => $o->sales_order_number,
                    'customer', 'customername'            => $o->customer?->display_name ?? $o->customer_name,
                    'reference', 'referencenumber', 'ref' => $o->reference_number ?? '-',
                    'date', 'orderdate'                   => $o->order_date ? $o->order_date->format('Y-m-d') : '-',
                    'shipment', 'shipmentdate'            => $o->shipment_date ? $o->shipment_date->format('Y-m-d') : '-',
                    'paymentterms', 'terms'               => $o->payment_terms ?? '-',
                    'deliverymethod', 'delivery'          => $o->delivery_method ?? '-',
                    'salesperson', 'salespersonname'      => $o->salesperson_name ?? '-',
                    'currency'                            => $currency,
                    'subtotal'                            => $currency . ' ' . number_format((float) $o->subtotal, 2),
                    'discount', 'discountamount'          => $currency . ' ' . number_format((float) $o->discount_amount, 2),
                    'gst', 'gsttotal'                     => $currency . ' ' . number_format((float) $o->gst_total, 2),
                    'adjustment'                          => $currency . ' ' . number_format((float) $o->adjustment, 2),
                    'amount', 'total', 'totalprice'       => $currency . ' ' . number_format((float) $o->total, 2),
                    'status'                              => ucfirst($o->status ?? 'draft'),
                    'notes', 'customernotes'              => $o->customer_notes ?? '',
                    'termsandconditions'                  => $o->terms_and_conditions ?? '',
                    default                               => $o->{$normKey} ?? ($o->getAttribute($normKey) ?? '-')
                };
            }
            $rows[] = $row;
        }

        return [$headings, $rows];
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

<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsCreditNoteExport;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsCreditNoteImport;
use App\Mail\AccountsCreditNoteMail;
use App\Models\AccountsCreditNote;
use App\Models\AccountsCreditNoteItem;
use App\Models\AccountsCreditNoteNumberPreference;
use App\Models\AccountsCustomer;
use App\Models\AccountsItem;
use App\Models\Employee;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class CreditNoteApiController extends ApiController
{
    private const DEFAULT_SALES_ACCOUNTS = [
        'Sales',
        'Discount',
        'General Income',
        'Interest Income',
        'Late Fee Income',
        'Other Charges',
        'Shipping Charge',
    ];

    private const DEFAULT_RECEIVABLE_ACCOUNTS = [
        ['value' => 'Accounts Receivable', 'label' => 'Accounts Receivable'],
    ];

    /**
     * List credit notes with search, status filter, sorting, pagination, and KPI summary.
     */
    public function index(Request $request): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $query = $this->buildFilteredQuery($request, $companyId);

        $perPage = max(1, (int) $request->input('per_page', 15));
        $creditNotes = $query->paginate($perPage);

        $statusCounts = AccountsCreditNote::forCompany($companyId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $openCreditsRemaining = (float) AccountsCreditNote::forCompany($companyId)
            ->where('status', AccountsCreditNote::STATUS_OPEN)
            ->sum('credits_remaining');

        $summary = [
            'total_credit_notes'      => (int) $statusCounts->sum(),
            'drafts'                  => (int) ($statusCounts[AccountsCreditNote::STATUS_DRAFT] ?? 0),
            'open'                    => (int) ($statusCounts[AccountsCreditNote::STATUS_OPEN] ?? 0),
            'closed'                  => (int) ($statusCounts[AccountsCreditNote::STATUS_CLOSED] ?? 0),
            'void'                    => (int) ($statusCounts[AccountsCreditNote::STATUS_VOID] ?? 0),
            'total_credits_remaining' => round($openCreditsRemaining, 2),
        ];

        $paginated = $creditNotes->toArray();
        $paginated['summary'] = $summary;

        return $this->success($paginated);
    }

    /**
     * Form options for creating/editing a credit note.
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
                'receivable_account',
                'unused_credits',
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
            $itemsQuery->where('type', ucfirst(strtolower((string) $request->item_type)));
        }

        $items = $itemsQuery->select([
            'id',
            'name',
            'type',
            'usage_unit',
            'selling_price',
            'selling_currency',
            'sales_account',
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

        $customSalesAccounts = AccountsCreditNoteItem::query()
            ->whereHas('creditNote', fn ($q) => $q->forCompany($companyId))
            ->whereNotNull('account')
            ->where('account', '!=', '')
            ->distinct()
            ->pluck('account')
            ->toArray();

        $salesAccounts = array_values(array_unique(array_merge(
            self::DEFAULT_SALES_ACCOUNTS,
            $customSalesAccounts
        )));

        $pref = AccountsCreditNoteNumberPreference::getOrCreateForCompany($companyId);

        return $this->success([
            'customers'               => $customers,
            'items'                   => $items,
            'salespersons'            => $salespersons,
            'accounts_receivable'     => self::DEFAULT_RECEIVABLE_ACCOUNTS,
            'sales_accounts'          => $salesAccounts,
            'next_credit_note_number' => $pref->is_auto_generate ? $pref->formatNumber() : '',
            'number_preferences'      => [
                'is_auto_generate'        => $pref->is_auto_generate,
                'prefix'                  => $pref->prefix,
                'next_number'             => $pref->formattedNextSequence(),
                'restart_fiscal_year'     => $pref->restart_fiscal_year,
                'fiscal_year_start_month' => $pref->fiscal_year_start_month,
            ],
            'currencies' => ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'],
            'statuses'   => AccountsCreditNote::STATUSES,
            'sort_options' => [
                ['value' => 'newest', 'label' => 'Newest First'],
                ['value' => 'oldest', 'label' => 'Oldest First'],
                ['value' => 'highest_amount', 'label' => 'Highest Amount'],
                ['value' => 'lowest_amount', 'label' => 'Lowest Amount'],
            ],
            'defaults' => [
                'credit_note_date'     => now()->format('Y-m-d'),
                'accounts_receivable'  => 'Accounts Receivable',
                'item_account'         => 'Sales',
                'currency'             => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'discount_type'        => 'percent',
                'customer_notes'       => '',
                'terms_and_conditions' => '',
            ],
        ]);
    }

    /**
     * Fetch full customer details when selecting a customer on the Credit Note form.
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
            'id'                 => $customer->id,
            'display_name'       => $customer->display_name,
            'company_name'       => $customer->company_name,
            'email'              => $customer->email,
            'work_phone'         => $customer->work_phone,
            'mobile'             => $customer->mobile,
            'gstin_pan'          => $customer->gstin_pan,
            'base_currency'      => $customer->base_currency,
            'currencies'         => $customer->currencies,
            'exchange_rates'     => $customer->exchange_rates,
            'payment_terms'      => $customer->payment_terms,
            'receivable_account' => $customer->receivable_account,
            'unused_credits'     => $customer->unused_credits,
            'billing_address'    => $customer->billing_address,
            'shipping_address'   => $customer->shipping_address,
            'contact_persons'    => $customer->contactPersons,
        ]);
    }

    /**
     * Get credit note numbering preferences for the current company.
     */
    public function numberPreferences(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $pref = AccountsCreditNoteNumberPreference::getOrCreateForCompany($companyId);

        return $this->success([
            'is_auto_generate'        => $pref->is_auto_generate,
            'prefix'                  => $pref->prefix,
            'next_number'             => $pref->formattedNextSequence(),
            'next_credit_note_number' => $pref->is_auto_generate ? $pref->formatNumber() : '',
            'restart_fiscal_year'     => $pref->restart_fiscal_year,
            'fiscal_year_start_month' => $pref->fiscal_year_start_month,
        ]);
    }

    /**
     * Update credit note numbering preferences.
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

        $pref = AccountsCreditNoteNumberPreference::getOrCreateForCompany($companyId);

        $nextNumberInput = $request->input('next_number') ?? $request->input('nextNumber');
        $nextNumber = $nextNumberInput !== null ? max(1, (int) ltrim((string) $nextNumberInput, '0') ?: 1) : $pref->next_number;

        $restartFy = $request->has('restart_fiscal_year')
            ? $request->boolean('restart_fiscal_year')
            : ($request->has('restartFiscalYear') ? $request->boolean('restartFiscalYear') : $pref->restart_fiscal_year);

        $pref->update([
            'is_auto_generate'        => $isAuto,
            'prefix'                  => $request->input('prefix', $pref->prefix) ?? AccountsCreditNoteNumberPreference::DEFAULT_PREFIX,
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
            'next_credit_note_number' => $fresh->is_auto_generate ? $fresh->formatNumber() : '',
            'restart_fiscal_year'     => $fresh->restart_fiscal_year,
            'fiscal_year_start_month' => $fresh->fiscal_year_start_month,
        ], 'Credit note number preferences updated successfully');
    }

    /**
     * Store a newly created credit note.
     */
    public function store(Request $request): JsonResponse
    {
        $this->decodeMultipartJsonFields($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $this->validateCreditNoteRequest($request, $companyId);

        $customerId = $request->input('customer_id') ?? $request->input('customerId');
        $customer = AccountsCustomer::where(function ($q) use ($companyId) {
            if ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            }
        })->find($customerId);

        if (!$customer) {
            return $this->error('Selected customer not found', 404);
        }

        $rawDate = $request->input('credit_note_date') ?? $request->input('creditNoteDate');
        $creditNoteDate = $rawDate ? $this->parseDateInput($rawDate) : now()->format('Y-m-d');
        if ($rawDate && !$creditNoteDate) {
            return $this->error('Invalid credit note date format.', 422);
        }

        $pref = AccountsCreditNoteNumberPreference::getOrCreateForCompany($companyId);
        $manualNumber = trim((string) ($request->input('credit_note_number') ?? $request->input('creditNoteNumber') ?? ''));

        if (!$pref->is_auto_generate && $manualNumber === '') {
            return $this->error('Credit note number is required when manual numbering is enabled.', 422);
        }

        [$salespersonId, $salespersonName] = $this->resolveSalesperson($request, $companyId);

        $itemsInput = $request->input('items', []);
        $currency = strtoupper((string) $request->input('currency', $customer->base_currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
        $discountType = $this->normalizeDiscountType($request->input('discount_type') ?? $request->input('discountType'));
        $discountValue = (float) ($request->input('discount_value') ?? $request->input('discountValue') ?? $request->input('discount') ?? 0);
        $adjustment = (float) ($request->input('adjustment', 0));

        $computed = $this->computeTotals($itemsInput, $discountType, $discountValue, $adjustment, $currency, $companyId);
        if ($computed['total'] < 0) {
            return $this->error('Credit note total cannot be negative.', 422);
        }

        $status = strtolower((string) $request->input('status', AccountsCreditNote::STATUS_DRAFT));
        if (!in_array($status, AccountsCreditNote::STATUSES, true)) {
            $status = AccountsCreditNote::STATUS_DRAFT;
        }

        $creditsUsed = 0.00;
        $creditsRemaining = AccountsCreditNote::computeCreditsRemaining($status, $computed['total'], $creditsUsed);
        $accountsReceivable = trim((string) (
            $request->input('accounts_receivable')
            ?? $request->input('accountsReceivable')
            ?? $request->input('receivable_account')
            ?? $request->input('receivableAccount')
            ?? $customer->receivable_account
            ?? 'Accounts Receivable'
        )) ?: 'Accounts Receivable';

        try {
            $creditNote = DB::transaction(function () use (
                $companyId,
                $user,
                $customer,
                $pref,
                $manualNumber,
                $request,
                $creditNoteDate,
                $accountsReceivable,
                $salespersonId,
                $salespersonName,
                $currency,
                $discountType,
                $discountValue,
                $adjustment,
                $computed,
                $creditsUsed,
                $creditsRemaining,
                $status
            ) {
                $cnNumber = ($pref->is_auto_generate && ($manualNumber === '' || $manualNumber === $pref->formatNumber()))
                    ? AccountsCreditNoteNumberPreference::generateAndIncrement($companyId, Carbon::parse($creditNoteDate))
                    : $manualNumber;

                $creditNote = AccountsCreditNote::create([
                    'company_id'           => $companyId,
                    'customer_id'          => $customer->id,
                    'customer_name'        => $customer->display_name,
                    'credit_note_number'   => $cnNumber,
                    'reference_number'     => $request->input('reference_number') ?? $request->input('referenceNumber'),
                    'subject'              => $request->input('subject'),
                    'credit_note_date'     => $creditNoteDate,
                    'accounts_receivable'  => $accountsReceivable,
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
                    'credits_used'         => $creditsUsed,
                    'credits_remaining'    => $creditsRemaining,
                    'status'               => $status,
                    'customer_notes'       => $request->input('customer_notes') ?? $request->input('customerNotes'),
                    'terms_and_conditions' => $request->input('terms_and_conditions') ?? $request->input('termsAndConditions'),
                    'source'               => 'user',
                    'created_by'           => $user?->id,
                    'updated_by'           => $user?->id,
                ]);

                $this->syncItems($creditNote, $computed['items']);

                if ($status === AccountsCreditNote::STATUS_OPEN && $creditsRemaining > 0) {
                    $this->adjustCustomerUnusedCredits($customer->id, $creditsRemaining);
                }

                return $creditNote->load(['customer', 'salesperson', 'items']);
            });

            return $this->success($creditNote, 'Credit note created successfully', 201);
        } catch (\Throwable $e) {
            return $this->error('Failed to create credit note: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Display a specific credit note with customer, salesperson, and line items.
     */
    public function show($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $creditNote = AccountsCreditNote::with([
            'customer.contactPersons',
            'salesperson',
            'items.item',
            'creator',
            'updater',
        ])
            ->forCompany($companyId)
            ->find($id);

        if (!$creditNote) {
            return $this->error('Credit note not found', 404);
        }

        return $this->success($creditNote);
    }

    /**
     * Update an existing credit note and its line items.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $this->decodeMultipartJsonFields($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $creditNote = AccountsCreditNote::forCompany($companyId)->find($id);
        if (!$creditNote) {
            return $this->error('Credit note not found', 404);
        }

        if (in_array($creditNote->status, [AccountsCreditNote::STATUS_CLOSED, AccountsCreditNote::STATUS_VOID], true)) {
            return $this->error("Cannot edit a credit note in '{$creditNote->status}' status.", 422);
        }

        $this->validateCreditNoteRequest($request, $companyId, $creditNote->id);

        $customerId = $request->input('customer_id') ?? $request->input('customerId') ?? $creditNote->customer_id;
        $customer = AccountsCustomer::withTrashed()
            ->where(function ($q) use ($companyId) {
                if ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                }
            })->find($customerId);

        if (!$customer) {
            return $this->error('Selected customer not found', 404);
        }

        $rawDate = $request->input('credit_note_date') ?? $request->input('creditNoteDate');
        $creditNoteDate = $rawDate !== null
            ? $this->parseDateInput($rawDate)
            : $creditNote->credit_note_date?->format('Y-m-d');
        if ($rawDate && !$creditNoteDate) {
            return $this->error('Invalid credit note date format.', 422);
        }

        [$salespersonId, $salespersonName] = $this->resolveSalesperson($request, $companyId, $creditNote);

        $currency = strtoupper((string) $request->input('currency', $creditNote->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
        $discountType = $request->has('discount_type') || $request->has('discountType')
            ? $this->normalizeDiscountType($request->input('discount_type') ?? $request->input('discountType'))
            : $creditNote->discount_type;
        $discountValue = (float) ($request->input('discount_value') ?? $request->input('discountValue') ?? $request->input('discount') ?? $creditNote->discount_value);
        $adjustment = $request->has('adjustment') ? (float) $request->input('adjustment') : (float) $creditNote->adjustment;

        $itemsInput = $request->has('items')
            ? $request->input('items', [])
            : $creditNote->items()->get()->map(fn ($i) => [
                'item_id'     => $i->item_id,
                'item_name'   => $i->item_name,
                'description' => $i->description,
                'account'     => $i->account,
                'quantity'    => $i->quantity,
                'rate'        => $i->rate,
                'currency'    => $i->currency,
                'gst_percent' => $i->gst_percent,
            ])->toArray();

        $computed = $this->computeTotals($itemsInput, $discountType, $discountValue, $adjustment, $currency, $companyId);
        if ($computed['total'] < 0) {
            return $this->error('Credit note total cannot be negative.', 422);
        }

        $status = $request->filled('status')
            ? strtolower((string) $request->input('status'))
            : $creditNote->status;

        if (!in_array($status, AccountsCreditNote::STATUSES, true)) {
            return $this->error('Invalid credit note status.', 422);
        }

        if ($status !== $creditNote->status && !$creditNote->canTransitionTo($status)) {
            return $this->error("Cannot change credit note status from '{$creditNote->status}' to '{$status}'.", 422);
        }

        $creditsUsed = (float) $creditNote->credits_used;
        if ($computed['total'] < $creditsUsed) {
            return $this->error('Total cannot be less than credits already used (' . number_format($creditsUsed, 2) . ').', 422);
        }

        if ($status !== $creditNote->status && in_array($status, [AccountsCreditNote::STATUS_DRAFT, AccountsCreditNote::STATUS_VOID], true) && $creditsUsed > 0) {
            return $this->error("Cannot change status to '{$status}' after credits have been applied or refunded.", 422);
        }

        $newRemaining = AccountsCreditNote::computeCreditsRemaining($status, $computed['total'], $creditsUsed);

        try {
            $updated = DB::transaction(function () use (
                $creditNote,
                $user,
                $customer,
                $request,
                $creditNoteDate,
                $salespersonId,
                $salespersonName,
                $currency,
                $discountType,
                $discountValue,
                $adjustment,
                $computed,
                $newRemaining,
                $status
            ) {
                $oldStatus = $creditNote->status;
                $oldCustomerId = $creditNote->customer_id;
                $oldOpenContribution = $oldStatus === AccountsCreditNote::STATUS_OPEN ? (float) $creditNote->credits_remaining : 0.00;
                $newOpenContribution = $status === AccountsCreditNote::STATUS_OPEN ? $newRemaining : 0.00;

                $creditNote->update([
                    'customer_id'          => $customer->id,
                    'customer_name'        => $customer->display_name,
                    'credit_note_number'   => trim((string) ($request->input('credit_note_number') ?? $request->input('creditNoteNumber') ?? $creditNote->credit_note_number)),
                    'reference_number'     => $request->has('reference_number') || $request->has('referenceNumber')
                        ? ($request->input('reference_number') ?? $request->input('referenceNumber'))
                        : $creditNote->reference_number,
                    'subject'              => $request->has('subject') ? $request->input('subject') : $creditNote->subject,
                    'credit_note_date'     => $creditNoteDate,
                    'accounts_receivable'  => $request->input('accounts_receivable')
                        ?? $request->input('accountsReceivable')
                        ?? $request->input('receivable_account')
                        ?? $request->input('receivableAccount')
                        ?? $creditNote->accounts_receivable,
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
                    'credits_remaining'    => $newRemaining,
                    'status'               => $status,
                    'customer_notes'       => $request->has('customer_notes') || $request->has('customerNotes')
                        ? ($request->input('customer_notes') ?? $request->input('customerNotes'))
                        : $creditNote->customer_notes,
                    'terms_and_conditions' => $request->has('terms_and_conditions') || $request->has('termsAndConditions')
                        ? ($request->input('terms_and_conditions') ?? $request->input('termsAndConditions'))
                        : $creditNote->terms_and_conditions,
                    'updated_by'           => $user?->id,
                ]);

                if ($request->has('items')) {
                    $this->syncItems($creditNote, $computed['items']);
                }

                if ($oldCustomerId === $customer->id) {
                    $delta = round($newOpenContribution - $oldOpenContribution, 2);
                    if ($delta != 0.00) {
                        $this->adjustCustomerUnusedCredits($customer->id, $delta);
                    }
                } else {
                    if ($oldOpenContribution > 0) {
                        $this->adjustCustomerUnusedCredits($oldCustomerId, -$oldOpenContribution);
                    }
                    if ($newOpenContribution > 0) {
                        $this->adjustCustomerUnusedCredits($customer->id, $newOpenContribution);
                    }
                }

                return $creditNote->fresh(['customer', 'salesperson', 'items']);
            });

            return $this->success($updated, 'Credit note updated successfully');
        } catch (\Throwable $e) {
            return $this->error('Failed to update credit note: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Update only the credit note status with transition validation and unused_credits sync.
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $creditNote = AccountsCreditNote::forCompany($companyId)->find($id);
        if (!$creditNote) {
            return $this->error('Credit note not found', 404);
        }

        $request->validate([
            'status' => ['required', 'string', Rule::in(AccountsCreditNote::STATUSES)],
        ]);

        $newStatus = strtolower((string) $request->input('status'));

        if (!$creditNote->canTransitionTo($newStatus)) {
            return $this->error("Cannot change credit note status from '{$creditNote->status}' to '{$newStatus}'.", 422);
        }

        if ($newStatus === $creditNote->status) {
            return $this->success($creditNote->fresh(), 'Credit note status updated successfully');
        }

        $creditsUsed = (float) $creditNote->credits_used;
        if (in_array($newStatus, [AccountsCreditNote::STATUS_DRAFT, AccountsCreditNote::STATUS_VOID], true) && $creditsUsed > 0) {
            return $this->error("Cannot change status to '{$newStatus}' after credits have been applied or refunded.", 422);
        }

        $total = (float) $creditNote->total;
        if ($creditNote->status === AccountsCreditNote::STATUS_CLOSED && $newStatus === AccountsCreditNote::STATUS_OPEN && $creditsUsed >= $total && $total > 0) {
            return $this->error('Cannot reopen a fully utilized credit note.', 422);
        }

        $newRemaining = AccountsCreditNote::computeCreditsRemaining($newStatus, $total, $creditsUsed);

        $updated = DB::transaction(function () use ($creditNote, $newStatus, $newRemaining, $user) {
            $oldOpenContribution = $creditNote->status === AccountsCreditNote::STATUS_OPEN
                ? (float) $creditNote->credits_remaining
                : 0.00;
            $newOpenContribution = $newStatus === AccountsCreditNote::STATUS_OPEN
                ? $newRemaining
                : 0.00;

            $creditNote->update([
                'status'            => $newStatus,
                'credits_remaining' => $newRemaining,
                'updated_by'        => $user?->id,
            ]);

            $delta = round($newOpenContribution - $oldOpenContribution, 2);
            if ($delta != 0.00) {
                $this->adjustCustomerUnusedCredits($creditNote->customer_id, $delta);
            }

            return $creditNote->fresh();
        });

        return $this->success($updated, 'Credit note status updated successfully');
    }

    /**
     * Soft delete a credit note.
     */
    public function destroy($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $creditNote = AccountsCreditNote::forCompany($companyId)->find($id);
        if (!$creditNote) {
            return $this->error('Credit note not found', 404);
        }

        if ((float) $creditNote->credits_used > 0) {
            return $this->error('Cannot delete a credit note that has applied or refunded credits.', 422);
        }

        DB::transaction(function () use ($creditNote) {
            if ($creditNote->status === AccountsCreditNote::STATUS_OPEN && (float) $creditNote->credits_remaining > 0) {
                $this->adjustCustomerUnusedCredits($creditNote->customer_id, -(float) $creditNote->credits_remaining);
            }

            $creditNote->delete();
        });

        return $this->success(null, 'Credit note deleted successfully');
    }

    /**
     * Download single printable Credit Note PDF.
     */
    public function downloadPdf(Request $request, $id)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        $creditNote = AccountsCreditNote::with(['customer', 'items', 'salesperson'])
            ->forCompany($companyId)
            ->find($id);

        if (!$creditNote) {
            return $this->error('Credit note not found', 404);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $pdf = Pdf::loadView('pdf.accounts_credit_note', ['creditNote' => $creditNote])
            ->setPaper('a4', 'portrait');

        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '_', $creditNote->credit_note_number);
        return $pdf->download("credit_note_{$safeNumber}.pdf");
    }

    /**
     * Get pre-filled email metadata for sending a Credit Note.
     */
    public function emailPreview($id): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $creditNote = AccountsCreditNote::with('customer')
            ->forCompany($companyId)
            ->find($id);

        if (!$creditNote) {
            return $this->error('Credit note not found', 404);
        }

        $creditNoteNumber = $creditNote->credit_note_number ?? ('#' . $creditNote->id);
        $customerName = $creditNote->customer?->display_name ?? $creditNote->customer_name;
        $toEmail = $creditNote->customer?->email ?? '';
        $dateFormatted = $creditNote->credit_note_date ? $creditNote->credit_note_date->format('d/m/Y') : now()->format('d/m/Y');

        $subject = "Credit Note {$creditNoteNumber}";
        $message = "Dear {$customerName},\n\n"
            . "Please find attached credit note {$creditNoteNumber} dated {$dateFormatted}.\n\n"
            . "Kindly review and let us know if you have any questions.";

        return $this->success([
            'to'                 => $toEmail,
            'cc'                 => '',
            'subject'            => $subject,
            'message'            => $message,
            'attach_pdf'         => true,
            'credit_note_number' => $creditNoteNumber,
            'customer_name'      => $customerName,
            'credit_note_date'   => $dateFormatted,
        ]);
    }

    /**
     * Send Credit Note as email (with optional PDF attachment) and mark draft credit notes as open.
     */
    public function sendEmail(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $creditNote = AccountsCreditNote::with(['customer', 'items', 'salesperson'])
            ->forCompany($companyId)
            ->find($id);

        if (!$creditNote) {
            return $this->error('Credit note not found', 404);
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
        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '_', $creditNote->credit_note_number ?? (string) $creditNote->id);
        $pdfFilename = "CreditNote_{$safeNumber}.pdf";

        if ($attachPdf) {
            $pdf = Pdf::loadView('pdf.accounts_credit_note', ['creditNote' => $creditNote])
                ->setPaper('a4', 'portrait');
            $pdfContent = $pdf->output();
        }

        try {
            $mail = Mail::to($toEmails);
            if (!empty($ccEmails)) {
                $mail->cc($ccEmails);
            }

            $mail->send(new AccountsCreditNoteMail(
                $creditNote,
                (string) $request->input('subject'),
                (string) $request->input('message'),
                $pdfContent,
                $pdfFilename
            ));

            if ($creditNote->status === AccountsCreditNote::STATUS_DRAFT) {
                $newRemaining = AccountsCreditNote::computeCreditsRemaining(
                    AccountsCreditNote::STATUS_OPEN,
                    (float) $creditNote->total,
                    (float) $creditNote->credits_used
                );

                DB::transaction(function () use ($creditNote, $newRemaining, $user) {
                    $creditNote->update([
                        'status'            => AccountsCreditNote::STATUS_OPEN,
                        'credits_remaining' => $newRemaining,
                        'updated_by'        => $user?->id,
                    ]);

                    if ($newRemaining != 0.00) {
                        $this->adjustCustomerUnusedCredits($creditNote->customer_id, $newRemaining);
                    }
                });

                $creditNote->refresh();
            }

            return $this->success([
                'credit_note_id'     => $creditNote->id,
                'credit_note_number' => $creditNote->credit_note_number,
                'status'             => $creditNote->status,
                'credits_remaining'  => (float) $creditNote->credits_remaining,
                'to'                 => $toEmails,
                'cc'                 => $ccEmails,
            ], 'Credit note email sent successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to send credit note email: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Unified Export for Credit Notes list (xlsx, csv, pdf).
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
     * Export Credit Notes list to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        $creditNotes = $this->buildFilteredQuery($request, $companyId)->get();
        $rows = $this->prepareExportRows($creditNotes);
        $filename = 'accounts_credit_notes_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsCreditNoteExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsCreditNoteExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Credit Notes list to PDF (supports dynamic columns[]).
     */
    public function exportPdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $companyId = auth('api')->user()?->company_id;

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $creditNotes = $this->buildFilteredQuery($request, $companyId)->get();
        $requestedColumns = $request->input('columns');

        if (!empty($requestedColumns) && is_array($requestedColumns)) {
            [$headings, $rows] = $this->prepareCustomPdfRows($creditNotes, $requestedColumns);
        } else {
            $export = new AccountsCreditNoteExport($this->prepareExportRows($creditNotes));
            $headings = $export->headings();
            $rows = $export->array();
        }

        $filename = 'accounts_credit_notes_' . now()->format('YmdHis') . '.pdf';

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data'     => $rows,
            'headings' => $headings,
            'title'    => 'Accounts Credit Notes Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    /**
     * Import Credit Notes from Excel/CSV.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsCreditNoteImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count'  => $importer->getSkippedCount(),
                'errors'         => $importer->getErrors(),
            ], 'Credit notes imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import credit notes: ' . $e->getMessage(), 422);
        }
    }

    // ── Private Helpers ────────────────────────────────────────────────────────

    private function buildFilteredQuery(Request $request, ?int $companyId)
    {
        $query = AccountsCreditNote::with([
            'customer:id,display_name,company_name,email',
            'salesperson:id,first_name,last_name',
        ])->forCompany($companyId);

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('credit_note_number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('salesperson_name', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('display_name', 'like', "%{$search}%")
                            ->orWhere('company_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status')) {
            $statusFilter = strtolower((string) $request->input('status'));
            if (!in_array($statusFilter, ['any', 'all'], true)) {
                $query->where('status', $statusFilter);
            }
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->input('customer_id'));
        }

        if ($request->filled('salesperson_id')) {
            $query->where('salesperson_id', $request->input('salesperson_id'));
        }

        if ($request->filled('accounts_receivable')) {
            $query->where('accounts_receivable', $request->input('accounts_receivable'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('credit_note_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('credit_note_date', '<=', $request->input('date_to'));
        }

        if ($request->filled('min_amount') && is_numeric($request->input('min_amount'))) {
            $query->where('total', '>=', (float) $request->input('min_amount'));
        }

        if ($request->filled('max_amount') && is_numeric($request->input('max_amount'))) {
            $query->where('total', '<=', (float) $request->input('max_amount'));
        }

        if ($request->has('has_remaining_credits') && $request->boolean('has_remaining_credits')) {
            $query->where('credits_remaining', '>', 0);
        }

        $sort = strtolower((string) $request->input('sort', 'newest'));
        $sortByRaw = $request->input('sort_by');
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $sortColumnMap = [
            'credit_note_number' => 'credit_note_number',
            'credit_note'        => 'credit_note_number',
            'number'             => 'credit_note_number',
            'customer_name'      => 'customer_name',
            'customer'           => 'customer_name',
            'credit_note_date'   => 'credit_note_date',
            'date'               => 'credit_note_date',
            'total'              => 'total',
            'amount'             => 'total',
            'credits_remaining'  => 'credits_remaining',
            'remaining_credits'  => 'credits_remaining',
            'balance'            => 'credits_remaining',
            'status'             => 'status',
            'created_at'         => 'created_at',
        ];

        $mappedColumn = $sortByRaw ? ($sortColumnMap[strtolower((string) $sortByRaw)] ?? null) : null;

        if ($mappedColumn) {
            $query->orderBy($mappedColumn, $sortDir)->orderBy('id', $sortDir);
        } else {
            match ($sort) {
                'oldest', 'oldest_first'    => $query->orderBy('credit_note_date', 'asc')->orderBy('id', 'asc'),
                'highest_amount', 'highest' => $query->orderBy('total', 'desc')->orderBy('id', 'desc'),
                'lowest_amount', 'lowest'   => $query->orderBy('total', 'asc')->orderBy('id', 'asc'),
                default                     => $query->orderBy('credit_note_date', 'desc')->orderBy('id', 'desc'),
            };
        }

        return $query;
    }

    private function validateCreditNoteRequest(Request $request, ?int $companyId, ?int $ignoreId = null): void
    {
        $uniqueNumberRule = Rule::unique('accounts_credit_notes', 'credit_note_number')
            ->where(function ($q) use ($companyId) {
                $q->whereNull('deleted_at');
                if ($companyId === null) {
                    $q->whereNull('company_id');
                } else {
                    $q->where('company_id', $companyId);
                }
            });

        if ($ignoreId !== null) {
            $uniqueNumberRule->ignore($ignoreId);
        }

        $isCreate = $ignoreId === null;

        $itemExistsRule = Rule::exists('accounts_items', 'id')->where(function ($q) use ($companyId) {
            $q->whereNull('deleted_at');
            if ($companyId) {
                $q->where(function ($sq) use ($companyId) {
                    $sq->where('company_id', $companyId)->orWhereNull('company_id');
                });
            }
        });

        $request->validate([
            'customer_id'          => ($isCreate ? 'required_without:customerId|' : 'nullable|') . 'integer',
            'customerId'           => 'nullable|integer',
            'credit_note_number'   => ['nullable', 'string', 'max:50', $uniqueNumberRule],
            'creditNoteNumber'     => ['nullable', 'string', 'max:50', $uniqueNumberRule],
            'reference_number'     => 'nullable|string|max:100',
            'referenceNumber'      => 'nullable|string|max:100',
            'subject'              => 'nullable|string|max:500',
            'credit_note_date'     => 'nullable|string',
            'creditNoteDate'       => 'nullable|string',
            'accounts_receivable'  => 'nullable|string|max:100',
            'accountsReceivable'   => 'nullable|string|max:100',
            'receivable_account'   => 'nullable|string|max:100',
            'receivableAccount'    => 'nullable|string|max:100',
            'salesperson_id'       => 'nullable|integer',
            'salespersonId'        => 'nullable|integer',
            'salesperson_name'     => 'nullable|string|max:255',
            'salespersonName'      => 'nullable|string|max:255',
            'currency'             => 'nullable|string|max:20',
            'discount_type'        => 'nullable|string|max:20',
            'discountType'         => 'nullable|string|max:20',
            'discount_value'       => 'nullable|numeric|min:0',
            'discountValue'        => 'nullable|numeric|min:0',
            'discount'             => 'nullable|numeric|min:0',
            'adjustment'           => 'nullable|numeric',
            'status'               => ['nullable', 'string', Rule::in(AccountsCreditNote::STATUSES)],
            'customer_notes'       => 'nullable|string',
            'customerNotes'        => 'nullable|string',
            'terms_and_conditions' => 'nullable|string',
            'termsAndConditions'   => 'nullable|string',
            'items'                => ($isCreate ? 'required|' : 'sometimes|') . 'array|min:1',
            'items.*.item_id'      => ['nullable', 'integer', $itemExistsRule],
            'items.*.itemId'       => ['nullable', 'integer', $itemExistsRule],
            'items.*.item_name'    => 'required_without:items.*.itemName|string|max:255',
            'items.*.itemName'     => 'nullable|string|max:255',
            'items.*.description'  => 'nullable|string',
            'items.*.account'      => 'nullable|string|max:150',
            'items.*.quantity'     => 'nullable|numeric|min:0.01',
            'items.*.qty'          => 'nullable|numeric|min:0.01',
            'items.*.rate'         => 'nullable|numeric|min:0',
            'items.*.currency'     => 'nullable|string|max:20',
            'items.*.gst_percent'  => 'nullable|numeric|min:0|max:100',
            'items.*.gstPercent'   => 'nullable|numeric|min:0|max:100',
        ]);
    }

    private function decodeMultipartJsonFields(Request $request): void
    {
        if (is_string($request->input('items'))) {
            $decoded = json_decode($request->input('items'), true);
            if (is_array($decoded)) {
                $request->merge(['items' => $decoded]);
            }
        }
    }

    private function resolveSalesperson(Request $request, ?int $companyId, ?AccountsCreditNote $existing = null): array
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
        string $defaultCurrency,
        ?int $companyId = null
    ): array {
        $subtotal = 0.00;
        $gstTotal = 0.00;
        $normalizedItems = [];

        $itemIds = collect($itemsInput)
            ->map(fn ($row) => $row['item_id'] ?? $row['itemId'] ?? null)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $catalogAccounts = [];
        if (!empty($itemIds)) {
            $catalogAccounts = AccountsItem::query()
                ->whereIn('id', $itemIds)
                ->when($companyId, function ($q) use ($companyId) {
                    $q->where(function ($sq) use ($companyId) {
                        $sq->where('company_id', $companyId)->orWhereNull('company_id');
                    });
                })
                ->pluck('sales_account', 'id')
                ->toArray();
        }

        foreach ($itemsInput as $index => $row) {
            $qty = (float) ($row['quantity'] ?? $row['qty'] ?? 1);
            $rate = (float) ($row['rate'] ?? 0);
            $gstPercent = (float) ($row['gst_percent'] ?? $row['gstPercent'] ?? 0);
            $itemCurrency = strtoupper((string) ($row['currency'] ?? $defaultCurrency));
            $itemId = $row['item_id'] ?? $row['itemId'] ?? null;

            $account = trim((string) ($row['account'] ?? ''));
            if ($account === '') {
                $account = ($itemId && !empty($catalogAccounts[$itemId])) ? $catalogAccounts[$itemId] : 'Sales';
            }

            $amount = round($qty * $rate, 2);
            $gstAmount = round($amount * ($gstPercent / 100), 2);

            $subtotal += $amount;
            $gstTotal += $gstAmount;

            $normalizedItems[] = [
                'item_id'     => $itemId,
                'item_name'   => trim((string) ($row['item_name'] ?? $row['itemName'] ?? 'Item')),
                'description' => $row['description'] ?? null,
                'account'     => $account,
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

    private function syncItems(AccountsCreditNote $creditNote, array $items): void
    {
        $creditNote->items()->delete();
        foreach ($items as $item) {
            AccountsCreditNoteItem::create(array_merge($item, ['credit_note_id' => $creditNote->id]));
        }
    }

    private function adjustCustomerUnusedCredits(?int $customerId, float $delta): void
    {
        if (!$customerId || $delta == 0.00) {
            return;
        }

        $customer = AccountsCustomer::withTrashed()->lockForUpdate()->find($customerId);
        if (!$customer) {
            return;
        }

        $newUnused = round(max(0.00, (float) $customer->unused_credits + $delta), 2);
        $customer->update(['unused_credits' => $newUnused]);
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

    private function prepareExportRows($creditNotes): array
    {
        $rows = [];
        foreach ($creditNotes as $cn) {
            $rows[] = [
                $cn->credit_note_number,
                $cn->customer?->display_name ?? $cn->customer_name,
                $cn->reference_number ?? '-',
                $cn->subject ?? '-',
                $cn->credit_note_date ? $cn->credit_note_date->format('Y-m-d') : '-',
                $cn->accounts_receivable ?? 'Accounts Receivable',
                $cn->salesperson_name ?? '-',
                $cn->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                number_format((float) $cn->subtotal, 2),
                number_format((float) $cn->discount_amount, 2),
                number_format((float) $cn->gst_total, 2),
                number_format((float) $cn->adjustment, 2),
                number_format((float) $cn->total, 2),
                number_format((float) $cn->credits_remaining, 2),
                ucfirst($cn->status ?? 'draft'),
                $cn->customer_notes ?? '',
                $cn->terms_and_conditions ?? '',
            ];
        }
        return $rows;
    }

    private function prepareCustomPdfRows($creditNotes, array $requestedColumns): array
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
            $export = new AccountsCreditNoteExport($this->prepareExportRows($creditNotes));
            return [$export->headings(), $export->array()];
        }

        $rows = [];
        foreach ($creditNotes as $cn) {
            $currency = strtoupper($cn->currency ?? \App\Models\RegionalSetting::getDefaultCurrency());
            $row = [];
            foreach ($columnKeys as $normKey) {
                $row[] = match ($normKey) {
                    'creditnote', 'creditnotenumber', 'creditnoteno', 'number' => $cn->credit_note_number,
                    'customer', 'customername'            => $cn->customer?->display_name ?? $cn->customer_name,
                    'reference', 'referencenumber', 'ref' => $cn->reference_number ?? '-',
                    'subject'                             => $cn->subject ?? '-',
                    'date', 'creditnotedate'              => $cn->credit_note_date ? $cn->credit_note_date->format('Y-m-d') : '-',
                    'accountsreceivable', 'receivableaccount' => $cn->accounts_receivable ?? 'Accounts Receivable',
                    'salesperson', 'salespersonname'      => $cn->salesperson_name ?? '-',
                    'currency'                            => $currency,
                    'subtotal'                            => $currency . ' ' . number_format((float) $cn->subtotal, 2),
                    'discount', 'discountamount'          => $currency . ' ' . number_format((float) $cn->discount_amount, 2),
                    'gst', 'gsttotal'                     => $currency . ' ' . number_format((float) $cn->gst_total, 2),
                    'adjustment'                          => $currency . ' ' . number_format((float) $cn->adjustment, 2),
                    'amount', 'total', 'totalprice'       => $currency . ' ' . number_format((float) $cn->total, 2),
                    'creditsremaining', 'remainingcredits', 'balance' => $currency . ' ' . number_format((float) $cn->credits_remaining, 2),
                    'status'                              => ucfirst($cn->status ?? 'draft'),
                    'notes', 'customernotes'              => $cn->customer_notes ?? '',
                    'terms', 'termsandconditions'         => $cn->terms_and_conditions ?? '',
                    default                               => $cn->{$normKey} ?? ($cn->getAttribute($normKey) ?? '-')
                };
            }
            $rows[] = $row;
        }

        return [$headings, $rows];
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

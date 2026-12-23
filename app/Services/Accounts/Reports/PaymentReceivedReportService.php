<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsChartOfAccount;
use App\Models\AccountsCreditNote;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoicePayment;
use App\Models\AccountsPaymentReceived;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PaymentReceipt;
use App\Models\PaymentReceiptInvoice;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Zoho Books-aligned Payments Received Reports Engine:
 * 1. Payments Received (r27)
 * 2. Time to Get Paid (r28)
 * 3. Credit Note Details (r29)
 * 4. Refund History (r30)
 */
class PaymentReceivedReportService
{
    public const DATE_RANGES = SalesReportService::DATE_RANGES;

    public const PAYMENT_MODES = [
        'Cash',
        'Bank',
        'Bank Transfer',
        'Cheque',
        'Credit',
        'Credit Card',
        'UPI',
        'Net Banking',
        'Online',
    ];

    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Dropdown filter options, group-by options, and customizable column definitions for all 4 reports.
     */
    public function formOptions(?int $companyId): array
    {
        $customers = collect();
        if (Schema::hasTable('accounts_customers')) {
            $customers = $this->scopeCompany(AccountsCustomer::query(), $companyId)
                ->orderBy('display_name')
                ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name'])
                ->map(fn (AccountsCustomer $c) => [
                    'id'   => $c->id,
                    'name' => $this->resolveCustomerDisplayName($c),
                ])
                ->filter(fn (array $c) => $c['name'] !== '')
                ->values();
        }

        $depositAccounts = collect();
        if (Schema::hasTable('accounts_chart_of_accounts')) {
            $depositAccounts = $this->scopeCompany(AccountsChartOfAccount::query(), $companyId)
                ->where('status', 'active')
                ->whereIn('account_type', ['Cash', 'Bank', 'Payment Clearing'])
                ->orderBy('account_name')
                ->get(['id', 'account_name', 'account_type']);
        }

        $salespersons = collect();
        if (Schema::hasTable('employees')) {
            $salespersons = Employee::query()
                ->when($companyId, fn ($q) => $q->whereHas('user', fn ($uq) => $uq->where('company_id', $companyId)))
                ->orderBy('first_name')
                ->get(['id', 'first_name', 'last_name'])
                ->map(fn (Employee $e) => [
                    'id'   => $e->id,
                    'name' => trim(($e->first_name ?? '') . ' ' . ($e->last_name ?? '')),
                ])
                ->filter(fn (array $e) => $e['name'] !== '')
                ->values();
        }

        $currencies = ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'];
        if (Schema::hasTable('payment_receipts')) {
            $dbCurrencies = $this->scopeCompany(PaymentReceipt::query(), $companyId)
                ->whereNotNull('currency')
                ->distinct()
                ->pluck('currency')
                ->filter()
                ->values()
                ->all();
            $currencies = array_values(array_unique(array_merge($currencies, $dbCurrencies)));
        }

        return [
            'date_ranges'      => self::DATE_RANGES,
            'payment_modes'    => self::PAYMENT_MODES,
            'statuses'         => ['all', 'paid', 'received', 'partially_applied', 'draft', 'void'],
            'credit_note_statuses' => ['all', 'draft', 'open', 'closed', 'void'],
            'transaction_types' => [
                ['value' => 'all',              'label' => 'All'],
                ['value' => 'invoice_payment',  'label' => 'Invoice Payment'],
                ['value' => 'customer_advance', 'label' => 'Customer Advance / Unused'],
            ],
            'customers'        => $customers,
            'deposit_accounts' => $depositAccounts,
            'salespersons'     => $salespersons,
            'currencies'       => $currencies,
            'base_currency'    => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
            'group_by_options' => [
                'payments_received' => [
                    ['value' => 'none',         'label' => 'None'],
                    ['value' => 'customer',     'label' => 'Customer'],
                    ['value' => 'payment_mode', 'label' => 'Payment Mode'],
                    ['value' => 'deposit_to',   'label' => 'Deposit To'],
                    ['value' => 'status',       'label' => 'Status'],
                    ['value' => 'month',        'label' => 'Month'],
                ],
                'credit_note_details' => [
                    ['value' => 'none',        'label' => 'None'],
                    ['value' => 'customer',    'label' => 'Customer'],
                    ['value' => 'status',      'label' => 'Status'],
                    ['value' => 'salesperson', 'label' => 'Salesperson'],
                    ['value' => 'month',       'label' => 'Month'],
                ],
                'refund_history' => [
                    ['value' => 'none',         'label' => 'None'],
                    ['value' => 'customer',     'label' => 'Customer'],
                    ['value' => 'payment_mode', 'label' => 'Payment Mode'],
                    ['value' => 'from_account', 'label' => 'From Account'],
                    ['value' => 'month',        'label' => 'Month'],
                ],
            ],
            'report_columns' => [
                'payments_received'   => $this->paymentsReceivedColumns(),
                'time_to_get_paid'    => $this->timeToGetPaidColumns(),
                'credit_note_details' => $this->creditNoteDetailsColumns(),
                'refund_history'      => $this->refundHistoryColumns(),
            ],
        ];
    }

    /* =====================================================================
     * 1. Payments Received Report (r27)
     * ===================================================================== */

    public function paymentsReceived(?int $companyId, array $filters): array
    {
        [$rangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'all',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $dateFrom = $startDate?->toDateString();
        $dateTo = $endDate?->toDateString();

        $missingRateCurrencies = [];
        $rows = $this->collectCombinedPaymentsReceived($companyId, $filters, $dateFrom, $dateTo, $missingRateCurrencies);

        $sortBy = $filters['sort_by'] ?? 'payment_date';
        $sortDir = $filters['sort_dir'] ?? 'desc';
        $rows = $this->sortRows($rows, $sortBy, $sortDir, [
            'payment_date', 'payment_number', 'customer_name', 'amount_received', 'base_amount', 'unused_amount', 'status',
        ]);

        $groupBy = $this->normalizeEnum(
            $filters['group_by'] ?? 'none',
            ['none', 'customer', 'payment_mode', 'deposit_to', 'status', 'month'],
            'none'
        );

        $groupFieldMap = [
            'customer'     => 'customer_name',
            'payment_mode' => 'payment_mode',
            'deposit_to'   => 'deposit_to',
            'status'       => 'status',
            'month'        => 'payment_month',
        ];

        $groups = $groupBy !== 'none' && isset($groupFieldMap[$groupBy])
            ? $this->buildGroupedSections($rows, $groupFieldMap[$groupBy], ['amount_received', 'base_amount', 'unused_amount', 'unused_base_amount', 'bank_charges', 'tds_amount'])
            : [];

        $byMode = $rows->groupBy(fn (array $r) => $r['payment_mode'] ?: 'Other')
            ->map(fn (Collection $group, string $mode) => [
                'payment_mode' => $mode,
                'count'        => $group->count(),
                'amount'       => round((float) $group->sum('base_amount'), 2),
            ])
            ->values()
            ->all();

        $byMonth = $rows->groupBy(fn (array $r) => $r['payment_month'] ?: 'Unknown')
            ->sortKeys()
            ->map(fn (Collection $group, string $month) => [
                'month'  => $month,
                'count'  => $group->count(),
                'amount' => round((float) $group->sum('base_amount'), 2),
            ])
            ->values()
            ->all();

        $allColumns = $this->paymentsReceivedColumns();
        $columns = $this->resolveColumns($allColumns, $filters['columns'] ?? null);

        return [
            'report' => [
                'id'                               => 'r27',
                'key'                              => 'payments_received',
                'name'                             => 'Payments Received',
                'category'                         => 'Payments Received',
                'company_name'                     => $this->resolveCompanyName($companyId),
                'base_currency'                    => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'date_range'                       => $rangeKey,
                'date_from'                        => $dateFrom,
                'date_to'                          => $dateTo,
                'display_period'                   => $displayPeriod,
                'group_by'                         => $groupBy,
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            'summary' => [
                'total_payments'        => $rows->count(),
                'total_amount_received' => round((float) $rows->sum('base_amount'), 2),
                'total_fcy_amount'      => round((float) $rows->sum('amount_received'), 2),
                'total_unused_amount'   => round((float) $rows->sum('unused_base_amount'), 2),
                'total_bank_charges'    => round((float) $rows->sum('bank_charges'), 2),
                'total_tds_amount'      => round((float) $rows->sum('tds_amount'), 2),
            ],
            'by_payment_mode'   => $byMode,
            'chart'             => [
                'by_payment_mode' => $byMode,
                'monthly_trend'   => $byMonth,
            ],
            'available_columns' => $allColumns,
            'columns'           => $columns,
            'groups'            => $groups,
            'rows'              => $rows->values()->all(),
        ];
    }

    private function collectCombinedPaymentsReceived(
        ?int $companyId,
        array $filters,
        ?string $dateFrom,
        ?string $dateTo,
        array &$missingRateCurrencies
    ): Collection {
        $statusFilter = strtolower(trim((string) ($filters['status'] ?? 'all')));
        $modeFilter = trim((string) ($filters['payment_mode'] ?? 'all'));
        $depositFilter = trim((string) ($filters['deposit_to'] ?? 'all'));
        $currencyFilter = strtoupper(trim((string) ($filters['currency'] ?? '')));
        $txTypeFilter = strtolower(trim((string) ($filters['transaction_type'] ?? 'all')));
        $search = trim((string) ($filters['search'] ?? ''));
        $customerId = !empty($filters['customer_id']) ? (int) $filters['customer_id'] : null;

        $combined = collect();
        $seenKeys = [];

        // 1. Invoice Payments (accounts_invoice_payments joined with accounts_invoices; no soft deletes on payments)
        if (
            Schema::hasTable('accounts_invoice_payments')
            && Schema::hasTable('accounts_invoices')
            && in_array($statusFilter, ['all', 'paid', 'received', ''], true)
            && $txTypeFilter !== 'customer_advance'
        ) {
            $invPayQuery = AccountsInvoicePayment::query()
                ->with(['customer:id,display_name,company_name,first_name,last_name,exchange_rates'])
                ->join('accounts_invoices as inv', 'inv.id', '=', 'accounts_invoice_payments.invoice_id')
                ->whereNull('inv.deleted_at');

            if ($companyId !== null) {
                $invPayQuery->where(function (Builder $q) use ($companyId) {
                    $q->where('accounts_invoice_payments.company_id', $companyId)
                        ->orWhereNull('accounts_invoice_payments.company_id');
                });
            }
            if ($dateFrom) {
                $invPayQuery->whereDate('accounts_invoice_payments.payment_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $invPayQuery->whereDate('accounts_invoice_payments.payment_date', '<=', $dateTo);
            }
            if ($customerId) {
                $invPayQuery->where('accounts_invoice_payments.customer_id', $customerId);
            }
            if (strtolower($modeFilter) !== 'all' && $modeFilter !== '') {
                $invPayQuery->where('accounts_invoice_payments.payment_mode', $modeFilter);
            }
            if (strtolower($depositFilter) !== 'all' && $depositFilter !== '') {
                $invPayQuery->where('accounts_invoice_payments.deposit_to', $depositFilter);
            }
            if ($currencyFilter !== '' && $currencyFilter !== 'ALL') {
                $invPayQuery->whereRaw('UPPER(COALESCE(inv.currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), $currencyFilter]);
            }
            if ($search !== '') {
                $invPayQuery->where(function (Builder $q) use ($search) {
                    $q->where('accounts_invoice_payments.payment_number', 'like', "%{$search}%")
                        ->orWhere('accounts_invoice_payments.reference_number', 'like', "%{$search}%")
                        ->orWhere('inv.customer_name', 'like', "%{$search}%")
                        ->orWhere('inv.invoice_number', 'like', "%{$search}%");
                });
            }

            $invPayments = $invPayQuery->select([
                'accounts_invoice_payments.id',
                'accounts_invoice_payments.payment_number',
                'accounts_invoice_payments.payment_date',
                'accounts_invoice_payments.reference_number',
                'accounts_invoice_payments.customer_id',
                'accounts_invoice_payments.amount',
                'accounts_invoice_payments.payment_mode',
                'accounts_invoice_payments.deposit_to',
                'accounts_invoice_payments.notes',
                'inv.customer_name',
                'inv.invoice_number',
                'inv.currency',
            ])->get();

            foreach ($invPayments as $p) {
                $currency = strtoupper((string) ($p->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
                $rate = $this->resolveExchangeRate($p->customer, $currency, $missingRateCurrencies);
                $amount = round((float) $p->amount, 2);
                $baseAmount = round($amount * $rate, 2);
                $payDate = is_string($p->payment_date) ? substr($p->payment_date, 0, 10) : $p->payment_date?->toDateString();

                if ($p->payment_number) {
                    $seenKeys[strtolower(trim((string) $p->payment_number))] = true;
                }

                $combined->push([
                    'id'                 => 'inv_pay_' . $p->id,
                    'source'             => 'invoice_payment',
                    'transaction_type'   => 'Invoice Payment',
                    'payment_number'     => $p->payment_number,
                    'payment_date'       => $payDate,
                    'payment_month'      => $payDate ? substr($payDate, 0, 7) : 'Unknown',
                    'reference_number'   => $p->reference_number ?? '',
                    'customer_id'        => $p->customer_id,
                    'customer_name'      => $p->customer_name ?? '—',
                    'invoice_number'     => $p->invoice_number ?? '',
                    'payment_mode'       => $p->payment_mode ?: 'Bank Transfer',
                    'deposit_to'         => $p->deposit_to ?? '',
                    'currency_code'      => $currency,
                    'exchange_rate'      => $rate,
                    'amount_received'    => $amount,
                    'base_amount'        => $baseAmount,
                    'unused_amount'      => 0.0,
                    'unused_base_amount' => 0.0,
                    'bank_charges'       => 0.0,
                    'tds_amount'         => 0.0,
                    'status'             => 'Paid',
                    'notes'              => $p->notes ?? '',
                ]);
            }
        }

        // 2. Payment Receipts (payment_receipts + payment_receipt_invoices)
        if (Schema::hasTable('payment_receipts')) {
            $receiptQuery = $this->scopeCompany(
                PaymentReceipt::query()->with([
                    'invoices:id,payment_receipt_id,invoice_number',
                    'customer:id,display_name,company_name,first_name,last_name,exchange_rates',
                ]),
                $companyId
            );

            if ($dateFrom) {
                $receiptQuery->whereDate('payment_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $receiptQuery->whereDate('payment_date', '<=', $dateTo);
            }
            if ($customerId) {
                $receiptQuery->where('customer_id', $customerId);
            }
            if (strtolower($modeFilter) !== 'all' && $modeFilter !== '') {
                $receiptQuery->where('payment_mode', $modeFilter);
            }
            if (strtolower($depositFilter) !== 'all' && $depositFilter !== '') {
                $receiptQuery->where('deposit_to', $depositFilter);
            }
            if ($currencyFilter !== '' && $currencyFilter !== 'ALL') {
                $receiptQuery->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), $currencyFilter]);
            }
            if ($statusFilter !== 'all' && $statusFilter !== '') {
                if ($statusFilter === 'paid') {
                    $receiptQuery->whereIn('status', ['paid', 'received', 'partially_applied']);
                } else {
                    $receiptQuery->where('status', $statusFilter);
                }
            }
            if ($txTypeFilter === 'customer_advance') {
                $receiptQuery->where('excess_amount', '>', 0);
            } elseif ($txTypeFilter === 'invoice_payment') {
                $receiptQuery->where('applied_amount', '>', 0);
            }
            if ($search !== '') {
                $receiptQuery->where(function (Builder $q) use ($search) {
                    $q->where('payment_number', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('reference_number', 'like', "%{$search}%");
                });
            }

            foreach ($receiptQuery->get() as $r) {
                $invoiceNumbers = $r->invoices->pluck('invoice_number')->filter()->implode(', ');
                $rawStatus = strtolower((string) ($r->status ?: 'received'));
                $displayStatus = $rawStatus === 'received'
                    ? 'Paid'
                    : ucwords(str_replace('_', ' ', $rawStatus));

                $currency = strtoupper((string) ($r->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
                $rate = $this->resolveExchangeRate($r->customer, $currency, $missingRateCurrencies);
                $amount = round((float) $r->amount_received, 2);
                $unused = round((float) $r->excess_amount, 2);
                $payDate = $r->payment_date?->toDateString();

                if ($r->payment_number) {
                    $seenKeys[strtolower(trim((string) $r->payment_number))] = true;
                }

                $combined->push([
                    'id'                 => 'receipt_' . $r->id,
                    'source'             => 'payment_receipt',
                    'transaction_type'   => $invoiceNumbers !== '' ? 'Invoice Payment' : 'Customer Advance',
                    'payment_number'     => $r->payment_number,
                    'payment_date'       => $payDate,
                    'payment_month'      => $payDate ? substr($payDate, 0, 7) : 'Unknown',
                    'reference_number'   => $r->reference_number ?? '',
                    'customer_id'        => $r->customer_id,
                    'customer_name'      => $r->customer_name ?? '—',
                    'invoice_number'     => $invoiceNumbers,
                    'payment_mode'       => $r->payment_mode ?: 'Cash',
                    'deposit_to'         => $r->deposit_to ?? '',
                    'currency_code'      => $currency,
                    'exchange_rate'      => $rate,
                    'amount_received'    => $amount,
                    'base_amount'        => round($amount * $rate, 2),
                    'unused_amount'      => $unused,
                    'unused_base_amount' => round($unused * $rate, 2),
                    'bank_charges'       => round((float) $r->bank_charges, 2),
                    'tds_amount'         => round((float) $r->tds_amount, 2),
                    'status'             => $displayStatus,
                    'notes'              => $r->internal_notes ?? '',
                ]);
            }
        }

        // 3. Dedicated accounts_payments_received (if populated, deduplicating by payment_number)
        if (Schema::hasTable('accounts_payments_received')) {
            $aprQuery = $this->scopeCompany(
                AccountsPaymentReceived::query()->with(['customer:id,display_name,company_name,first_name,last_name,exchange_rates']),
                $companyId
            );

            if ($dateFrom) {
                $aprQuery->whereDate('payment_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $aprQuery->whereDate('payment_date', '<=', $dateTo);
            }
            if ($customerId) {
                $aprQuery->where('customer_id', $customerId);
            }
            if (strtolower($modeFilter) !== 'all' && $modeFilter !== '') {
                $aprQuery->where('payment_mode', $modeFilter);
            }
            if (strtolower($depositFilter) !== 'all' && $depositFilter !== '') {
                $aprQuery->where('deposit_to', $depositFilter);
            }
            if ($currencyFilter !== '' && $currencyFilter !== 'ALL') {
                $aprQuery->whereRaw('UPPER(COALESCE(currency_code, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), $currencyFilter]);
            }
            if ($statusFilter !== 'all' && $statusFilter !== '') {
                $aprQuery->where('status', $statusFilter === 'received' ? 'paid' : $statusFilter);
            }
            if ($txTypeFilter === 'customer_advance') {
                $aprQuery->where('unused_amount', '>', 0);
            } elseif ($txTypeFilter === 'invoice_payment') {
                $aprQuery->whereNotNull('invoice_number')->where('invoice_number', '!=', '');
            }
            if ($search !== '') {
                $aprQuery->where(function (Builder $q) use ($search) {
                    $q->where('payment_number', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('reference_number', 'like', "%{$search}%")
                        ->orWhere('invoice_number', 'like', "%{$search}%");
                });
            }

            foreach ($aprQuery->get() as $apr) {
                $numKey = strtolower(trim((string) $apr->payment_number));
                if ($numKey !== '' && isset($seenKeys[$numKey])) {
                    continue;
                }

                $currency = strtoupper((string) ($apr->currency_code ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
                $rate = (float) $apr->exchange_rate > 0
                    ? (float) $apr->exchange_rate
                    : $this->resolveExchangeRate($apr->customer, $currency, $missingRateCurrencies);
                $amount = round((float) $apr->amount_received, 2);
                $baseAmount = (float) $apr->base_amount > 0 ? round((float) $apr->base_amount, 2) : round($amount * $rate, 2);
                $unused = round((float) $apr->unused_amount, 2);
                $payDate = $apr->payment_date?->toDateString();

                $combined->push([
                    'id'                 => 'apr_' . $apr->id,
                    'source'             => 'accounts_payments_received',
                    'transaction_type'   => $apr->invoice_number ? 'Invoice Payment' : 'Customer Advance',
                    'payment_number'     => $apr->payment_number,
                    'payment_date'       => $payDate,
                    'payment_month'      => $payDate ? substr($payDate, 0, 7) : 'Unknown',
                    'reference_number'   => $apr->reference_number ?? '',
                    'customer_id'        => $apr->customer_id,
                    'customer_name'      => $apr->customer_name ?? '—',
                    'invoice_number'     => $apr->invoice_number ?? '',
                    'payment_mode'       => $apr->payment_mode ?: 'Cash',
                    'deposit_to'         => $apr->deposit_to ?? '',
                    'currency_code'      => $currency,
                    'exchange_rate'      => $rate,
                    'amount_received'    => $amount,
                    'base_amount'        => $baseAmount,
                    'unused_amount'      => $unused,
                    'unused_base_amount' => round($unused * $rate, 2),
                    'bank_charges'       => round((float) $apr->bank_charges, 2),
                    'tds_amount'         => round((float) $apr->tds_amount, 2),
                    'status'             => ucfirst((string) ($apr->status ?: 'paid')),
                    'notes'              => $apr->notes ?? '',
                ]);
            }
        }

        return $combined;
    }

    /* =====================================================================
     * 2. Time to Get Paid Report (r28)
     * ===================================================================== */

    public function timeToGetPaid(?int $companyId, array $filters): array
    {
        [$rangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'all',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $dateFrom = $startDate?->toDateString();
        $dateTo = $endDate?->toDateString();
        $includeInvoices = filter_var($filters['include_invoices'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $currencyFilter = strtoupper(trim((string) ($filters['currency'] ?? '')));
        $missingRateCurrencies = [];

        $query = $this->scopeCompany(
            AccountsInvoice::query()->with([
                'payments:id,invoice_id,payment_date,amount',
                'customer:id,display_name,company_name,first_name,last_name,exchange_rates',
            ]),
            $companyId
        )->where(function (Builder $q) {
            $q->where('status', 'paid')
                ->orWhere(function (Builder $q2) {
                    $q2->where('total', '>', 0)
                        ->whereColumn('amount_paid', '>=', 'total');
                });
        });

        if ($dateFrom) {
            $query->whereDate('invoice_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('invoice_date', '<=', $dateTo);
        }
        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['salesperson_id'])) {
            $query->where('salesperson_id', (int) $filters['salesperson_id']);
        }
        if ($currencyFilter !== '' && $currencyFilter !== 'ALL') {
            $query->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), $currencyFilter]);
        }
        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($s) {
                $q->where('customer_name', 'like', "%{$s}%")
                    ->orWhere('invoice_number', 'like', "%{$s}%");
            });
        }

        $invoices = $query->get();

        // Fallback lookup for final payment dates stored in payment_receipts / payment_receipt_invoices.
        $invoiceNumbers = $invoices->pluck('invoice_number')->filter()->unique()->values();
        $receiptDatesByInvoice = [];
        if ($invoiceNumbers->isNotEmpty() && Schema::hasTable('payment_receipt_invoices')) {
            $receiptRows = PaymentReceiptInvoice::query()
                ->join('payment_receipts as pr', 'pr.id', '=', 'payment_receipt_invoices.payment_receipt_id')
                ->whereNull('pr.deleted_at')
                ->whereIn('payment_receipt_invoices.invoice_number', $invoiceNumbers)
                ->selectRaw('payment_receipt_invoices.invoice_number, MAX(pr.payment_date) as last_paid_date')
                ->groupBy('payment_receipt_invoices.invoice_number')
                ->get();

            foreach ($receiptRows as $r) {
                $receiptDatesByInvoice[$r->invoice_number] = $r->last_paid_date;
            }
        }

        $customerBuckets = [];
        $overallCounts = ['b0_15' => 0, 'b16_30' => 0, 'b31_45' => 0, 'b45_plus' => 0];
        $overallAmounts = ['b0_15' => 0.0, 'b16_30' => 0.0, 'b31_45' => 0.0, 'b45_plus' => 0.0];
        $overallTotalDays = 0;
        $overallTotalInvoices = 0;
        $overallTotalAmount = 0.0;

        foreach ($invoices as $invoice) {
            if (!$invoice->invoice_date) {
                continue;
            }

            $invoiceDate = Carbon::parse($invoice->invoice_date)->startOfDay();
            $latestInvoicePaymentDate = $invoice->payments->max('payment_date');
            $receiptPaidDate = $receiptDatesByInvoice[$invoice->invoice_number] ?? null;

            $paidDateRaw = $latestInvoicePaymentDate
                ?: ($receiptPaidDate ?: ($invoice->updated_at ?: $invoice->invoice_date));
            $paidDate = Carbon::parse($paidDateRaw)->startOfDay();

            $days = $paidDate->gt($invoiceDate)
                ? (int) $invoiceDate->diffInDays($paidDate)
                : 0;

            $bucketKey = match (true) {
                $days <= 15 => 'b0_15',
                $days <= 30 => 'b16_30',
                $days <= 45 => 'b31_45',
                default     => 'b45_plus',
            };

            $currency = strtoupper((string) ($invoice->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
            $rate = $this->resolveExchangeRate($invoice->customer, $currency, $missingRateCurrencies);
            $baseTotal = round((float) $invoice->total * $rate, 2);

            $custKey = $invoice->customer_id
                ? 'id:' . $invoice->customer_id
                : 'name:' . strtolower((string) ($invoice->customer_name ?? 'unknown'));

            if (!isset($customerBuckets[$custKey])) {
                $customerBuckets[$custKey] = [
                    'customer_id'    => $invoice->customer_id,
                    'customer_name'  => $invoice->customer_name ?: 'Unknown Customer',
                    'total_invoices' => 0,
                    'total_days'     => 0,
                    'total_amount'   => 0.0,
                    'b0_15'          => 0,
                    'b16_30'         => 0,
                    'b31_45'         => 0,
                    'b45_plus'       => 0,
                    'amt_0_15'       => 0.0,
                    'amt_16_30'      => 0.0,
                    'amt_31_45'      => 0.0,
                    'amt_45_plus'    => 0.0,
                    'invoices'       => [],
                ];
            }

            $customerBuckets[$custKey]['total_invoices']++;
            $customerBuckets[$custKey]['total_days'] += $days;
            $customerBuckets[$custKey]['total_amount'] += $baseTotal;
            $customerBuckets[$custKey][$bucketKey]++;

            $amtField = match ($bucketKey) {
                'b0_15'  => 'amt_0_15',
                'b16_30' => 'amt_16_30',
                'b31_45' => 'amt_31_45',
                default  => 'amt_45_plus',
            };
            $customerBuckets[$custKey][$amtField] += $baseTotal;

            if ($includeInvoices) {
                $customerBuckets[$custKey]['invoices'][] = [
                    'invoice_id'     => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'invoice_date'   => $invoiceDate->toDateString(),
                    'paid_date'      => $paidDate->toDateString(),
                    'days_to_pay'    => $days,
                    'bucket'         => match ($bucketKey) {
                        'b0_15'  => '0 - 15 Days',
                        'b16_30' => '16 - 30 Days',
                        'b31_45' => '31 - 45 Days',
                        default  => 'Above 45 Days',
                    },
                    'currency'       => $currency,
                    'total'          => round((float) $invoice->total, 2),
                    'base_total'     => $baseTotal,
                ];
            }

            $overallCounts[$bucketKey]++;
            $overallAmounts[$bucketKey] += $baseTotal;
            $overallTotalDays += $days;
            $overallTotalInvoices++;
            $overallTotalAmount += $baseTotal;
        }

        $rows = collect(array_values($customerBuckets))->map(function (array $c) use ($includeInvoices) {
            $count = max(1, $c['total_invoices']);
            $row = [
                'customer_id'           => $c['customer_id'],
                'customer_name'         => $c['customer_name'],
                'total_invoices'        => $c['total_invoices'],
                'bucket_0_15_count'     => $c['b0_15'],
                'bucket_0_15_pct'       => round(($c['b0_15'] / $count) * 100, 1),
                'bucket_0_15_amount'    => round($c['amt_0_15'], 2),
                'bucket_16_30_count'    => $c['b16_30'],
                'bucket_16_30_pct'      => round(($c['b16_30'] / $count) * 100, 1),
                'bucket_16_30_amount'   => round($c['amt_16_30'], 2),
                'bucket_31_45_count'    => $c['b31_45'],
                'bucket_31_45_pct'      => round(($c['b31_45'] / $count) * 100, 1),
                'bucket_31_45_amount'   => round($c['amt_31_45'], 2),
                'bucket_above_45_count' => $c['b45_plus'],
                'bucket_above_45_pct'   => round(($c['b45_plus'] / $count) * 100, 1),
                'bucket_above_45_amount' => round($c['amt_45_plus'], 2),
                'average_days'          => round($c['total_days'] / $count, 1),
                'total_amount'          => round($c['total_amount'], 2),
            ];
            if ($includeInvoices) {
                $row['invoices'] = $c['invoices'];
            }
            return $row;
        });

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'customer_name', $filters['sort_dir'] ?? 'asc', [
            'customer_name', 'average_days', 'total_invoices', 'total_amount',
        ]);

        $denom = max(1, $overallTotalInvoices);
        $byBucket = [
            ['label' => '0 - 15 Days',   'count' => $overallCounts['b0_15'],    'percentage' => $overallTotalInvoices > 0 ? round(($overallCounts['b0_15'] / $denom) * 100, 1) : 0,    'amount' => round($overallAmounts['b0_15'], 2)],
            ['label' => '16 - 30 Days',  'count' => $overallCounts['b16_30'],   'percentage' => $overallTotalInvoices > 0 ? round(($overallCounts['b16_30'] / $denom) * 100, 1) : 0,   'amount' => round($overallAmounts['b16_30'], 2)],
            ['label' => '31 - 45 Days',  'count' => $overallCounts['b31_45'],   'percentage' => $overallTotalInvoices > 0 ? round(($overallCounts['b31_45'] / $denom) * 100, 1) : 0,   'amount' => round($overallAmounts['b31_45'], 2)],
            ['label' => 'Above 45 Days', 'count' => $overallCounts['b45_plus'], 'percentage' => $overallTotalInvoices > 0 ? round(($overallCounts['b45_plus'] / $denom) * 100, 1) : 0, 'amount' => round($overallAmounts['b45_plus'], 2)],
        ];

        $allColumns = $this->timeToGetPaidColumns();
        $columns = $this->resolveColumns($allColumns, $filters['columns'] ?? null);

        return [
            'report' => [
                'id'                               => 'r28',
                'key'                              => 'time_to_get_paid',
                'name'                             => 'Time to Get Paid',
                'category'                         => 'Payments Received',
                'company_name'                     => $this->resolveCompanyName($companyId),
                'base_currency'                    => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'date_range'                       => $rangeKey,
                'date_from'                        => $dateFrom,
                'date_to'                          => $dateTo,
                'display_period'                   => $displayPeriod,
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            'summary' => [
                'total_customers'      => $rows->count(),
                'total_paid_invoices'  => $overallTotalInvoices,
                'total_paid_amount'    => round($overallTotalAmount, 2),
                'overall_average_days' => $overallTotalInvoices > 0 ? round($overallTotalDays / $overallTotalInvoices, 1) : 0,
                'bucket_0_15_pct'      => $byBucket[0]['percentage'],
                'bucket_16_30_pct'     => $byBucket[1]['percentage'],
                'bucket_31_45_pct'     => $byBucket[2]['percentage'],
                'bucket_above_45_pct'  => $byBucket[3]['percentage'],
            ],
            'by_bucket' => $byBucket,
            'chart'     => [
                'by_bucket'     => $byBucket,
                'top_customers' => $rows->sortByDesc('average_days')->take(10)->map(fn (array $r) => [
                    'customer_name' => $r['customer_name'],
                    'average_days'  => $r['average_days'],
                    'total_amount'  => $r['total_amount'],
                ])->values()->all(),
            ],
            'available_columns' => $allColumns,
            'columns'           => $columns,
            'groups'            => [],
            'rows'              => $rows->values()->all(),
        ];
    }

    /* =====================================================================
     * 3. Credit Note Details Report (r29)
     * ===================================================================== */

    public function creditNoteDetails(?int $companyId, array $filters): array
    {
        [$rangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'all',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $dateFrom = $startDate?->toDateString();
        $dateTo = $endDate?->toDateString();
        $currencyFilter = strtoupper(trim((string) ($filters['currency'] ?? '')));
        $onlyOpenBalance = filter_var($filters['only_open_balance'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $missingRateCurrencies = [];

        $query = AccountsCreditNote::query()
            ->forCompany($companyId)
            ->with(['customer:id,display_name,company_name,first_name,last_name,exchange_rates']);

        if ($dateFrom) {
            $query->whereDate('credit_note_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('credit_note_date', '<=', $dateTo);
        }
        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['salesperson_id'])) {
            $query->where('salesperson_id', (int) $filters['salesperson_id']);
        }
        if (!empty($filters['status']) && strtolower((string) $filters['status']) !== 'all') {
            $query->where('status', strtolower((string) $filters['status']));
        }
        if ($currencyFilter !== '' && $currencyFilter !== 'ALL') {
            $query->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), $currencyFilter]);
        }
        if ($onlyOpenBalance) {
            $query->where('credits_remaining', '>', 0);
        }
        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($s) {
                $q->where('credit_note_number', 'like', "%{$s}%")
                    ->orWhere('customer_name', 'like', "%{$s}%")
                    ->orWhere('reference_number', 'like', "%{$s}%");
            });
        }

        $creditNotes = $query->get();
        $empNames = $this->loadEmployeeNamesMap(
            $creditNotes->pluck('salesperson_id')->filter()->unique()->values()->all()
        );

        $rows = $creditNotes->map(function (AccountsCreditNote $cn) use ($empNames, &$missingRateCurrencies) {
            $currency = strtoupper((string) ($cn->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
            $rate = $this->resolveExchangeRate($cn->customer, $currency, $missingRateCurrencies);
            $cnDate = $cn->credit_note_date?->toDateString();
            $salesperson = $cn->salesperson_name
                ?: ($cn->salesperson_id && isset($empNames[$cn->salesperson_id]) ? $empNames[$cn->salesperson_id] : 'Unassigned');

            $total = round((float) $cn->total, 2);
            $used = round((float) $cn->credits_used, 2);
            $remaining = round((float) $cn->credits_remaining, 2);

            return [
                'id'                 => $cn->id,
                'credit_note_date'   => $cnDate,
                'credit_note_month'  => $cnDate ? substr($cnDate, 0, 7) : 'Unknown',
                'credit_note_number' => $cn->credit_note_number,
                'reference_number'   => $cn->reference_number ?? '',
                'customer_id'        => $cn->customer_id,
                'customer_name'      => $cn->customer_name ?? '—',
                'salesperson_id'     => $cn->salesperson_id,
                'salesperson_name'   => $salesperson,
                'status'             => ucfirst($cn->status ?: 'draft'),
                'currency'           => $currency,
                'exchange_rate'      => $rate,
                'subtotal'           => round((float) $cn->subtotal, 2),
                'gst_total'          => round((float) $cn->gst_total, 2),
                'total'              => $total,
                'base_total'         => round($total * $rate, 2),
                'credits_used'       => $used,
                'base_credits_used'  => round($used * $rate, 2),
                'credits_remaining'  => $remaining,
                'balance'            => $remaining,
                'base_balance'       => round($remaining * $rate, 2),
            ];
        });

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'credit_note_date', $filters['sort_dir'] ?? 'desc', [
            'credit_note_date', 'credit_note_number', 'customer_name', 'total', 'base_total', 'credits_remaining', 'status',
        ]);

        $groupBy = $this->normalizeEnum(
            $filters['group_by'] ?? 'none',
            ['none', 'customer', 'status', 'salesperson', 'month'],
            'none'
        );

        $groupFieldMap = [
            'customer'    => 'customer_name',
            'status'      => 'status',
            'salesperson' => 'salesperson_name',
            'month'       => 'credit_note_month',
        ];

        $groups = $groupBy !== 'none' && isset($groupFieldMap[$groupBy])
            ? $this->buildGroupedSections($rows, $groupFieldMap[$groupBy], ['total', 'base_total', 'credits_used', 'credits_remaining', 'base_balance'])
            : [];

        $byStatus = $rows->groupBy(fn (array $r) => $r['status'])
            ->map(fn (Collection $group, string $status) => [
                'status'            => $status,
                'count'             => $group->count(),
                'total'             => round((float) $group->sum('base_total'), 2),
                'credits_remaining' => round((float) $group->sum('base_balance'), 2),
            ])
            ->values()
            ->all();

        $byMonth = $rows->groupBy(fn (array $r) => $r['credit_note_month'])
            ->sortKeys()
            ->map(fn (Collection $group, string $month) => [
                'month'   => $month,
                'count'   => $group->count(),
                'total'   => round((float) $group->sum('base_total'), 2),
                'balance' => round((float) $group->sum('base_balance'), 2),
            ])
            ->values()
            ->all();

        $allColumns = $this->creditNoteDetailsColumns();
        $columns = $this->resolveColumns($allColumns, $filters['columns'] ?? null);

        return [
            'report' => [
                'id'                               => 'r29',
                'key'                              => 'credit_note_details',
                'name'                             => 'Credit Note Details',
                'category'                         => 'Payments Received',
                'company_name'                     => $this->resolveCompanyName($companyId),
                'base_currency'                    => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'date_range'                       => $rangeKey,
                'date_from'                        => $dateFrom,
                'date_to'                          => $dateTo,
                'display_period'                   => $displayPeriod,
                'group_by'                         => $groupBy,
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            'summary' => [
                'total_credit_notes'      => $rows->count(),
                'total_amount'            => round((float) $rows->sum('base_total'), 2),
                'total_fcy_amount'        => round((float) $rows->sum('total'), 2),
                'total_credits_used'      => round((float) $rows->sum('base_credits_used'), 2),
                'total_credits_remaining' => round((float) $rows->sum('base_balance'), 2),
            ],
            'by_status' => $byStatus,
            'chart'     => [
                'by_status'     => $byStatus,
                'monthly_trend' => $byMonth,
            ],
            'available_columns' => $allColumns,
            'columns'           => $columns,
            'groups'            => $groups,
            'rows'              => $rows->values()->all(),
        ];
    }

    /* =====================================================================
     * 4. Refund History Report (r30)
     * ===================================================================== */

    public function refundHistory(?int $companyId, array $filters): array
    {
        [$rangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'all',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $dateFrom = $startDate?->toDateString();
        $dateTo = $endDate?->toDateString();
        $currencyFilter = strtoupper(trim((string) ($filters['currency'] ?? '')));
        $fromAccountFilter = trim((string) ($filters['from_account'] ?? $filters['deposit_to'] ?? ''));
        $missingRateCurrencies = [];

        $query = $this->scopeCompany(
            PaymentReceipt::query()->with(['customer:id,display_name,company_name,first_name,last_name,exchange_rates']),
            $companyId
        )->where(function (Builder $q) {
            $q->where('refunded_amount', '>', 0)
                ->orWhere('status', 'refunded');
        });

        if ($dateFrom) {
            $query->whereDate('payment_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('payment_date', '<=', $dateTo);
        }
        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['payment_mode']) && strtolower((string) $filters['payment_mode']) !== 'all') {
            $query->where('payment_mode', $filters['payment_mode']);
        }
        if ($fromAccountFilter !== '' && strtolower($fromAccountFilter) !== 'all') {
            $query->where('deposit_to', $fromAccountFilter);
        }
        if ($currencyFilter !== '' && $currencyFilter !== 'ALL') {
            $query->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), $currencyFilter]);
        }
        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($s) {
                $q->where('payment_number', 'like', "%{$s}%")
                    ->orWhere('customer_name', 'like', "%{$s}%")
                    ->orWhere('reference_number', 'like', "%{$s}%");
            });
        }

        $rows = $query->get()->map(function (PaymentReceipt $p) use (&$missingRateCurrencies) {
            $currency = strtoupper((string) ($p->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($p->company_id)));
            $rate = $this->resolveExchangeRate($p->customer, $currency, $missingRateCurrencies);
            $refundDate = $p->payment_date?->toDateString();
            $refunded = round((float) $p->refunded_amount, 2);

            return [
                'id'                   => $p->id,
                'refund_date'          => $refundDate,
                'payment_date'         => $refundDate,
                'refund_month'         => $refundDate ? substr($refundDate, 0, 7) : 'Unknown',
                'transaction_type'     => 'Customer Payment Refund',
                'transaction_number'   => $p->payment_number,
                'payment_number'       => $p->payment_number,
                'reference_number'     => $p->reference_number ?? '',
                'customer_id'          => $p->customer_id,
                'customer_name'        => $p->customer_name ?? '—',
                'payment_mode'         => $p->payment_mode ?? 'Cash',
                'from_account'         => $p->deposit_to ?? '',
                'currency'             => $currency,
                'exchange_rate'        => $rate,
                'original_amount'      => round((float) $p->amount_received, 2),
                'refunded_amount'      => $refunded,
                'base_refunded_amount' => round($refunded * $rate, 2),
                'status'               => ucwords(str_replace('_', ' ', (string) ($p->status ?: 'refunded'))),
                'notes'                => $p->internal_notes ?? '',
            ];
        });

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'refund_date', $filters['sort_dir'] ?? 'desc', [
            'refund_date', 'payment_date', 'payment_number', 'transaction_number', 'customer_name', 'refunded_amount', 'base_refunded_amount',
        ]);

        $groupBy = $this->normalizeEnum(
            $filters['group_by'] ?? 'none',
            ['none', 'customer', 'payment_mode', 'from_account', 'month'],
            'none'
        );

        $groupFieldMap = [
            'customer'     => 'customer_name',
            'payment_mode' => 'payment_mode',
            'from_account' => 'from_account',
            'month'        => 'refund_month',
        ];

        $groups = $groupBy !== 'none' && isset($groupFieldMap[$groupBy])
            ? $this->buildGroupedSections($rows, $groupFieldMap[$groupBy], ['original_amount', 'refunded_amount', 'base_refunded_amount'])
            : [];

        $byMode = $rows->groupBy(fn (array $r) => $r['payment_mode'] ?: 'Other')
            ->map(fn (Collection $group, string $mode) => [
                'payment_mode' => $mode,
                'count'        => $group->count(),
                'amount'       => round((float) $group->sum('base_refunded_amount'), 2),
            ])
            ->values()
            ->all();

        $byMonth = $rows->groupBy(fn (array $r) => $r['refund_month'])
            ->sortKeys()
            ->map(fn (Collection $group, string $month) => [
                'month'  => $month,
                'count'  => $group->count(),
                'amount' => round((float) $group->sum('base_refunded_amount'), 2),
            ])
            ->values()
            ->all();

        $allColumns = $this->refundHistoryColumns();
        $columns = $this->resolveColumns($allColumns, $filters['columns'] ?? null);

        return [
            'report' => [
                'id'                               => 'r30',
                'key'                              => 'refund_history',
                'name'                             => 'Refund History',
                'category'                         => 'Payments Received',
                'company_name'                     => $this->resolveCompanyName($companyId),
                'base_currency'                    => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'date_range'                       => $rangeKey,
                'date_from'                        => $dateFrom,
                'date_to'                          => $dateTo,
                'display_period'                   => $displayPeriod,
                'group_by'                         => $groupBy,
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            'summary' => [
                'total_refunds'         => $rows->count(),
                'total_refunded_amount' => round((float) $rows->sum('base_refunded_amount'), 2),
                'total_fcy_refunded'    => round((float) $rows->sum('refunded_amount'), 2),
            ],
            'by_payment_mode' => $byMode,
            'chart'           => [
                'by_payment_mode' => $byMode,
                'monthly_trend'   => $byMonth,
            ],
            'available_columns' => $allColumns,
            'columns'           => $columns,
            'groups'            => $groups,
            'rows'              => $rows->values()->all(),
        ];
    }

    /* =====================================================================
     * Column Definitions
     * ===================================================================== */

    private function paymentsReceivedColumns(): array
    {
        return [
            ['key' => 'payment_number',     'label' => 'Payment Number',      'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'payment_date',       'label' => 'Date',                'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'status',             'label' => 'Status',              'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'reference_number',   'label' => 'Reference Number',    'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'customer_name',      'label' => 'Customer Name',       'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'payment_mode',       'label' => 'Payment Mode',        'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'notes',              'label' => 'Notes',               'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'invoice_number',     'label' => 'Invoice#',            'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'deposit_to',         'label' => 'Deposit To',          'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'currency_code',      'label' => 'Currency',            'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'amount_received',    'label' => 'Amount (FCY)',        'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'unused_amount',      'label' => 'Unused Amount (FCY)', 'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'base_amount',        'label' => 'Amount (BCY)',        'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'unused_base_amount', 'label' => 'Unused Amount (BCY)', 'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'bank_charges',       'label' => 'Bank Charges',        'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'tds_amount',         'label' => 'TDS Amount',          'align' => 'right', 'format' => 'currency', 'default' => false],
        ];
    }

    private function timeToGetPaidColumns(): array
    {
        return [
            ['key' => 'customer_name',        'label' => 'Customer Name',       'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'total_invoices',       'label' => 'Paid Invoices',       'align' => 'right', 'format' => 'number',   'default' => true],
            ['key' => 'bucket_0_15_pct',      'label' => '0 - 15 Days (%)',     'align' => 'right', 'format' => 'percent',  'default' => true],
            ['key' => 'bucket_16_30_pct',     'label' => '16 - 30 Days (%)',    'align' => 'right', 'format' => 'percent',  'default' => true],
            ['key' => 'bucket_31_45_pct',     'label' => '31 - 45 Days (%)',    'align' => 'right', 'format' => 'percent',  'default' => true],
            ['key' => 'bucket_above_45_pct',  'label' => 'Above 45 Days (%)',   'align' => 'right', 'format' => 'percent',  'default' => true],
            ['key' => 'bucket_0_15_count',    'label' => '0 - 15 Days Count',   'align' => 'right', 'format' => 'number',   'default' => false],
            ['key' => 'bucket_16_30_count',   'label' => '16 - 30 Days Count',  'align' => 'right', 'format' => 'number',   'default' => false],
            ['key' => 'bucket_31_45_count',   'label' => '31 - 45 Days Count',  'align' => 'right', 'format' => 'number',   'default' => false],
            ['key' => 'bucket_above_45_count', 'label' => 'Above 45 Days Count', 'align' => 'right', 'format' => 'number',  'default' => false],
            ['key' => 'average_days',         'label' => 'Average Days',        'align' => 'right', 'format' => 'number',   'default' => true],
            ['key' => 'total_amount',         'label' => 'Total Paid Amount',   'align' => 'right', 'format' => 'currency', 'default' => true],
        ];
    }

    private function creditNoteDetailsColumns(): array
    {
        return [
            ['key' => 'status',             'label' => 'Status',                   'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'credit_note_date',   'label' => 'Credit Note Date',         'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'credit_note_number', 'label' => 'Credit Note #',            'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'reference_number',   'label' => 'Reference #',              'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'customer_name',      'label' => 'Customer Name',            'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'salesperson_name',   'label' => 'Salesperson',              'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'currency',           'label' => 'Currency',                 'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'total',              'label' => 'Credit Note Amount (FCY)', 'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'base_total',         'label' => 'Credit Note Amount (BCY)', 'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'credits_used',       'label' => 'Credits Used',             'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'credits_remaining',  'label' => 'Balance Amount (FCY)',     'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'base_balance',       'label' => 'Balance Amount (BCY)',     'align' => 'right', 'format' => 'currency', 'default' => false],
        ];
    }

    private function refundHistoryColumns(): array
    {
        return [
            ['key' => 'refund_date',          'label' => 'Date',                'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'transaction_type',     'label' => 'Transaction Type',    'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'transaction_number',   'label' => 'Transaction #',       'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'reference_number',     'label' => 'Reference #',         'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'customer_name',        'label' => 'Customer Name',       'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'payment_mode',         'label' => 'Payment Mode',        'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'from_account',         'label' => 'From Account',        'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'currency',             'label' => 'Currency',            'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'original_amount',      'label' => 'Original Amount',     'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'refunded_amount',      'label' => 'Amount Refunded (FCY)', 'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'base_refunded_amount', 'label' => 'Amount Refunded (BCY)', 'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'status',               'label' => 'Status',              'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'notes',                'label' => 'Notes',               'align' => 'left',  'format' => 'text',     'default' => false],
        ];
    }

    /* =====================================================================
     * Helpers
     * ===================================================================== */

    private function scopeCompany(Builder $query, ?int $companyId): Builder
    {
        if ($companyId !== null) {
            return $query->where(function (Builder $q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        return $query->whereNull('company_id');
    }

    private function resolveCompanyName(?int $companyId): string
    {
        if ($companyId && Schema::hasTable('companies')) {
            $name = Company::query()->whereKey($companyId)->value('name');
            if ($name) {
                return (string) $name;
            }
        }

        return 'My Company';
    }

    private function resolveCustomerDisplayName(AccountsCustomer $c): string
    {
        return trim((string) ($c->display_name ?: ($c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')))));
    }

    private function resolveExchangeRate(?AccountsCustomer $customer, string $currency, array &$missingRateCurrencies): float
    {
        $baseCurrency = \App\Models\RegionalSetting::getDefaultCurrency($customer?->company_id);
        if ($currency === '' || $currency === $baseCurrency) {
            return 1.0;
        }

        $rates = $customer?->exchange_rates ?? [];
        $rate = $rates[$currency] ?? ($rates[strtolower($currency)] ?? null);

        if (is_numeric($rate) && (float) $rate > 0) {
            return (float) $rate;
        }

        $missingRateCurrencies[] = $currency;

        return 1.0;
    }

    private function loadEmployeeNamesMap(array $employeeIds): array
    {
        if (empty($employeeIds) || !Schema::hasTable('employees')) {
            return [];
        }

        return Employee::withTrashed()
            ->withInactive()
            ->whereIn('id', $employeeIds)
            ->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn (Employee $e) => [
                $e->id => trim(($e->first_name ?? '') . ' ' . ($e->last_name ?? '')),
            ])
            ->all();
    }

    private function resolveColumns(array $allColumns, mixed $requested): array
    {
        if ($requested === null || $requested === '' || $requested === []) {
            return array_values(array_filter($allColumns, fn (array $col) => ($col['default'] ?? true) === true));
        }

        $keys = is_array($requested)
            ? $requested
            : array_filter(array_map('trim', explode(',', (string) $requested)));

        $indexed = [];
        foreach ($allColumns as $col) {
            $indexed[$col['key']] = $col;
        }

        $selected = [];
        foreach ($keys as $k) {
            if (isset($indexed[$k])) {
                $selected[] = $indexed[$k];
            }
        }

        return !empty($selected)
            ? $selected
            : array_values(array_filter($allColumns, fn (array $col) => ($col['default'] ?? true) === true));
    }

    private function buildGroupedSections(Collection $rows, string $groupField, array $sumKeys): array
    {
        return $rows->groupBy(fn (array $r) => ($r[$groupField] ?? '') !== '' ? $r[$groupField] : 'Unassigned')
            ->map(function (Collection $groupRows, string $label) use ($sumKeys) {
                $totals = [];
                foreach ($sumKeys as $k) {
                    $totals[$k] = round((float) $groupRows->sum($k), 2);
                }

                return [
                    'group_label' => $label,
                    'count'       => $groupRows->count(),
                    'totals'      => $totals,
                    'rows'        => $groupRows->values()->all(),
                ];
            })
            ->values()
            ->all();
    }

    private function resolveWindow(string $rangeKey, ?string $customFrom, ?string $customTo): array
    {
        $key = strtolower(trim($rangeKey ?: 'all'));
        $now = Carbon::today();

        if ($key === 'all') {
            return ['all', null, null, 'All Time'];
        }

        if ($key === 'custom') {
            $from = $this->helper->parseDate($customFrom) ?? $now->copy()->startOfMonth();
            $to = $this->helper->parseDate($customTo) ?? $now->copy();
            return ['custom', $from, $to, 'From ' . $from->format('d/m/Y') . ' To ' . $to->format('d/m/Y')];
        }

        $fyStart = $this->helper->fiscalYearStartFor($now, 4);
        $fyEnd = $this->helper->fiscalYearEndFor($now, 4);

        [$start, $end] = match ($key) {
            'today'                            => [$now->copy(), $now->copy()],
            'yesterday'                        => [$now->copy()->subDay(), $now->copy()->subDay()],
            'this_week'                        => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'previous_week', 'last_week'       => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'this_month'                       => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'previous_month', 'last_month'     => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_quarter'                     => [$now->copy()->startOfQuarter(), $now->copy()->endOfQuarter()],
            'previous_quarter', 'last_quarter' => [$now->copy()->subQuarterNoOverflow()->startOfQuarter(), $now->copy()->subQuarterNoOverflow()->endOfQuarter()],
            'previous_year', 'last_year'       => [$fyStart->copy()->subYear(), $fyEnd->copy()->subYear()],
            default                            => [$fyStart, $fyEnd],
        };

        return [$key, $start, $end, 'From ' . $start->format('d/m/Y') . ' To ' . $end->format('d/m/Y')];
    }

    private function sortRows(Collection $rows, string $sortBy, string $sortDir, array $allowed): Collection
    {
        $field = in_array($sortBy, $allowed, true) ? $sortBy : $allowed[0];
        $dir = strtolower($sortDir) === 'asc' ? 'asc' : 'desc';

        return $dir === 'asc'
            ? $rows->sortBy($field)->values()
            : $rows->sortByDesc($field)->values();
    }

    private function normalizeEnum(mixed $value, array $allowed, string $default): string
    {
        $val = strtolower(trim((string) $value));

        return in_array($val, $allowed, true) ? $val : $default;
    }
}

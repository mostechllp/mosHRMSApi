<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsBill;
use App\Models\AccountsBillPayment;
use App\Models\AccountsCurrencyAdjustment;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsPaymentMadeBill;
use App\Models\AccountsVendor;
use App\Models\AccountsVendorCredit;
use App\Models\AccountsVendorCreditBill;
use App\Models\Company;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Zoho Books-aligned Payables Reports Engine:
 * - Vendor Balance Summary
 * - AP Aging Summary
 * - AP Aging Details
 * - Bill Details
 * - Vendor Credit Details
 * - Payments Made
 */
class PayablesReportService
{
    public const DATE_RANGES = SalesReportService::DATE_RANGES;

    public const BILL_STATUSES = ['Draft', 'Open', 'Partially Paid', 'Paid', 'Overdue'];
    public const VENDOR_CREDIT_STATUSES = ['Draft', 'Open', 'Closed'];
    public const PAYMENT_STATUSES = ['Draft', 'Paid'];

    public const AGING_BY_OPTIONS = [
        ['value' => 'due_date',  'label' => 'Bill Due Date'],
        ['value' => 'bill_date', 'label' => 'Bill Date'],
    ];

    public const BILL_DATE_BY_OPTIONS = [
        ['value' => 'bill_date',  'label' => 'Bill Date'],
        ['value' => 'due_date',   'label' => 'Due Date'],
        ['value' => 'created_at', 'label' => 'Created Date'],
    ];

    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Shared filter dropdown options for all Payables reports.
     */
    public function formOptions(?int $companyId): array
    {
        $vendors = collect();
        if (Schema::hasTable('accounts_vendors')) {
            $vendors = $this->scopeCompany(AccountsVendor::query(), $companyId)
                ->orderBy('display_name')
                ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name', 'name'])
                ->map(fn (AccountsVendor $v) => [
                    'id'   => $v->id,
                    'name' => $this->resolveVendorDisplayName($v),
                ])
                ->filter(fn (array $v) => $v['name'] !== '')
                ->values();
        }

        $currencies = ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'];
        if (Schema::hasTable('accounts_bills')) {
            $dbCurrencies = $this->scopeCompany(AccountsBill::query(), $companyId)
                ->whereNotNull('currency')
                ->distinct()
                ->pluck('currency')
                ->filter()
                ->values()
                ->all();
            $currencies = array_values(array_unique(array_merge($currencies, $dbCurrencies)));
        }

        $paymentModes = [];
        $paidThroughAccounts = [];
        if (Schema::hasTable('accounts_payments_made')) {
            $paymentModes = $this->scopeCompany(AccountsPaymentMade::query(), $companyId)
                ->whereNotNull('payment_mode')
                ->distinct()
                ->pluck('payment_mode')
                ->filter()
                ->values()
                ->all();

            $paidThroughAccounts = $this->scopeCompany(AccountsPaymentMade::query(), $companyId)
                ->whereNotNull('paid_through')
                ->distinct()
                ->pluck('paid_through')
                ->filter()
                ->values()
                ->all();
        }

        return [
            'date_ranges'             => self::DATE_RANGES,
            'aging_by_options'        => self::AGING_BY_OPTIONS,
            'bill_date_by_options'    => self::BILL_DATE_BY_OPTIONS,
            'bill_statuses'           => self::BILL_STATUSES,
            'vendor_credit_statuses'  => self::VENDOR_CREDIT_STATUSES,
            'payment_statuses'        => self::PAYMENT_STATUSES,
            'payment_modes'           => $paymentModes,
            'paid_through_accounts'   => $paidThroughAccounts,
            'vendors'                 => $vendors,
            'currencies'              => $currencies,
            'base_currency'           => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
            'default_interval_days'   => 15,
            'default_interval_count'  => 3,
        ];
    }

    /* =====================================================================
     * 1. Vendor Balance Summary
     * ===================================================================== */

    public function vendorBalanceSummary(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_quarter',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        if (!Schema::hasTable('accounts_vendors') || !Schema::hasTable('accounts_bills')) {
            return $this->emptyPayload($companyId, 'vendor_balance_summary', 'Vendor Balance Summary', 'Payables', $dateRangeKey, $startDate, $endDate, $displayPeriod);
        }

        $groupBy = $this->normalizeEnum($filters['group_by'] ?? 'none', ['none', 'currency', 'status'], 'none');
        $vendorId = !empty($filters['vendor_id']) ? (int) $filters['vendor_id'] : null;
        $currencyFilter = !empty($filters['currency']) ? strtoupper(trim((string) $filters['currency'])) : null;
        $hideZero = filter_var($filters['hide_zero_balance'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $search = trim((string) ($filters['search'] ?? ''));

        $exchangeRates = $this->loadExchangeRatesMap($companyId);
        $missingRateCurrencies = [];

        $vendors = $this->scopeCompany(AccountsVendor::query(), $companyId)
            ->when($vendorId, fn (Builder $q) => $q->where('id', $vendorId))
            ->when($currencyFilter, fn (Builder $q) => $q->whereRaw('UPPER(currency) = ?', [$currencyFilter]))
            ->get()
            ->keyBy('id');

        $billsQuery = $this->scopeCompany(AccountsBill::query(), $companyId)
            ->where('status', '!=', 'Draft')
            ->when($vendorId, fn (Builder $q) => $q->where('vendor_id', $vendorId))
            ->when($currencyFilter, fn (Builder $q) => $q->whereRaw('UPPER(currency) = ?', [$currencyFilter]));
        $this->applyDateWindow($billsQuery, 'bill_date', $startDate, $endDate);
        $bills = $billsQuery->get();

        // Direct payments made (excluding Draft)
        $paymentsMade = collect();
        if (Schema::hasTable('accounts_payments_made')) {
            $pmQuery = $this->scopeCompany(AccountsPaymentMade::query(), $companyId)
                ->where('status', '!=', 'Draft')
                ->when($vendorId, fn (Builder $q) => $q->where('vendor_id', $vendorId))
                ->when($currencyFilter, fn (Builder $q) => $q->whereRaw('UPPER(currency) = ?', [$currencyFilter]));
            $this->applyDateWindow($pmQuery, 'payment_date', $startDate, $endDate);
            $paymentsMade = $pmQuery->get();
        }

        // Quick bill payments recorded directly on bills (accounts_bill_payments)
        $billPayments = collect();
        if (Schema::hasTable('accounts_bill_payments')) {
            $bpQuery = $this->scopeCompany(AccountsBillPayment::query(), $companyId)
                ->with('bill:id,currency')
                ->when($vendorId, fn (Builder $q) => $q->where('vendor_id', $vendorId));
            $this->applyDateWindow($bpQuery, 'payment_date', $startDate, $endDate);
            $billPayments = $bpQuery->get();
        }

        // Vendor Credits (excluding Draft)
        $vendorCredits = collect();
        if (Schema::hasTable('accounts_vendor_credits')) {
            $vcQuery = $this->scopeCompany(AccountsVendorCredit::query(), $companyId)
                ->where('status', '!=', 'Draft')
                ->when($vendorId, fn (Builder $q) => $q->where('vendor_id', $vendorId))
                ->when($currencyFilter, fn (Builder $q) => $q->whereRaw('UPPER(currency) = ?', [$currencyFilter]));
            $this->applyDateWindow($vcQuery, 'vendor_credit_date', $startDate, $endDate);
            $vendorCredits = $vcQuery->get();
        }

        // Collect all vendor IDs present in vendors or transactions
        $allVendorIds = $vendors->keys()
            ->merge($bills->pluck('vendor_id'))
            ->merge($paymentsMade->pluck('vendor_id'))
            ->merge($billPayments->pluck('vendor_id'))
            ->merge($vendorCredits->pluck('vendor_id'))
            ->filter()
            ->unique()
            ->values();

        $billsByVendor = $bills->groupBy('vendor_id');
        $pmByVendor = $paymentsMade->groupBy('vendor_id');
        $bpByVendor = $billPayments->groupBy('vendor_id');
        $vcByVendor = $vendorCredits->groupBy('vendor_id');

        $rows = $allVendorIds->map(function ($vid) use (
            $vendors,
            $billsByVendor,
            $pmByVendor,
            $bpByVendor,
            $vcByVendor,
            $exchangeRates,
            &$missingRateCurrencies,
            $groupBy
        ) {
            /** @var AccountsVendor|null $vendor */
            $vendor = $vendors->get($vid);
            $vBills = $billsByVendor->get($vid, collect());
            $vPm = $pmByVendor->get($vid, collect());
            $vBp = $bpByVendor->get($vid, collect());
            $vVc = $vcByVendor->get($vid, collect());

            $vendorName = $vendor
                ? $this->resolveVendorDisplayName($vendor)
                : ($vBills->first()?->vendor_name ?: ($vPm->first()?->vendor_name ?: "Vendor #{$vid}"));

            $vendorCurrency = strtoupper((string) ($vendor?->currency ?: ($vBills->first()?->currency ?: \App\Models\RegionalSetting::getDefaultCurrency())));
            $vendorRate = $this->resolveExchangeRate($vendorCurrency, $exchangeRates, $missingRateCurrencies);

            $openingFcy = (float) ($vendor?->opening_balance ?? 0);
            $openingBcy = round($openingFcy * $vendorRate, 2);

            $billedFcy = (float) $vBills->sum('total');
            $billedBcy = round((float) $vBills->sum(function (AccountsBill $b) use ($exchangeRates, &$missingRateCurrencies) {
                $cur = strtoupper((string) ($b->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
                return (float) $b->total * $this->resolveExchangeRate($cur, $exchangeRates, $missingRateCurrencies);
            }), 2);

            $pmPaidFcy = (float) $vPm->sum('amount_paid');
            $pmPaidBcy = (float) $vPm->sum(function (AccountsPaymentMade $p) use ($exchangeRates, &$missingRateCurrencies) {
                $cur = strtoupper((string) ($p->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
                return (float) $p->amount_paid * $this->resolveExchangeRate($cur, $exchangeRates, $missingRateCurrencies);
            });

            $bpPaidFcy = (float) $vBp->sum('amount');
            $bpPaidBcy = (float) $vBp->sum(function (AccountsBillPayment $bp) use ($exchangeRates, &$missingRateCurrencies) {
                $cur = strtoupper((string) ($bp->bill?->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
                return (float) $bp->amount * $this->resolveExchangeRate($cur, $exchangeRates, $missingRateCurrencies);
            });

            $amountPaidFcy = round($pmPaidFcy + $bpPaidFcy, 2);
            $amountPaidBcy = round($pmPaidBcy + $bpPaidBcy, 2);

            $closingFcy = round($billedFcy - $amountPaidFcy, 2);
            $closingBcy = round($billedBcy - $amountPaidBcy, 2);

            $creditsBcy = round((float) $vVc->sum(function (AccountsVendorCredit $vc) use ($exchangeRates, &$missingRateCurrencies) {
                $cur = strtoupper((string) ($vc->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
                return (float) $vc->total * $this->resolveExchangeRate($cur, $exchangeRates, $missingRateCurrencies);
            }), 2);

            $unusedAdvanceBcy = round((float) $vPm->sum(function (AccountsPaymentMade $p) use ($exchangeRates, &$missingRateCurrencies) {
                $cur = strtoupper((string) ($p->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
                return (float) $p->excess_amount * $this->resolveExchangeRate($cur, $exchangeRates, $missingRateCurrencies);
            }), 2);

            $payableAmountBcy = round($closingBcy - $creditsBcy, 2);
            $statusLabel = ucfirst(strtolower((string) ($vendor?->status ?: 'active')));

            return [
                'vendor_id'              => (int) $vid,
                'vendor_name'            => $vendorName,
                'currency'               => $vendorCurrency,
                'status'                 => $statusLabel,
                'opening_balance'        => $openingBcy,
                'billed_amount'          => $billedBcy,
                'amount_paid'            => $amountPaidBcy,
                'closing_balance'        => $closingBcy,
                'vendor_credits'         => $creditsBcy,
                'unused_advance_payment' => $unusedAdvanceBcy,
                'payable_amount'         => $payableAmountBcy,
                'billed_amount_fcy'      => round($billedFcy, 2),
                'amount_paid_fcy'        => $amountPaidFcy,
                'closing_balance_fcy'    => $closingFcy,
                'group_label'            => match ($groupBy) {
                    'currency' => $vendorCurrency,
                    'status'   => $statusLabel,
                    default    => null,
                },
            ];
        });

        if ($hideZero) {
            $rows = $rows->filter(fn (array $r) => abs($r['closing_balance']) > 0.005 || abs($r['billed_amount']) > 0.005);
        }

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = $rows->filter(fn (array $r) => str_contains(mb_strtolower($r['vendor_name']), $needle));
        }

        $allColumns = [
            ['key' => 'vendor_name',            'label' => 'VENDOR NAME',            'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'billed_amount',          'label' => 'BILLED AMOUNT',          'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'amount_paid',            'label' => 'AMOUNT PAID',            'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'closing_balance',        'label' => 'CLOSING BALANCE',        'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'opening_balance',        'label' => 'OPENING BALANCE',        'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'vendor_credits',         'label' => 'VENDOR CREDITS',         'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'unused_advance_payment', 'label' => 'UNUSED ADVANCE PAYMENT', 'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'payable_amount',         'label' => 'PAYABLE AMOUNT',         'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'currency',               'label' => 'CURRENCY',               'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'billed_amount_fcy',      'label' => 'BILLED AMOUNT (FCY)',    'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'amount_paid_fcy',        'label' => 'AMOUNT PAID (FCY)',      'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'closing_balance_fcy',    'label' => 'CLOSING BALANCE (FCY)',  'align' => 'right', 'format' => 'currency', 'default' => false],
        ];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);
        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'vendor_name', $filters['sort_dir'] ?? 'asc', [
            'vendor_name', 'billed_amount', 'amount_paid', 'closing_balance', 'payable_amount',
        ]);

        $summary = [
            'vendor_count'           => $rows->count(),
            'total_billed_amount'    => round((float) $rows->sum('billed_amount'), 2),
            'total_amount_paid'      => round((float) $rows->sum('amount_paid'), 2),
            'total_closing_balance'  => round((float) $rows->sum('closing_balance'), 2),
            'total_vendor_credits'   => round((float) $rows->sum('vendor_credits'), 2),
        ];

        $topVendors = $rows->sortByDesc('closing_balance')->take(10)->values();
        $chartData = [
            'labels'   => $topVendors->pluck('vendor_name')->all(),
            'datasets' => [
                ['label' => 'Billed Amount (INR)', 'data' => $topVendors->pluck('billed_amount')->all()],
                ['label' => 'Closing Balance (INR)', 'data' => $topVendors->pluck('closing_balance')->all()],
            ],
        ];

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($rows, 'group_label', ['billed_amount', 'amount_paid', 'closing_balance'])
            : [];

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'vendor_balance_summary',
            reportName: 'Vendor Balance Summary',
            category: 'Payables',
            displayPeriod: $displayPeriod,
            columns: $columns,
            availableColumns: $allColumns,
            rows: $rows->values()->all(),
            summary: $summary,
            groups: $groups,
            chartData: $chartData,
            meta: [
                'group_by'                         => $groupBy,
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate
        );
    }

    /* =====================================================================
     * 2. AP Aging Summary
     * ===================================================================== */

    public function apAgingSummary(?int $companyId, array $filters): array
    {
        $asOfDate = $this->helper->parseDate($filters['as_of_date'] ?? null) ?? Carbon::today();
        $agingBy = $this->normalizeEnum($filters['aging_by'] ?? 'due_date', ['due_date', 'bill_date'], 'due_date');
        $intervalDays = max(1, min(180, (int) ($filters['interval_days'] ?? 15)));
        $intervalCount = max(1, min(6, (int) ($filters['interval_count'] ?? 3)));
        $includeCredits = filter_var($filters['include_vendor_credits'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $vendorId = !empty($filters['vendor_id']) ? (int) $filters['vendor_id'] : null;
        $currencyFilter = !empty($filters['currency']) ? strtoupper(trim((string) $filters['currency'])) : null;
        $search = trim((string) ($filters['search'] ?? ''));

        $displayPeriod = 'As of ' . $asOfDate->format('d/m/Y');

        if (!Schema::hasTable('accounts_bills')) {
            return $this->emptyPayload($companyId, 'ap_aging_summary', 'AP Aging Summary', 'Payables', 'custom', null, $asOfDate, $displayPeriod, $asOfDate->toDateString());
        }

        $buckets = $this->buildAgingBuckets($intervalDays, $intervalCount);
        $exchangeRates = $this->loadExchangeRatesMap($companyId);
        $missingRateCurrencies = [];

        $billRows = $this->buildOpenAgingBillRows($companyId, $asOfDate, $agingBy, $buckets, $vendorId, $currencyFilter, $exchangeRates, $missingRateCurrencies);

        // Group by vendor
        $grouped = $billRows->groupBy('vendor_id')->map(function (Collection $items, $vid) use ($buckets) {
            $first = $items->first();
            $row = [
                'vendor_id'      => (int) $vid,
                'vendor_name'    => $first['vendor_name'],
                'bill_count'     => $items->count(),
                'current'        => round((float) $items->sum('current'), 2),
                'vendor_credits' => 0.0,
                'total'          => round((float) $items->sum('balance_due'), 2),
            ];

            foreach ($buckets as $b) {
                $row[$b['key']] = round((float) $items->sum($b['key']), 2);
            }

            return $row;
        });

        // Optionally deduct unused vendor credits as of $asOfDate
        if ($includeCredits && Schema::hasTable('accounts_vendor_credits')) {
            $credits = $this->scopeCompany(AccountsVendorCredit::query(), $companyId)
                ->where('status', 'Open')
                ->where('credits_remaining', '>', 0)
                ->whereDate('vendor_credit_date', '<=', $asOfDate->toDateString())
                ->when($vendorId, fn (Builder $q) => $q->where('vendor_id', $vendorId))
                ->get();

            foreach ($credits->groupBy('vendor_id') as $vid => $vCredits) {
                $creditBcy = round((float) $vCredits->sum(function (AccountsVendorCredit $vc) use ($exchangeRates, &$missingRateCurrencies) {
                    $cur = strtoupper((string) ($vc->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
                    return (float) $vc->credits_remaining * $this->resolveExchangeRate($cur, $exchangeRates, $missingRateCurrencies);
                }), 2);

                if ($grouped->has($vid)) {
                    $r = $grouped->get($vid);
                    $r['vendor_credits'] = $creditBcy;
                    $r['total'] = round($r['total'] - $creditBcy, 2);
                    $grouped->put($vid, $r);
                }
            }
        }

        $rows = $grouped->values();
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = $rows->filter(fn (array $r) => str_contains(mb_strtolower($r['vendor_name']), $needle))->values();
        }

        $allColumns = [
            ['key' => 'vendor_name', 'label' => 'VENDOR NAME', 'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'current',     'label' => 'CURRENT',     'align' => 'right', 'format' => 'currency', 'default' => true],
        ];
        foreach ($buckets as $b) {
            $allColumns[] = ['key' => $b['key'], 'label' => strtoupper($b['label']), 'align' => 'right', 'format' => 'currency', 'default' => true];
        }
        if ($includeCredits) {
            $allColumns[] = ['key' => 'vendor_credits', 'label' => 'VENDOR CREDITS', 'align' => 'right', 'format' => 'currency', 'default' => true];
        }
        $allColumns[] = ['key' => 'total',      'label' => 'TOTAL',      'align' => 'right', 'format' => 'currency', 'default' => true];
        $allColumns[] = ['key' => 'bill_count', 'label' => 'BILL COUNT', 'align' => 'right', 'format' => 'number',   'default' => false];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);
        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'total', $filters['sort_dir'] ?? 'desc', array_merge(
            ['vendor_name', 'current', 'total', 'bill_count'],
            array_column($buckets, 'key')
        ));

        $summary = [
            'vendor_count'  => $rows->count(),
            'total_current' => round((float) $rows->sum('current'), 2),
            'total_overdue' => round((float) $rows->sum('total') - (float) $rows->sum('current'), 2),
            'total_payable' => round((float) $rows->sum('total'), 2),
        ];
        foreach ($buckets as $b) {
            $summary['bucket_' . $b['key']] = round((float) $rows->sum($b['key']), 2);
        }

        $chartLabels = array_merge(['Current'], array_column($buckets, 'label'));
        $chartValues = [round((float) $rows->sum('current'), 2)];
        foreach ($buckets as $b) {
            $chartValues[] = round((float) $rows->sum($b['key']), 2);
        }

        $chartData = [
            'labels'   => $chartLabels,
            'datasets' => [
                ['label' => 'Payable Amount (INR)', 'data' => $chartValues],
            ],
        ];

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'ap_aging_summary',
            reportName: 'AP Aging Summary',
            category: 'Payables',
            displayPeriod: $displayPeriod,
            columns: $columns,
            availableColumns: $allColumns,
            rows: $rows->values()->all(),
            summary: $summary,
            groups: [],
            chartData: $chartData,
            meta: [
                'aging_by'                         => $agingBy,
                'interval_days'                    => $intervalDays,
                'interval_count'                   => $intervalCount,
                'include_vendor_credits'           => $includeCredits,
                'buckets'                          => $buckets,
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            dateRangeKey: 'custom',
            startDate: null,
            endDate: $asOfDate,
            asOf: $asOfDate->toDateString()
        );
    }

    /* =====================================================================
     * 3. AP Aging Details
     * ===================================================================== */

    public function apAgingDetails(?int $companyId, array $filters): array
    {
        $asOfDate = $this->helper->parseDate($filters['as_of_date'] ?? null) ?? Carbon::today();
        $agingBy = $this->normalizeEnum($filters['aging_by'] ?? 'due_date', ['due_date', 'bill_date'], 'due_date');
        $intervalDays = max(1, min(180, (int) ($filters['interval_days'] ?? 15)));
        $intervalCount = max(1, min(6, (int) ($filters['interval_count'] ?? 3)));
        $groupBy = $this->normalizeEnum($filters['group_by'] ?? 'none', ['none', 'vendor', 'aging_bucket', 'status'], 'none');
        $vendorId = !empty($filters['vendor_id']) ? (int) $filters['vendor_id'] : null;
        $currencyFilter = !empty($filters['currency']) ? strtoupper(trim((string) $filters['currency'])) : null;
        $search = trim((string) ($filters['search'] ?? ''));

        $displayPeriod = 'As of ' . $asOfDate->format('d/m/Y');

        if (!Schema::hasTable('accounts_bills')) {
            return $this->emptyPayload($companyId, 'ap_aging_details', 'AP Aging Details', 'Payables', 'custom', null, $asOfDate, $displayPeriod, $asOfDate->toDateString());
        }

        $buckets = $this->buildAgingBuckets($intervalDays, $intervalCount);
        $exchangeRates = $this->loadExchangeRatesMap($companyId);
        $missingRateCurrencies = [];

        $rows = $this->buildOpenAgingBillRows($companyId, $asOfDate, $agingBy, $buckets, $vendorId, $currencyFilter, $exchangeRates, $missingRateCurrencies, $groupBy);

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = $rows->filter(function (array $r) use ($needle) {
                return str_contains(mb_strtolower($r['vendor_name']), $needle)
                    || str_contains(mb_strtolower($r['bill_number']), $needle);
            })->values();
        }

        $allColumns = [
            ['key' => 'bill_date',       'label' => 'DATE',          'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'bill_number',     'label' => 'BILL #',        'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'vendor_name',     'label' => 'VENDOR NAME',   'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'status',          'label' => 'STATUS',        'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'due_date',        'label' => 'DUE DATE',      'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'age',             'label' => 'AGE (DAYS)',    'align' => 'right', 'format' => 'number',   'default' => true],
            ['key' => 'amount',          'label' => 'AMOUNT',        'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'balance_due',     'label' => 'BALANCE DUE',   'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'current',         'label' => 'CURRENT',       'align' => 'right', 'format' => 'currency', 'default' => false],
        ];
        foreach ($buckets as $b) {
            $allColumns[] = ['key' => $b['key'], 'label' => strtoupper($b['label']), 'align' => 'right', 'format' => 'currency', 'default' => false];
        }
        $allColumns[] = ['key' => 'aging_bucket',    'label' => 'AGING BUCKET',      'align' => 'left',  'format' => 'text',     'default' => false];
        $allColumns[] = ['key' => 'order_number',    'label' => 'ORDER NUMBER',      'align' => 'left',  'format' => 'text',     'default' => false];
        $allColumns[] = ['key' => 'payment_terms',   'label' => 'PAYMENT TERMS',     'align' => 'left',  'format' => 'text',     'default' => false];
        $allColumns[] = ['key' => 'currency',        'label' => 'CURRENCY',          'align' => 'left',  'format' => 'text',     'default' => false];
        $allColumns[] = ['key' => 'amount_fcy',      'label' => 'AMOUNT (FCY)',      'align' => 'right', 'format' => 'currency', 'default' => false];
        $allColumns[] = ['key' => 'balance_due_fcy', 'label' => 'BALANCE DUE (FCY)', 'align' => 'right', 'format' => 'currency', 'default' => false];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);
        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'age', $filters['sort_dir'] ?? 'desc', [
            'bill_date', 'due_date', 'bill_number', 'vendor_name', 'status', 'age', 'amount', 'balance_due',
        ]);

        $summary = [
            'bill_count'        => $rows->count(),
            'total_amount'      => round((float) $rows->sum('amount'), 2),
            'total_balance_due' => round((float) $rows->sum('balance_due'), 2),
            'total_current'     => round((float) $rows->sum('current'), 2),
            'total_overdue'     => round((float) $rows->sum('balance_due') - (float) $rows->sum('current'), 2),
        ];

        $byBucket = $rows->groupBy('aging_bucket')->map(fn (Collection $g, string $label) => [
            'bucket' => $label,
            'count'  => $g->count(),
            'amount' => round((float) $g->sum('balance_due'), 2),
        ])->values();

        $chartData = [
            'labels'   => $byBucket->pluck('bucket')->all(),
            'datasets' => [
                ['label' => 'Balance Due (INR)', 'data' => $byBucket->pluck('amount')->all()],
            ],
        ];

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($rows, 'group_label', ['amount', 'balance_due'])
            : [];

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'ap_aging_details',
            reportName: 'AP Aging Details',
            category: 'Payables',
            displayPeriod: $displayPeriod,
            columns: $columns,
            availableColumns: $allColumns,
            rows: $rows->values()->all(),
            summary: $summary,
            groups: $groups,
            chartData: $chartData,
            meta: [
                'aging_by'                         => $agingBy,
                'group_by'                         => $groupBy,
                'interval_days'                    => $intervalDays,
                'interval_count'                   => $intervalCount,
                'buckets'                          => $buckets,
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            dateRangeKey: 'custom',
            startDate: null,
            endDate: $asOfDate,
            asOf: $asOfDate->toDateString()
        );
    }

    /* =====================================================================
     * 4. Bill Details
     * ===================================================================== */

    public function billDetails(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        if (!Schema::hasTable('accounts_bills')) {
            return $this->emptyPayload($companyId, 'bill_details', 'Bill Details', 'Payables', $dateRangeKey, $startDate, $endDate, $displayPeriod);
        }

        $dateBy = $this->normalizeEnum($filters['date_by'] ?? 'bill_date', ['bill_date', 'due_date', 'created_at'], 'bill_date');
        $groupBy = $this->normalizeEnum($filters['group_by'] ?? 'none', ['none', 'status', 'vendor', 'month'], 'none');
        $vendorId = !empty($filters['vendor_id']) ? (int) $filters['vendor_id'] : null;
        $statusFilter = !empty($filters['status']) ? trim((string) $filters['status']) : null;
        $currencyFilter = !empty($filters['currency']) ? strtoupper(trim((string) $filters['currency'])) : null;
        $search = trim((string) ($filters['search'] ?? ''));

        $query = $this->scopeCompany(AccountsBill::query(), $companyId)
            ->with('vendor:id,display_name,company_name,first_name,last_name,name');

        $this->applyDateWindow($query, $dateBy, $startDate, $endDate);

        if ($vendorId) {
            $query->where('vendor_id', $vendorId);
        }
        if ($statusFilter && strtolower($statusFilter) !== 'all') {
            $query->where('status', $statusFilter);
        }
        if ($currencyFilter) {
            $query->whereRaw('UPPER(currency) = ?', [$currencyFilter]);
        }
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search) {
                $q->where('bill_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%");
            });
        }

        $bills = $query->orderByDesc($dateBy)->orderByDesc('id')->get();
        $exchangeRates = $this->loadExchangeRatesMap($companyId);
        $missingRateCurrencies = [];

        $rows = $bills->map(function (AccountsBill $bill) use ($exchangeRates, &$missingRateCurrencies, $groupBy) {
            $currency = strtoupper((string) ($bill->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
            $rate = $this->resolveExchangeRate($currency, $exchangeRates, $missingRateCurrencies);
            $vendorName = $bill->vendor
                ? $this->resolveVendorDisplayName($bill->vendor)
                : ($bill->vendor_name ?: '—');

            $status = $bill->status ?: 'Draft';
            $anchor = $bill->bill_date ?? $bill->created_at;

            return [
                'id'              => $bill->id,
                'status'          => $status,
                'bill_date'       => $bill->bill_date?->toDateString(),
                'due_date'        => $bill->due_date?->toDateString(),
                'bill_number'     => $bill->bill_number,
                'vendor_id'       => $bill->vendor_id,
                'vendor_name'     => $vendorName,
                'order_number'    => $bill->order_number ?? '',
                'payment_terms'   => $bill->payment_terms ?? '',
                'subject'         => $bill->subject ?? '',
                'currency'        => $currency,
                'subtotal'        => round((float) $bill->subtotal * $rate, 2),
                'discount_amount' => round((float) $bill->discount_amount * $rate, 2),
                'tax_total'       => round((float) $bill->tax_total * $rate, 2),
                'adjustment'      => round((float) $bill->adjustment * $rate, 2),
                'amount'          => round((float) $bill->total * $rate, 2),
                'amount_paid'     => round((float) $bill->amount_paid * $rate, 2),
                'balance_due'     => round((float) $bill->balance_due * $rate, 2),
                'amount_fcy'      => round((float) $bill->total, 2),
                'balance_due_fcy' => round((float) $bill->balance_due, 2),
                'group_label'     => match ($groupBy) {
                    'status' => $status,
                    'vendor' => $vendorName,
                    'month'  => $anchor ? Carbon::parse($anchor)->format('M Y') : 'Unknown',
                    default  => null,
                },
            ];
        });

        $allColumns = [
            ['key' => 'status',          'label' => 'STATUS',            'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'bill_date',       'label' => 'BILL DATE',         'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'due_date',        'label' => 'DUE DATE',          'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'bill_number',     'label' => 'BILL #',            'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'vendor_name',     'label' => 'VENDOR NAME',       'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'amount',          'label' => 'AMOUNT',            'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'balance_due',     'label' => 'BALANCE DUE',       'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'order_number',    'label' => 'ORDER NUMBER',      'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'payment_terms',   'label' => 'PAYMENT TERMS',     'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'subject',         'label' => 'SUBJECT',           'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'currency',        'label' => 'CURRENCY',          'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'subtotal',        'label' => 'SUBTOTAL',          'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'discount_amount', 'label' => 'DISCOUNT',          'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'tax_total',       'label' => 'TAX TOTAL',         'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'adjustment',      'label' => 'ADJUSTMENT',        'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'amount_paid',     'label' => 'AMOUNT PAID',       'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'amount_fcy',      'label' => 'AMOUNT (FCY)',      'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'balance_due_fcy', 'label' => 'BALANCE DUE (FCY)', 'align' => 'right', 'format' => 'currency', 'default' => false],
        ];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);
        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'bill_date', $filters['sort_dir'] ?? 'desc', [
            'bill_date', 'due_date', 'bill_number', 'vendor_name', 'status', 'amount', 'balance_due',
        ]);

        $byStatus = $rows->groupBy('status')->map(fn (Collection $g, string $status) => [
            'status' => $status,
            'count'  => $g->count(),
            'amount' => round((float) $g->sum('amount'), 2),
        ])->values();

        $summary = [
            'bill_count'        => $rows->count(),
            'total_amount'      => round((float) $rows->sum('amount'), 2),
            'total_paid'        => round((float) $rows->sum('amount_paid'), 2),
            'total_balance_due' => round((float) $rows->sum('balance_due'), 2),
        ];

        $chartData = [
            'labels'   => $byStatus->pluck('status')->all(),
            'datasets' => [
                ['label' => 'Bill Amount (INR)', 'data' => $byStatus->pluck('amount')->all()],
                ['label' => 'Bill Count', 'data' => $byStatus->pluck('count')->all()],
            ],
        ];

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($rows, 'group_label', ['amount', 'amount_paid', 'balance_due'])
            : [];

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'bill_details',
            reportName: 'Bill Details',
            category: 'Payables',
            displayPeriod: $displayPeriod,
            columns: $columns,
            availableColumns: $allColumns,
            rows: $rows->values()->all(),
            summary: $summary,
            groups: $groups,
            chartData: $chartData,
            meta: [
                'date_by'                          => $dateBy,
                'group_by'                         => $groupBy,
                'by_status'                        => $byStatus->all(),
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate
        );
    }

    /* =====================================================================
     * 5. Vendor Credit Details
     * ===================================================================== */

    public function vendorCreditDetails(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        if (!Schema::hasTable('accounts_vendor_credits')) {
            return $this->emptyPayload($companyId, 'vendor_credit_details', 'Vendor Credit Details', 'Payables', $dateRangeKey, $startDate, $endDate, $displayPeriod);
        }

        $groupBy = $this->normalizeEnum($filters['group_by'] ?? 'none', ['none', 'status', 'vendor', 'month'], 'none');
        $vendorId = !empty($filters['vendor_id']) ? (int) $filters['vendor_id'] : null;
        $statusFilter = !empty($filters['status']) ? trim((string) $filters['status']) : null;
        $currencyFilter = !empty($filters['currency']) ? strtoupper(trim((string) $filters['currency'])) : null;
        $search = trim((string) ($filters['search'] ?? ''));

        $query = $this->scopeCompany(AccountsVendorCredit::query(), $companyId)
            ->with(['vendor:id,display_name,company_name,first_name,last_name,name', 'appliedBills']);

        $this->applyDateWindow($query, 'vendor_credit_date', $startDate, $endDate);

        if ($vendorId) {
            $query->where('vendor_id', $vendorId);
        }
        if ($statusFilter && strtolower($statusFilter) !== 'all') {
            $query->where('status', $statusFilter);
        }
        if ($currencyFilter) {
            $query->whereRaw('UPPER(currency) = ?', [$currencyFilter]);
        }
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search) {
                $q->where('credit_note_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%");
            });
        }

        $credits = $query->orderByDesc('vendor_credit_date')->orderByDesc('id')->get();
        $exchangeRates = $this->loadExchangeRatesMap($companyId);
        $missingRateCurrencies = [];

        $rows = $credits->map(function (AccountsVendorCredit $vc) use ($exchangeRates, &$missingRateCurrencies, $groupBy) {
            $currency = strtoupper((string) ($vc->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
            $rate = $this->resolveExchangeRate($currency, $exchangeRates, $missingRateCurrencies);
            $vendorName = $vc->vendor
                ? $this->resolveVendorDisplayName($vc->vendor)
                : ($vc->vendor_name ?: '—');

            $billNumbers = $vc->appliedBills->pluck('bill_number')->filter()->unique()->implode(', ');
            $status = $vc->status ?: 'Draft';
            $anchor = $vc->vendor_credit_date ?? $vc->created_at;

            return [
                'id'                 => $vc->id,
                'status'             => $status,
                'vendor_credit_date' => $vc->vendor_credit_date?->toDateString(),
                'credit_note_number' => $vc->credit_note_number,
                'vendor_id'          => $vc->vendor_id,
                'vendor_name'        => $vendorName,
                'bill_numbers'       => $billNumbers ?: '—',
                'order_number'       => $vc->order_number ?? '',
                'subject'            => $vc->subject ?? '',
                'currency'           => $currency,
                'subtotal'           => round((float) $vc->subtotal * $rate, 2),
                'discount_amount'    => round((float) $vc->discount_amount * $rate, 2),
                'tax_amount'         => round((float) $vc->tax_amount * $rate, 2),
                'adjustment'         => round((float) $vc->adjustment * $rate, 2),
                'amount'             => round((float) $vc->total * $rate, 2),
                'credits_used'       => round((float) $vc->credits_used * $rate, 2),
                'balance'            => round((float) $vc->credits_remaining * $rate, 2),
                'amount_fcy'         => round((float) $vc->total, 2),
                'balance_fcy'        => round((float) $vc->credits_remaining, 2),
                'group_label'        => match ($groupBy) {
                    'status' => $status,
                    'vendor' => $vendorName,
                    'month'  => $anchor ? Carbon::parse($anchor)->format('M Y') : 'Unknown',
                    default  => null,
                },
            ];
        });

        $allColumns = [
            ['key' => 'status',             'label' => 'STATUS',          'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'vendor_credit_date', 'label' => 'DATE',            'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'credit_note_number', 'label' => 'VENDOR CREDIT #', 'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'vendor_name',        'label' => 'VENDOR NAME',     'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'bill_numbers',       'label' => 'BILL #',          'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'amount',             'label' => 'AMOUNT',          'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'balance',            'label' => 'BALANCE',         'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'order_number',       'label' => 'ORDER NUMBER',    'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'subject',            'label' => 'SUBJECT',         'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'currency',           'label' => 'CURRENCY',        'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'subtotal',           'label' => 'SUBTOTAL',        'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'discount_amount',    'label' => 'DISCOUNT',        'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'tax_amount',         'label' => 'TAX AMOUNT',      'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'adjustment',         'label' => 'ADJUSTMENT',      'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'credits_used',       'label' => 'CREDITS USED',    'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'amount_fcy',         'label' => 'AMOUNT (FCY)',    'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'balance_fcy',        'label' => 'BALANCE (FCY)',   'align' => 'right', 'format' => 'currency', 'default' => false],
        ];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);
        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'vendor_credit_date', $filters['sort_dir'] ?? 'desc', [
            'vendor_credit_date', 'credit_note_number', 'vendor_name', 'status', 'amount', 'balance',
        ]);

        $byStatus = $rows->groupBy('status')->map(fn (Collection $g, string $status) => [
            'status' => $status,
            'count'  => $g->count(),
            'amount' => round((float) $g->sum('amount'), 2),
        ])->values();

        $summary = [
            'credit_count'      => $rows->count(),
            'total_amount'      => round((float) $rows->sum('amount'), 2),
            'total_used'        => round((float) $rows->sum('credits_used'), 2),
            'total_remaining'   => round((float) $rows->sum('balance'), 2),
        ];

        $chartData = [
            'labels'   => $byStatus->pluck('status')->all(),
            'datasets' => [
                ['label' => 'Credit Amount (INR)', 'data' => $byStatus->pluck('amount')->all()],
                ['label' => 'Count', 'data' => $byStatus->pluck('count')->all()],
            ],
        ];

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($rows, 'group_label', ['amount', 'credits_used', 'balance'])
            : [];

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'vendor_credit_details',
            reportName: 'Vendor Credit Details',
            category: 'Payables',
            displayPeriod: $displayPeriod,
            columns: $columns,
            availableColumns: $allColumns,
            rows: $rows->values()->all(),
            summary: $summary,
            groups: $groups,
            chartData: $chartData,
            meta: [
                'group_by'                         => $groupBy,
                'by_status'                        => $byStatus->all(),
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate
        );
    }

    /* =====================================================================
     * 6. Payments Made
     * ===================================================================== */

    public function paymentsMade(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        if (!Schema::hasTable('accounts_payments_made') && !Schema::hasTable('accounts_bill_payments')) {
            return $this->emptyPayload($companyId, 'payments_made', 'Payments Made', 'Payables', $dateRangeKey, $startDate, $endDate, $displayPeriod);
        }

        $groupBy = $this->normalizeEnum($filters['group_by'] ?? 'none', ['none', 'vendor', 'payment_mode', 'paid_through', 'status', 'month'], 'none');
        $vendorId = !empty($filters['vendor_id']) ? (int) $filters['vendor_id'] : null;
        $statusFilter = !empty($filters['status']) ? trim((string) $filters['status']) : null;
        $paymentMode = !empty($filters['payment_mode']) ? trim((string) $filters['payment_mode']) : null;
        $paidThrough = !empty($filters['paid_through']) ? trim((string) $filters['paid_through']) : null;
        $paymentType = !empty($filters['payment_type']) ? trim((string) $filters['payment_type']) : null;
        $currencyFilter = !empty($filters['currency']) ? strtoupper(trim((string) $filters['currency'])) : null;
        $search = trim((string) ($filters['search'] ?? ''));

        $exchangeRates = $this->loadExchangeRatesMap($companyId);
        $missingRateCurrencies = [];

        $rows = collect();

        if (Schema::hasTable('accounts_payments_made')) {
            $pmQuery = $this->scopeCompany(AccountsPaymentMade::query(), $companyId)
                ->with(['vendor:id,display_name,company_name,first_name,last_name,name', 'bills']);
            $this->applyDateWindow($pmQuery, 'payment_date', $startDate, $endDate);

            if ($vendorId) {
                $pmQuery->where('vendor_id', $vendorId);
            }
            if ($statusFilter && strtolower($statusFilter) !== 'all') {
                $pmQuery->where('status', $statusFilter);
            }
            if ($paymentMode) {
                $pmQuery->where('payment_mode', $paymentMode);
            }
            if ($paidThrough) {
                $pmQuery->where('paid_through', $paidThrough);
            }
            if ($paymentType) {
                $pmQuery->where('payment_type', $paymentType);
            }
            if ($currencyFilter) {
                $pmQuery->whereRaw('UPPER(currency) = ?', [$currencyFilter]);
            }
            if ($search !== '') {
                $pmQuery->where(function (Builder $q) use ($search) {
                    $q->where('payment_number', 'like', "%{$search}%")
                        ->orWhere('reference_number', 'like', "%{$search}%")
                        ->orWhere('vendor_name', 'like', "%{$search}%");
                });
            }

            $rows = $rows->merge($pmQuery->get()->map(function (AccountsPaymentMade $p) use ($exchangeRates, &$missingRateCurrencies, $groupBy) {
                $currency = strtoupper((string) ($p->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
                $rate = $this->resolveExchangeRate($currency, $exchangeRates, $missingRateCurrencies);
                $vendorName = $p->vendor
                    ? $this->resolveVendorDisplayName($p->vendor)
                    : ($p->vendor_name ?: '—');
                $billNumbers = $p->bills->pluck('bill_number')->filter()->unique()->implode(', ');
                $status = $p->status ?: 'Paid';
                $mode = $p->payment_mode ?: '—';
                $through = $p->paid_through ?: '—';
                $anchor = $p->payment_date ?? $p->created_at;

                return [
                    'id'               => 'pm_' . $p->id,
                    'payment_date'     => $p->payment_date?->toDateString(),
                    'payment_number'   => $p->payment_number,
                    'reference_number' => $p->reference_number ?? '',
                    'vendor_id'        => $p->vendor_id,
                    'vendor_name'      => $vendorName,
                    'bill_numbers'     => $billNumbers ?: '—',
                    'payment_mode'     => $mode,
                    'paid_through'     => $through,
                    'status'           => $status,
                    'payment_type'     => $p->payment_type ?: 'Bill Payment',
                    'currency'         => $currency,
                    'tds_tax_name'     => $p->tds_tax_name ?? '',
                    'tds_amount'       => round((float) $p->tds_amount * $rate, 2),
                    'applied_amount'   => round((float) $p->applied_amount * $rate, 2),
                    'excess_amount'    => round((float) $p->excess_amount * $rate, 2),
                    'refunded_amount'  => round((float) $p->refunded_amount * $rate, 2),
                    'amount'           => round((float) $p->amount_paid * $rate, 2),
                    'amount_fcy'       => round((float) $p->amount_paid, 2),
                    'group_label'      => match ($groupBy) {
                        'vendor'       => $vendorName,
                        'payment_mode' => $mode,
                        'paid_through' => $through,
                        'status'       => $status,
                        'month'        => $anchor ? Carbon::parse($anchor)->format('M Y') : 'Unknown',
                        default        => null,
                    },
                ];
            }));
        }

        // Also include direct bill payments (accounts_bill_payments) when not filtered out by payment_type
        if (Schema::hasTable('accounts_bill_payments') && (!$paymentType || $paymentType === 'Direct Bill Payment')) {
            $bpQuery = $this->scopeCompany(AccountsBillPayment::query(), $companyId)
                ->with(['vendor:id,display_name,company_name,first_name,last_name,name', 'bill:id,bill_number,currency,vendor_name']);
            $this->applyDateWindow($bpQuery, 'payment_date', $startDate, $endDate);

            if ($vendorId) {
                $bpQuery->where('vendor_id', $vendorId);
            }
            if ($statusFilter && strtolower($statusFilter) !== 'all' && strtolower($statusFilter) !== 'paid') {
                $bpQuery->whereRaw('1 = 0');
            }
            if ($paymentMode) {
                $bpQuery->where('payment_mode', $paymentMode);
            }
            if ($paidThrough) {
                $bpQuery->where('paid_through', $paidThrough);
            }
            if ($search !== '') {
                $bpQuery->where(function (Builder $q) use ($search) {
                    $q->where('payment_number', 'like', "%{$search}%")
                        ->orWhere('reference_number', 'like', "%{$search}%");
                });
            }

            $bpRows = $bpQuery->get()->filter(function (AccountsBillPayment $bp) use ($currencyFilter) {
                if (!$currencyFilter) {
                    return true;
                }
                return strtoupper((string) ($bp->bill?->currency ?: \App\Models\RegionalSetting::getDefaultCurrency())) === $currencyFilter;
            })->map(function (AccountsBillPayment $bp) use ($exchangeRates, &$missingRateCurrencies, $groupBy) {
                $currency = strtoupper((string) ($bp->bill?->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
                $rate = $this->resolveExchangeRate($currency, $exchangeRates, $missingRateCurrencies);
                $vendorName = $bp->vendor
                    ? $this->resolveVendorDisplayName($bp->vendor)
                    : ($bp->bill?->vendor_name ?: '—');
                $mode = $bp->payment_mode ?: '—';
                $through = $bp->paid_through ?: '—';
                $anchor = $bp->payment_date ?? $bp->created_at;

                return [
                    'id'               => 'bp_' . $bp->id,
                    'payment_date'     => $bp->payment_date?->toDateString(),
                    'payment_number'   => $bp->payment_number,
                    'reference_number' => $bp->reference_number ?? '',
                    'vendor_id'        => $bp->vendor_id,
                    'vendor_name'      => $vendorName,
                    'bill_numbers'     => $bp->bill?->bill_number ?: '—',
                    'payment_mode'     => $mode,
                    'paid_through'     => $through,
                    'status'           => 'Paid',
                    'payment_type'     => 'Direct Bill Payment',
                    'currency'         => $currency,
                    'tds_tax_name'     => '',
                    'tds_amount'       => 0.0,
                    'applied_amount'   => round((float) $bp->amount * $rate, 2),
                    'excess_amount'    => 0.0,
                    'refunded_amount'  => 0.0,
                    'amount'           => round((float) $bp->amount * $rate, 2),
                    'amount_fcy'       => round((float) $bp->amount, 2),
                    'group_label'      => match ($groupBy) {
                        'vendor'       => $vendorName,
                        'payment_mode' => $mode,
                        'paid_through' => $through,
                        'status'       => 'Paid',
                        'month'        => $anchor ? Carbon::parse($anchor)->format('M Y') : 'Unknown',
                        default        => null,
                    },
                ];
            });

            $rows = $rows->merge($bpRows);
        }

        $allColumns = [
            ['key' => 'payment_date',     'label' => 'DATE',            'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'payment_number',   'label' => 'PAYMENT #',       'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'reference_number', 'label' => 'REFERENCE #',     'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'vendor_name',      'label' => 'VENDOR NAME',     'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'bill_numbers',     'label' => 'BILL #',          'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'payment_mode',     'label' => 'PAYMENT MODE',    'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'paid_through',     'label' => 'PAID THROUGH',    'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'status',           'label' => 'STATUS',          'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'amount',           'label' => 'AMOUNT',          'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'payment_type',     'label' => 'PAYMENT TYPE',    'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'currency',         'label' => 'CURRENCY',        'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'tds_tax_name',     'label' => 'TDS TAX',         'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'tds_amount',       'label' => 'TDS AMOUNT',      'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'applied_amount',   'label' => 'APPLIED AMOUNT',  'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'excess_amount',    'label' => 'EXCESS AMOUNT',   'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'refunded_amount',  'label' => 'REFUNDED AMOUNT', 'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'amount_fcy',       'label' => 'AMOUNT (FCY)',    'align' => 'right', 'format' => 'currency', 'default' => false],
        ];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);
        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'payment_date', $filters['sort_dir'] ?? 'desc', [
            'payment_date', 'payment_number', 'vendor_name', 'payment_mode', 'status', 'amount',
        ]);

        $byMode = $rows->groupBy('payment_mode')->map(fn (Collection $g, string $mode) => [
            'payment_mode' => $mode,
            'count'        => $g->count(),
            'amount'       => round((float) $g->sum('amount'), 2),
        ])->values();

        $summary = [
            'payment_count'   => $rows->count(),
            'total_amount'    => round((float) $rows->sum('amount'), 2),
            'total_applied'   => round((float) $rows->sum('applied_amount'), 2),
            'total_excess'    => round((float) $rows->sum('excess_amount'), 2),
            'total_tds'       => round((float) $rows->sum('tds_amount'), 2),
        ];

        $chartData = [
            'labels'   => $byMode->pluck('payment_mode')->all(),
            'datasets' => [
                ['label' => 'Amount Paid (INR)', 'data' => $byMode->pluck('amount')->all()],
            ],
        ];

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($rows, 'group_label', ['amount', 'applied_amount', 'excess_amount'])
            : [];

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'payments_made',
            reportName: 'Payments Made',
            category: 'Payables',
            displayPeriod: $displayPeriod,
            columns: $columns,
            availableColumns: $allColumns,
            rows: $rows->values()->all(),
            summary: $summary,
            groups: $groups,
            chartData: $chartData,
            meta: [
                'group_by'                         => $groupBy,
                'by_payment_mode'                  => $byMode->all(),
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate
        );
    }

    /* =====================================================================
     * Aging & Balance Reconstruction Helpers
     * ===================================================================== */

    private function buildAgingBuckets(int $intervalDays, int $intervalCount): array
    {
        $buckets = [];
        for ($i = 0; $i < $intervalCount; $i++) {
            $min = $i * $intervalDays + 1;
            $max = ($i + 1) * $intervalDays;
            $buckets[] = [
                'key'   => 'bucket_' . ($i + 1),
                'label' => "{$min}-{$max} Days",
                'min'   => $min,
                'max'   => $max,
            ];
        }
        $overMin = $intervalCount * $intervalDays;
        $buckets[] = [
            'key'   => 'bucket_over',
            'label' => "> {$overMin} Days",
            'min'   => $overMin + 1,
            'max'   => null,
        ];

        return $buckets;
    }

    private function buildOpenAgingBillRows(
        ?int $companyId,
        Carbon $asOfDate,
        string $agingBy,
        array $buckets,
        ?int $vendorId,
        ?string $currencyFilter,
        array $exchangeRates,
        array &$missingRateCurrencies,
        string $groupBy = 'none'
    ): Collection {
        $isHistorical = $asOfDate->lt(Carbon::today());
        $asOfStr = $asOfDate->toDateString();

        $query = $this->scopeCompany(AccountsBill::query(), $companyId)
            ->with('vendor:id,display_name,company_name,first_name,last_name,name')
            ->where('status', '!=', 'Draft')
            ->whereDate('bill_date', '<=', $asOfStr)
            ->when($vendorId, fn (Builder $q) => $q->where('vendor_id', $vendorId))
            ->when($currencyFilter, fn (Builder $q) => $q->whereRaw('UPPER(currency) = ?', [$currencyFilter]));

        if (!$isHistorical) {
            $query->where('balance_due', '>', 0);
        }

        $bills = $query->get();
        if ($bills->isEmpty()) {
            return collect();
        }

        $billIds = $bills->pluck('id')->all();
        $paidAsOfMap = $isHistorical ? $this->loadHistoricalBillSettlements($billIds, $asOfStr) : [];

        return $bills->map(function (AccountsBill $bill) use (
            $isHistorical,
            $paidAsOfMap,
            $asOfDate,
            $agingBy,
            $buckets,
            $exchangeRates,
            &$missingRateCurrencies,
            $groupBy
        ) {
            $balanceFcy = $isHistorical
                ? max(0.0, round((float) $bill->total - ($paidAsOfMap[$bill->id] ?? 0.0), 2))
                : round((float) $bill->balance_due, 2);

            if ($balanceFcy <= 0.005) {
                return null;
            }

            $currency = strtoupper((string) ($bill->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
            $rate = $this->resolveExchangeRate($currency, $exchangeRates, $missingRateCurrencies);
            $amountBcy = round((float) $bill->total * $rate, 2);
            $balanceBcy = round($balanceFcy * $rate, 2);

            $anchorDate = $agingBy === 'bill_date'
                ? ($bill->bill_date ?? $bill->created_at)
                : ($bill->due_date ?? $bill->bill_date ?? $bill->created_at);

            $ageDays = $anchorDate
                ? (int) Carbon::parse($anchorDate)->startOfDay()->diffInDays($asOfDate->copy()->startOfDay(), false)
                : 0;

            $vendorName = $bill->vendor
                ? $this->resolveVendorDisplayName($bill->vendor)
                : ($bill->vendor_name ?: '—');

            $bucketValues = ['current' => 0.0];
            foreach ($buckets as $b) {
                $bucketValues[$b['key']] = 0.0;
            }

            $agingBucketLabel = 'Current';
            if ($ageDays <= 0) {
                $bucketValues['current'] = $balanceBcy;
            } else {
                foreach ($buckets as $b) {
                    $matches = $b['max'] === null
                        ? ($ageDays >= $b['min'])
                        : ($ageDays >= $b['min'] && $ageDays <= $b['max']);
                    if ($matches) {
                        $bucketValues[$b['key']] = $balanceBcy;
                        $agingBucketLabel = $b['label'];
                        break;
                    }
                }
            }

            $status = $bill->status ?: 'Open';

            return array_merge([
                'id'              => $bill->id,
                'bill_date'       => $bill->bill_date?->toDateString(),
                'due_date'        => $bill->due_date?->toDateString(),
                'bill_number'     => $bill->bill_number,
                'vendor_id'       => $bill->vendor_id,
                'vendor_name'     => $vendorName,
                'status'          => $status,
                'age'             => max(0, $ageDays),
                'aging_bucket'    => $agingBucketLabel,
                'order_number'    => $bill->order_number ?? '',
                'payment_terms'   => $bill->payment_terms ?? '',
                'currency'        => $currency,
                'amount'          => $amountBcy,
                'balance_due'     => $balanceBcy,
                'amount_fcy'      => round((float) $bill->total, 2),
                'balance_due_fcy' => $balanceFcy,
                'group_label'     => match ($groupBy) {
                    'vendor'       => $vendorName,
                    'aging_bucket' => $agingBucketLabel,
                    'status'       => $status,
                    default        => null,
                },
            ], $bucketValues);
        })->filter()->values();
    }

    /**
     * Sum payments and vendor credits applied to bills on or before $asOfStr.
     */
    private function loadHistoricalBillSettlements(array $billIds, string $asOfStr): array
    {
        $settled = [];

        if (Schema::hasTable('accounts_payment_made_bills') && Schema::hasTable('accounts_payments_made')) {
            $pmRows = AccountsPaymentMadeBill::query()
                ->join('accounts_payments_made', 'accounts_payments_made.id', '=', 'accounts_payment_made_bills.payment_made_id')
                ->whereIn('accounts_payment_made_bills.bill_id', $billIds)
                ->where('accounts_payments_made.status', '!=', 'Draft')
                ->whereNull('accounts_payments_made.deleted_at')
                ->whereDate('accounts_payments_made.payment_date', '<=', $asOfStr)
                ->selectRaw('accounts_payment_made_bills.bill_id, SUM(accounts_payment_made_bills.applied_amount) as total_applied')
                ->groupBy('accounts_payment_made_bills.bill_id')
                ->get();

            foreach ($pmRows as $r) {
                $settled[$r->bill_id] = ($settled[$r->bill_id] ?? 0.0) + (float) $r->total_applied;
            }
        }

        if (Schema::hasTable('accounts_bill_payments')) {
            $bpRows = AccountsBillPayment::query()
                ->whereIn('bill_id', $billIds)
                ->whereDate('payment_date', '<=', $asOfStr)
                ->selectRaw('bill_id, SUM(amount) as total_paid')
                ->groupBy('bill_id')
                ->get();

            foreach ($bpRows as $r) {
                $settled[$r->bill_id] = ($settled[$r->bill_id] ?? 0.0) + (float) $r->total_paid;
            }
        }

        if (Schema::hasTable('accounts_vendor_credit_bills')) {
            $vcRows = AccountsVendorCreditBill::query()
                ->whereIn('bill_id', $billIds)
                ->whereDate('applied_date', '<=', $asOfStr)
                ->selectRaw('bill_id, SUM(amount_applied) as total_credited')
                ->groupBy('bill_id')
                ->get();

            foreach ($vcRows as $r) {
                $settled[$r->bill_id] = ($settled[$r->bill_id] ?? 0.0) + (float) $r->total_credited;
            }
        }

        return $settled;
    }

    /* =====================================================================
     * Generic Helpers
     * ===================================================================== */

    private function applyDateWindow(Builder $query, string $column, ?Carbon $startDate, ?Carbon $endDate): void
    {
        if ($startDate) {
            $query->whereDate($column, '>=', $startDate->toDateString());
        }
        if ($endDate) {
            $query->whereDate($column, '<=', $endDate->toDateString());
        }
    }

    private function scopeCompany(Builder $query, ?int $companyId): Builder
    {
        if ($companyId !== null) {
            return $query->where(function (Builder $q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        return $query->whereNull('company_id');
    }

    private function loadExchangeRatesMap(?int $companyId): array
    {
        if (!Schema::hasTable('accounts_currency_adjustments')) {
            return [];
        }

        return $this->scopeCompany(AccountsCurrencyAdjustment::query(), $companyId)
            ->orderByDesc('adjustment_date')
            ->orderByDesc('id')
            ->get(['currency_code', 'exchange_rate'])
            ->unique(fn ($row) => strtoupper((string) $row->currency_code))
            ->mapWithKeys(fn ($row) => [
                strtoupper((string) $row->currency_code) => (float) $row->exchange_rate,
            ])
            ->all();
    }

    private function resolveExchangeRate(string $currency, array $exchangeRates, array &$missingRateCurrencies): float
    {
        $code = strtoupper(trim($currency));
        $baseCurrency = \App\Models\RegionalSetting::getDefaultCurrency();
        if ($code === '' || $code === $baseCurrency) {
            return 1.0;
        }

        $rate = $exchangeRates[$code] ?? null;
        if (is_numeric($rate) && (float) $rate > 0) {
            return (float) $rate;
        }

        $missingRateCurrencies[] = $code;

        return 1.0;
    }

    private function resolveVendorDisplayName(AccountsVendor $v): string
    {
        return trim((string) ($v->display_name ?: ($v->company_name ?: ($v->name ?: trim(($v->first_name ?? '') . ' ' . ($v->last_name ?? ''))))));
    }

    private function filterRequestedColumns(array $allColumns, mixed $requested): array
    {
        if (is_string($requested) && trim($requested) !== '') {
            $requested = array_map('trim', explode(',', $requested));
        }

        if (is_array($requested) && !empty($requested)) {
            $wanted = array_values(array_unique(array_filter(array_map('strval', $requested))));
            $filtered = array_values(array_filter($allColumns, fn (array $col) => in_array($col['key'], $wanted, true)));
            if (!empty($filtered)) {
                return $filtered;
            }
        }

        return array_values(array_filter($allColumns, fn (array $col) => ($col['default'] ?? true) === true));
    }

    private function buildGroupedSections(Collection $rows, string $groupField, array $sumKeys): array
    {
        return $rows->groupBy(fn (array $r) => $r[$groupField] ?: 'Unassigned')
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
        $key = strtolower(trim($rangeKey ?: 'this_month'));
        $now = Carbon::today();

        if ($key === 'all') {
            return ['all', null, null, 'All Time'];
        }

        if ($key === 'custom') {
            $from = $this->helper->parseDate($customFrom) ?? $now->copy()->startOfMonth();
            $to = $this->helper->parseDate($customTo) ?? $now->copy();
            if ($from->gt($to)) {
                [$from, $to] = [$to, $from];
            }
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
            'this_year'                        => [$fyStart, $fyEnd],
            'previous_year', 'last_year'       => [$fyStart->copy()->subYear(), $fyEnd->copy()->subYear()],
            default                            => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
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

    private function emptyPayload(
        ?int $companyId,
        string $key,
        string $name,
        string $category,
        string $dateRangeKey,
        ?Carbon $startDate,
        ?Carbon $endDate,
        string $displayPeriod,
        ?string $asOf = null
    ): array {
        return $this->formatPayload(
            companyId: $companyId,
            reportKey: $key,
            reportName: $name,
            category: $category,
            displayPeriod: $displayPeriod,
            columns: [],
            availableColumns: [],
            rows: [],
            summary: [],
            groups: [],
            chartData: ['labels' => [], 'datasets' => []],
            meta: [],
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            asOf: $asOf
        );
    }

    private function formatPayload(
        ?int $companyId,
        string $reportKey,
        string $reportName,
        string $category,
        string $displayPeriod,
        array $columns,
        array $availableColumns,
        array $rows,
        array $summary,
        array $groups,
        array $chartData,
        array $meta = [],
        ?string $dateRangeKey = null,
        ?Carbon $startDate = null,
        ?Carbon $endDate = null,
        ?string $asOf = null
    ): array {
        $companyName = 'All Companies';
        if ($companyId && Schema::hasTable('companies')) {
            $companyName = Company::find($companyId)?->name ?? $companyName;
        }

        return [
            'report' => [
                'key'            => $reportKey,
                'name'           => $reportName,
                'category'       => $category,
                'company_name'   => $companyName,
                'as_of'          => $asOf,
                'date_range'     => $dateRangeKey,
                'date_from'      => $startDate?->toDateString(),
                'date_to'        => $endDate?->toDateString(),
                'display_period' => $displayPeriod,
                'base_currency'  => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
            ],
            'columns'           => $columns,
            'available_columns' => $availableColumns,
            'summary'           => $summary,
            'groups'            => $groups,
            'chart_data'        => $chartData,
            'rows'              => $rows,
            'meta'              => $meta,
        ];
    }
}

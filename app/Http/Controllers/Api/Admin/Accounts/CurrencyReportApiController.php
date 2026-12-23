<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBill;
use App\Models\AccountsBillPayment;
use App\Models\AccountsCurrencyAdjustment;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoicePayment;
use App\Models\AccountsManualJournal;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsVendor;
use App\Models\PaymentReceipt;
use App\Models\RegionalSetting;
use App\Services\CurrencyConversionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CurrencyReportApiController extends ApiController
{
    private const BASE_CURRENCY = 'INR';

    private const DEFAULT_CURRENCIES = [
        ['code' => 'AED', 'label' => 'AED - UAE Dirham',    'default_rate' => 25.870544],
        ['code' => 'USD', 'label' => 'USD - US Dollar',     'default_rate' => 84.500000],
        ['code' => 'EUR', 'label' => 'EUR - Euro',          'default_rate' => 91.200000],
        ['code' => 'GBP', 'label' => 'GBP - British Pound', 'default_rate' => 107.400000],
        ['code' => 'SAR', 'label' => 'SAR - Saudi Riyal',   'default_rate' => 22.500000],
        ['code' => 'QAR', 'label' => 'QAR - Qatari Riyal',  'default_rate' => 23.200000],
        ['code' => 'SGD', 'label' => 'SGD - Singapore Dollar', 'default_rate' => 63.000000],
        ['code' => 'CAD', 'label' => 'CAD - Canadian Dollar',  'default_rate' => 61.500000],
        ['code' => 'AUD', 'label' => 'AUD - Australian Dollar', 'default_rate' => 55.200000],
    ];

    private const DATE_RANGES = [
        ['key' => 'today',          'label' => 'Today'],
        ['key' => 'this_week',      'label' => 'This Week'],
        ['key' => 'this_month',     'label' => 'This Month'],
        ['key' => 'previous_month', 'label' => 'Previous Month'],
        ['key' => 'this_quarter',   'label' => 'This Quarter'],
        ['key' => 'this_year',      'label' => 'This Year'],
        ['key' => 'previous_year',  'label' => 'Previous Year'],
        ['key' => 'all',            'label' => 'All Time'],
        ['key' => 'custom',         'label' => 'Custom'],
    ];

    /**
     * Dropdown filter options for Currency reports.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $baseCurrency = RegionalSetting::getDefaultCurrency($companyId);
        $adjustments = $this->loadCurrencyAdjustments($companyId);

        $latestByCode = $adjustments->sortByDesc('id')->sortByDesc('adjustment_date')->unique('currency_code')->keyBy('currency_code');
        $currencies = array_map(function (array $c) use ($latestByCode, $baseCurrency) {
            $last = $latestByCode->get($c['code']);
            return [
                'code'          => $c['code'],
                'label'         => $c['label'],
                'exchange_rate' => $last ? (float) $last->exchange_rate : (float) (app(CurrencyConversionService::class)->getExchangeRate($c['code'], $baseCurrency)['rate'] ?? $c['default_rate']),
            ];
        }, self::DEFAULT_CURRENCIES);

        return $this->success([
            'base_currency'     => $baseCurrency,
            'date_ranges'       => self::DATE_RANGES,
            'currencies'        => $currencies,
            'transaction_types' => ['all', 'Customer Payment', 'Vendor Payment', 'Manual Journal'],
        ]);
    }

    /* =====================================================================
     * 1. Realized Gain or Loss (r72)
     * ===================================================================== */

    public function realizedGainOrLoss(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'       => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'        => 'nullable|date',
            'date_to'          => 'nullable|date|after_or_equal:date_from',
            'currency_code'    => 'nullable|string|max:10',
            'transaction_type' => 'nullable|string|max:80',
            'search'           => 'nullable|string|max:150',
            'sort_by'          => 'nullable|in:date,transaction_number,party_name,currency_code,foreign_amount,gain_loss',
            'sort_dir'         => 'nullable|in:asc,desc',
            'compare_with'     => 'nullable|in:none,previous_period,previous_year',
            'compare_periods'  => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectRealizedRows($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $netGainLoss = round((float) $rows->sum('gain_loss'), 2);
        $totalGain = round((float) $rows->filter(fn ($r) => $r['gain_loss'] > 0)->sum('gain_loss'), 2);
        $totalLoss = round(abs((float) $rows->filter(fn ($r) => $r['gain_loss'] < 0)->sum('gain_loss')), 2);

        $byCurrency = $rows->groupBy('currency_code')->map(fn ($group, $code) => [
            'currency_code' => $code,
            'count'         => $group->count(),
            'gain_loss'     => round((float) $group->sum('gain_loss'), 2),
        ])->values();

        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $netGainLoss,
            function (string $from, string $to) use ($request) {
                $r = $this->collectRealizedRows($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('gain_loss'), 2),
                ];
            }
        );

        $baseCurrency = RegionalSetting::getDefaultCurrency(auth('api')->user()?->company_id);

        return $this->success([
            'report' => [
                'id'              => 'r72',
                'name'            => 'Realized Gain or Loss',
                'category'        => 'Currency',
                'base_currency'   => $baseCurrency,
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_transactions' => $rows->count(),
                'total_gain'         => $totalGain,
                'total_loss'         => $totalLoss,
                'net_gain_loss'      => $netGainLoss,
            ],
            'by_currency' => $byCurrency,
            'comparison'  => $comparison,
            'rows'        => $rows,
        ]);
    }

    public function exportRealizedGainOrLoss(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectRealizedRows($request, $dateFrom, $dateTo)
            ->sortByDesc('date')
            ->values();

        $baseCurrency = RegionalSetting::getDefaultCurrency(auth('api')->user()?->company_id);
        $columnDefs = [
            'date'                 => ['Date', fn ($r) => $r['date']],
            'transaction_type'     => ['Transaction Type', fn ($r) => $r['transaction_type']],
            'transaction_number'   => ['Transaction #', fn ($r) => $r['transaction_number']],
            'party_name'           => ['Customer / Vendor', fn ($r) => $r['party_name']],
            'currency_code'        => ['Currency', fn ($r) => $r['currency_code']],
            'foreign_amount'       => ['Foreign Amount', fn ($r) => number_format((float) $r['foreign_amount'], 2, '.', '')],
            'original_rate'        => ['Original Rate', fn ($r) => number_format((float) $r['original_rate'], 6, '.', '')],
            'settlement_rate'      => ['Settlement Rate', fn ($r) => number_format((float) $r['settlement_rate'], 6, '.', '')],
            'original_base_amount' => ['Original (' . $baseCurrency . ')', fn ($r) => number_format((float) $r['original_base_amount'], 2, '.', '')],
            'settled_base_amount'  => ['Settled (' . $baseCurrency . ')', fn ($r) => number_format((float) $r['settled_base_amount'], 2, '.', '')],
            'gain_loss'            => ['Gain / Loss (' . $baseCurrency . ')', fn ($r) => number_format((float) $r['gain_loss'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'realized_gain_or_loss_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectRealizedRows(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $baseCurrency = RegionalSetting::getDefaultCurrency($companyId);
        $adjustments = $this->loadCurrencyAdjustments($companyId);
        $currencyFilter = strtoupper(trim((string) $request->input('currency_code', 'ALL')));
        $typeFilter = strtolower(trim((string) $request->input('transaction_type', 'all')));
        $search = strtolower(trim((string) $request->input('search', '')));

        $rows = collect();

        // 1. Settled Foreign Invoices via Invoice Payments (accounts_invoice_payments)
        if ($typeFilter === 'all' || $typeFilter === 'customer payment') {
            $invPayQuery = AccountsInvoicePayment::query()
                ->join('accounts_invoices as inv', 'inv.id', '=', 'accounts_invoice_payments.invoice_id')
                ->whereNull('inv.deleted_at')
                ->whereRaw('UPPER(COALESCE(inv.currency, ?)) != ?', [$baseCurrency, $baseCurrency]);

            if ($companyId) {
                $invPayQuery->where(fn ($q) => $q->where('accounts_invoice_payments.company_id', $companyId)->orWhereNull('accounts_invoice_payments.company_id'));
            }
            if ($dateFrom) {
                $invPayQuery->whereDate('accounts_invoice_payments.payment_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $invPayQuery->whereDate('accounts_invoice_payments.payment_date', '<=', $dateTo);
            }

            foreach ($invPayQuery->select([
                'accounts_invoice_payments.id',
                'accounts_invoice_payments.payment_number',
                'accounts_invoice_payments.payment_date',
                'accounts_invoice_payments.amount',
                'inv.customer_name',
                'inv.invoice_number',
                'inv.invoice_date',
                'inv.currency',
            ])->get() as $p) {
                $curr = strtoupper((string) $p->currency);
                $payDate = is_string($p->payment_date) ? substr($p->payment_date, 0, 10) : $p->payment_date?->toDateString();
                $invDate = is_string($p->invoice_date) ? substr($p->invoice_date, 0, 10) : $p->invoice_date?->toDateString();
                $origRate = $this->resolveRateOnDate($adjustments, $curr, $invDate);
                $settleRate = $this->resolveRateOnDate($adjustments, $curr, $payDate);
                $amt = (float) $p->amount;
                $origBase = round($amt * $origRate, 2);
                $settleBase = round($amt * $settleRate, 2);
                $gainLoss = round($settleBase - $origBase, 2);

                $rows->push([
                    'id'                   => 'inv_pay_' . $p->id,
                    'date'                 => $payDate,
                    'transaction_type'     => 'Customer Payment',
                    'transaction_number'   => $p->payment_number . ($p->invoice_number ? " ({$p->invoice_number})" : ''),
                    'party_name'           => $p->customer_name ?? '—',
                    'currency_code'        => $curr,
                    'foreign_amount'       => round($amt, 2),
                    'original_rate'        => round($origRate, 6),
                    'settlement_rate'      => round($settleRate, 6),
                    'original_base_amount' => $origBase,
                    'settled_base_amount'  => $settleBase,
                    'gain_loss'            => $gainLoss,
                    'status'               => $gainLoss > 0 ? 'Gain' : ($gainLoss < 0 ? 'Loss' : 'No Change'),
                ]);
            }

            // 2. Settled Foreign Invoices via Payment Receipts (payment_receipts + payment_receipt_invoices)
            $prQuery = PaymentReceipt::query()
                ->with('invoices')
                ->whereRaw('UPPER(COALESCE(currency, ?)) != ?', [$baseCurrency, $baseCurrency])
                ->whereNotIn('status', ['draft', 'void']);

            if ($companyId) {
                $prQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
            }
            if ($dateFrom) {
                $prQuery->whereDate('payment_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $prQuery->whereDate('payment_date', '<=', $dateTo);
            }

            foreach ($prQuery->get() as $pr) {
                $curr = strtoupper((string) $pr->currency);
                $payDate = $pr->payment_date?->toDateString();
                $settleRate = $this->resolveRateOnDate($adjustments, $curr, $payDate);

                foreach ($pr->invoices as $alloc) {
                    $invDate = is_string($alloc->invoice_date)
                        ? substr($alloc->invoice_date, 0, 10)
                        : ($alloc->invoice_date?->toDateString() ?: $payDate);
                    $origRate = $this->resolveRateOnDate($adjustments, $curr, $invDate);
                    $amt = (float) $alloc->applied_amount;
                    $origBase = round($amt * $origRate, 2);
                    $settleBase = round($amt * $settleRate, 2);
                    $gainLoss = round($settleBase - $origBase, 2);

                    $rows->push([
                        'id'                   => 'pr_alloc_' . $alloc->id,
                        'date'                 => $payDate,
                        'transaction_type'     => 'Customer Payment',
                        'transaction_number'   => $pr->payment_number . ($alloc->invoice_number ? " ({$alloc->invoice_number})" : ''),
                        'party_name'           => $pr->customer_name ?? '—',
                        'currency_code'        => $curr,
                        'foreign_amount'       => round($amt, 2),
                        'original_rate'        => round($origRate, 6),
                        'settlement_rate'      => round($settleRate, 6),
                        'original_base_amount' => $origBase,
                        'settled_base_amount'  => $settleBase,
                        'gain_loss'            => $gainLoss,
                        'status'               => $gainLoss > 0 ? 'Gain' : ($gainLoss < 0 ? 'Loss' : 'No Change'),
                    ]);
                }
            }
        }

        // 3. Settled Foreign Bills via Bill Payments & Payments Made
        if ($typeFilter === 'all' || $typeFilter === 'vendor payment') {
            $bpQuery = AccountsBillPayment::query()
                ->join('accounts_bills as b', 'b.id', '=', 'accounts_bill_payments.bill_id')
                ->whereNull('b.deleted_at')
                ->whereRaw('UPPER(COALESCE(b.currency, ?)) != ?', [$baseCurrency, $baseCurrency]);

            if ($companyId) {
                $bpQuery->where(fn ($q) => $q->where('accounts_bill_payments.company_id', $companyId)->orWhereNull('accounts_bill_payments.company_id'));
            }
            if ($dateFrom) {
                $bpQuery->whereDate('accounts_bill_payments.payment_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $bpQuery->whereDate('accounts_bill_payments.payment_date', '<=', $dateTo);
            }

            foreach ($bpQuery->select([
                'accounts_bill_payments.id',
                'accounts_bill_payments.payment_number',
                'accounts_bill_payments.payment_date',
                'accounts_bill_payments.amount',
                'b.vendor_name',
                'b.bill_number',
                'b.bill_date',
                'b.currency',
            ])->get() as $bp) {
                $curr = strtoupper((string) $bp->currency);
                $payDate = is_string($bp->payment_date) ? substr($bp->payment_date, 0, 10) : $bp->payment_date?->toDateString();
                $billDate = is_string($bp->bill_date) ? substr($bp->bill_date, 0, 10) : $bp->bill_date?->toDateString();
                $origRate = $this->resolveRateOnDate($adjustments, $curr, $billDate);
                $settleRate = $this->resolveRateOnDate($adjustments, $curr, $payDate);
                $amt = (float) $bp->amount;
                $origBase = round($amt * $origRate, 2);
                $settleBase = round($amt * $settleRate, 2);
                $gainLoss = round($origBase - $settleBase, 2);

                $rows->push([
                    'id'                   => 'bp_' . $bp->id,
                    'date'                 => $payDate,
                    'transaction_type'     => 'Vendor Payment',
                    'transaction_number'   => $bp->payment_number . ($bp->bill_number ? " ({$bp->bill_number})" : ''),
                    'party_name'           => $bp->vendor_name ?? '—',
                    'currency_code'        => $curr,
                    'foreign_amount'       => round($amt, 2),
                    'original_rate'        => round($origRate, 6),
                    'settlement_rate'      => round($settleRate, 6),
                    'original_base_amount' => $origBase,
                    'settled_base_amount'  => $settleBase,
                    'gain_loss'            => $gainLoss,
                    'status'               => $gainLoss > 0 ? 'Gain' : ($gainLoss < 0 ? 'Loss' : 'No Change'),
                ]);
            }

            $pmQuery = AccountsPaymentMade::query()
                ->with('bills.bill')
                ->whereRaw('UPPER(COALESCE(currency, ?)) != ?', [$baseCurrency, $baseCurrency])
                ->whereNotIn('status', ['draft', 'void']);

            if ($companyId) {
                $pmQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
            }
            if ($dateFrom) {
                $pmQuery->whereDate('payment_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $pmQuery->whereDate('payment_date', '<=', $dateTo);
            }

            foreach ($pmQuery->get() as $pm) {
                $curr = strtoupper((string) $pm->currency);
                $payDate = $pm->payment_date?->toDateString();
                $settleRate = $this->resolveRateOnDate($adjustments, $curr, $payDate);

                foreach ($pm->bills as $alloc) {
                    $billDate = $alloc->bill?->bill_date?->toDateString()
                        ?: (is_string($alloc->bill_date) ? substr($alloc->bill_date, 0, 10) : $payDate);
                    $origRate = $this->resolveRateOnDate($adjustments, $curr, $billDate);
                    $amt = (float) $alloc->applied_amount;
                    $origBase = round($amt * $origRate, 2);
                    $settleBase = round($amt * $settleRate, 2);
                    $gainLoss = round($origBase - $settleBase, 2);

                    $rows->push([
                        'id'                   => 'pm_alloc_' . $alloc->id,
                        'date'                 => $payDate,
                        'transaction_type'     => 'Vendor Payment',
                        'transaction_number'   => $pm->payment_number . ($alloc->bill_number ? " ({$alloc->bill_number})" : ''),
                        'party_name'           => $pm->vendor_name ?? '—',
                        'currency_code'        => $curr,
                        'foreign_amount'       => round($amt, 2),
                        'original_rate'        => round($origRate, 6),
                        'settlement_rate'      => round($settleRate, 6),
                        'original_base_amount' => $origBase,
                        'settled_base_amount'  => $settleBase,
                        'gain_loss'            => $gainLoss,
                        'status'               => $gainLoss > 0 ? 'Gain' : ($gainLoss < 0 ? 'Loss' : 'No Change'),
                    ]);
                }
            }
        }

        // 4. Published Manual Journals explicitly posted to Exchange Gain/Loss accounts
        if ($typeFilter === 'all' || $typeFilter === 'manual journal') {
            $mjQuery = AccountsManualJournal::query()
                ->with('lines')
                ->whereRaw('LOWER(status) = ?', ['published']);
            if ($companyId) {
                $mjQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
            }
            if ($dateFrom) {
                $mjQuery->whereDate('journal_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $mjQuery->whereDate('journal_date', '<=', $dateTo);
            }

            foreach ($mjQuery->get() as $mj) {
                foreach ($mj->lines as $line) {
                    $accLower = strtolower((string) $line->account_name);
                    if (!str_contains($accLower, 'exchange gain') && !str_contains($accLower, 'exchange loss')) {
                        continue;
                    }
                    $debit = (float) ($line->base_debit > 0 ? $line->base_debit : $line->debit);
                    $credit = (float) ($line->base_credit > 0 ? $line->base_credit : $line->credit);
                    $gainLoss = round($credit - $debit, 2);
                    $curr = strtoupper((string) ($mj->currency_code ?: $baseCurrency));

                    $rows->push([
                        'id'                   => 'mj_' . $line->id,
                        'date'                 => $mj->journal_date?->toDateString(),
                        'transaction_type'     => 'Manual Journal',
                        'transaction_number'   => $mj->journal_number,
                        'party_name'           => $line->contact_name ?: ($line->description ?: ($mj->notes ?? 'Exchange Adjustment')),
                        'currency_code'        => $curr,
                        'foreign_amount'       => round(abs($gainLoss) / max(0.000001, (float) ($mj->exchange_rate ?: 1)), 2),
                        'original_rate'        => round((float) ($mj->exchange_rate ?: 1), 6),
                        'settlement_rate'      => round((float) ($mj->exchange_rate ?: 1), 6),
                        'original_base_amount' => 0.0,
                        'settled_base_amount'  => $gainLoss,
                        'gain_loss'            => $gainLoss,
                        'status'               => $gainLoss > 0 ? 'Gain' : ($gainLoss < 0 ? 'Loss' : 'No Change'),
                    ]);
                }
            }
        }

        return $rows->filter(function (array $row) use ($currencyFilter, $search) {
            if ($currencyFilter !== '' && $currencyFilter !== 'ALL' && $row['currency_code'] !== $currencyFilter) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', [
                    $row['transaction_number'] ?? '',
                    $row['party_name'] ?? '',
                    $row['currency_code'] ?? '',
                    $row['transaction_type'] ?? '',
                ]));
                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }
            return true;
        })->values();
    }

    /* =====================================================================
     * 2. Unrealized Gain or Loss (r73)
     * ===================================================================== */

    public function unrealizedGainOrLoss(Request $request): JsonResponse
    {
        $request->validate([
            'as_of_date'      => 'nullable|date',
            'currency_code'   => 'nullable|string|max:10',
            'exchange_rates'  => 'nullable|array',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:date,transaction_number,party_name,currency_code,foreign_balance,unrealized_gain_loss',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $asOf = $request->filled('as_of_date')
            ? Carbon::parse($request->input('as_of_date'))->toDateString()
            : Carbon::now()->toDateString();

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        $data = $this->buildUnrealizedData($request, $asOf);

        $rows = $data['rows'];
        $sortBy = $request->input('sort_by', 'date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $netUnrealized = round((float) $rows->sum('unrealized_gain_loss'), 2);
        $comparison = $this->buildAsOfComparison(
            $compareWith,
            $comparePeriods,
            $asOf,
            $netUnrealized,
            $rows->count(),
            function (string $compareAsOf) use ($request) {
                $d = $this->buildUnrealizedData($request, $compareAsOf);
                return [
                    'count'  => $d['rows']->count(),
                    'amount' => round((float) $d['rows']->sum('unrealized_gain_loss'), 2),
                ];
            }
        );

        $baseCurrency = RegionalSetting::getDefaultCurrency(auth('api')->user()?->company_id);

        return $this->success([
            'report' => [
                'id'              => 'r73',
                'name'            => 'Unrealized Gain or Loss',
                'category'        => 'Currency',
                'base_currency'   => $baseCurrency,
                'as_of_date'      => $asOf,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_open_items'       => $rows->count(),
                'total_unrealized_gain'  => round((float) $rows->filter(fn ($r) => $r['unrealized_gain_loss'] > 0)->sum('unrealized_gain_loss'), 2),
                'total_unrealized_loss'  => round(abs((float) $rows->filter(fn ($r) => $r['unrealized_gain_loss'] < 0)->sum('unrealized_gain_loss')), 2),
                'net_unrealized_gain_loss' => $netUnrealized,
                'recorded_adjustments_net' => $data['recorded_adjustments_net'],
            ],
            'by_currency'          => $data['by_currency'],
            'recorded_adjustments' => $data['recorded_adjustments'],
            'comparison'           => $comparison,
            'rows'                 => $rows,
        ]);
    }

    public function exportUnrealizedGainOrLoss(Request $request): StreamedResponse
    {
        $asOf = $request->filled('as_of_date')
            ? Carbon::parse($request->input('as_of_date'))->toDateString()
            : Carbon::now()->toDateString();

        $data = $this->buildUnrealizedData($request, $asOf);
        $rows = $data['rows']->sortByDesc('date')->values();

        $baseCurrency = RegionalSetting::getDefaultCurrency(auth('api')->user()?->company_id);
        $columnDefs = [
            'date'                 => ['Date', fn ($r) => $r['date']],
            'account_type'         => ['Account Type', fn ($r) => $r['account_type']],
            'transaction_number'   => ['Transaction #', fn ($r) => $r['transaction_number']],
            'party_name'           => ['Customer / Vendor', fn ($r) => $r['party_name']],
            'currency_code'        => ['Currency', fn ($r) => $r['currency_code']],
            'foreign_balance'      => ['Open Foreign Balance', fn ($r) => number_format((float) $r['foreign_balance'], 2, '.', '')],
            'original_rate'        => ['Original Rate', fn ($r) => number_format((float) $r['original_rate'], 6, '.', '')],
            'revaluation_rate'     => ['Revaluation Rate', fn ($r) => number_format((float) $r['revaluation_rate'], 6, '.', '')],
            'original_base_amount' => ['Original (' . $baseCurrency . ')', fn ($r) => number_format((float) $r['original_base_amount'], 2, '.', '')],
            'revalued_base_amount' => ['Revalued (' . $baseCurrency . ')', fn ($r) => number_format((float) $r['revalued_base_amount'], 2, '.', '')],
            'unrealized_gain_loss' => ['Unrealized Gain / Loss (' . $baseCurrency . ')', fn ($r) => number_format((float) $r['unrealized_gain_loss'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'unrealized_gain_or_loss_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function buildUnrealizedData(Request $request, string $asOf): array
    {
        $companyId = auth('api')->user()?->company_id;
        $baseCurrency = RegionalSetting::getDefaultCurrency($companyId);
        $adjustments = $this->loadCurrencyAdjustments($companyId);
        $currencyFilter = strtoupper(trim((string) $request->input('currency_code', 'ALL')));
        $overrideRates = $request->input('exchange_rates', []);
        $search = strtolower(trim((string) $request->input('search', '')));

        $rows = collect();

        $revalRateFor = function (string $curr) use ($adjustments, $asOf, $overrideRates): float {
            if (is_array($overrideRates) && isset($overrideRates[$curr]) && (float) $overrideRates[$curr] > 0) {
                return (float) $overrideRates[$curr];
            }
            return $this->resolveRateOnDate($adjustments, $curr, $asOf);
        };

        // 1. Open Foreign-Currency Invoices (Accounts Receivable)
        $invQuery = AccountsInvoice::query()
            ->where('balance_due', '>', 0)
            ->whereNotIn('status', ['void', 'draft'])
            ->whereDate('invoice_date', '<=', $asOf)
            ->whereRaw('UPPER(COALESCE(currency, ?)) != ?', [self::BASE_CURRENCY, self::BASE_CURRENCY]);

        if ($companyId) {
            $invQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }

        foreach ($invQuery->get() as $inv) {
            $curr = strtoupper((string) $inv->currency);
            $invDate = $inv->invoice_date?->toDateString();
            $origRate = $this->resolveRateOnDate($adjustments, $curr, $invDate);
            $revalRate = $revalRateFor($curr);
            $bal = (float) $inv->balance_due;
            $origBase = round($bal * $origRate, 2);
            $revalBase = round($bal * $revalRate, 2);
            $unrealized = round($revalBase - $origBase, 2);

            $rows->push([
                'id'                   => 'open_inv_' . $inv->id,
                'date'                 => $invDate,
                'account_type'         => 'Accounts Receivable',
                'transaction_number'   => $inv->invoice_number,
                'party_name'           => $inv->customer_name ?? '—',
                'currency_code'        => $curr,
                'foreign_balance'      => round($bal, 2),
                'original_rate'        => round($origRate, 6),
                'revaluation_rate'     => round($revalRate, 6),
                'original_base_amount' => $origBase,
                'revalued_base_amount' => $revalBase,
                'unrealized_gain_loss' => $unrealized,
                'status'               => $unrealized > 0 ? 'Gain' : ($unrealized < 0 ? 'Loss' : 'No Change'),
            ]);
        }

        // 2. Active Foreign-Currency Customer Opening Balances
        $custQuery = AccountsCustomer::query()
            ->where('status', 'active')
            ->where('opening_balance', '!=', 0)
            ->whereRaw('UPPER(COALESCE(base_currency, ?)) != ?', [$baseCurrency, $baseCurrency]);

        if ($companyId) {
            $custQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }

        foreach ($custQuery->get() as $cust) {
            $curr = strtoupper((string) $cust->base_currency);
            $origRate = $this->defaultRateFor($curr);
            $revalRate = $revalRateFor($curr);
            $bal = (float) $cust->opening_balance;
            $origBase = round($bal * $origRate, 2);
            $revalBase = round($bal * $revalRate, 2);
            $unrealized = round($revalBase - $origBase, 2);
            $name = $cust->display_name ?: ($cust->company_name ?: trim(($cust->first_name ?? '') . ' ' . ($cust->last_name ?? '')));

            $rows->push([
                'id'                   => 'cust_ob_' . $cust->id,
                'date'                 => $asOf,
                'account_type'         => 'Accounts Receivable (Opening Balance)',
                'transaction_number'   => 'OB-CUST-' . $cust->id,
                'party_name'           => $name ?: ('Customer #' . $cust->id),
                'currency_code'        => $curr,
                'foreign_balance'      => round($bal, 2),
                'original_rate'        => round($origRate, 6),
                'revaluation_rate'     => round($revalRate, 6),
                'original_base_amount' => $origBase,
                'revalued_base_amount' => $revalBase,
                'unrealized_gain_loss' => $unrealized,
                'status'               => $unrealized > 0 ? 'Gain' : ($unrealized < 0 ? 'Loss' : 'No Change'),
            ]);
        }

        // 3. Open Foreign-Currency Bills (Accounts Payable)
        $billQuery = AccountsBill::query()
            ->where('balance_due', '>', 0)
            ->whereNotIn('status', ['void', 'draft', 'Void', 'Draft'])
            ->whereDate('bill_date', '<=', $asOf)
            ->whereRaw('UPPER(COALESCE(currency, ?)) != ?', [self::BASE_CURRENCY, self::BASE_CURRENCY]);

        if ($companyId) {
            $billQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }

        foreach ($billQuery->get() as $bill) {
            $curr = strtoupper((string) $bill->currency);
            $billDate = $bill->bill_date?->toDateString();
            $origRate = $this->resolveRateOnDate($adjustments, $curr, $billDate);
            $revalRate = $revalRateFor($curr);
            $bal = (float) $bill->balance_due;
            $origBase = round($bal * $origRate, 2);
            $revalBase = round($bal * $revalRate, 2);
            $unrealized = round($origBase - $revalBase, 2);

            $rows->push([
                'id'                   => 'open_bill_' . $bill->id,
                'date'                 => $billDate,
                'account_type'         => 'Accounts Payable',
                'transaction_number'   => $bill->bill_number,
                'party_name'           => $bill->vendor_name ?? '—',
                'currency_code'        => $curr,
                'foreign_balance'      => round($bal, 2),
                'original_rate'        => round($origRate, 6),
                'revaluation_rate'     => round($revalRate, 6),
                'original_base_amount' => $origBase,
                'revalued_base_amount' => $revalBase,
                'unrealized_gain_loss' => $unrealized,
                'status'               => $unrealized > 0 ? 'Gain' : ($unrealized < 0 ? 'Loss' : 'No Change'),
            ]);
        }

        // 4. Active Foreign-Currency Vendor Opening Balances
        $vendQuery = AccountsVendor::query()
            ->where('status', 'active')
            ->where('opening_balance', '!=', 0)
            ->whereRaw('UPPER(COALESCE(currency, ?)) != ?', [self::BASE_CURRENCY, self::BASE_CURRENCY]);

        if ($companyId) {
            $vendQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }

        foreach ($vendQuery->get() as $vend) {
            $curr = strtoupper((string) $vend->currency);
            $origRate = $this->defaultRateFor($curr);
            $revalRate = $revalRateFor($curr);
            $bal = (float) $vend->opening_balance;
            $origBase = round($bal * $origRate, 2);
            $revalBase = round($bal * $revalRate, 2);
            $unrealized = round($origBase - $revalBase, 2);
            $name = $vend->display_name ?: ($vend->company_name ?: ($vend->name ?: 'Vendor #' . $vend->id));

            $rows->push([
                'id'                   => 'vend_ob_' . $vend->id,
                'date'                 => $asOf,
                'account_type'         => 'Accounts Payable (Opening Balance)',
                'transaction_number'   => 'OB-VEND-' . $vend->id,
                'party_name'           => $name,
                'currency_code'        => $curr,
                'foreign_balance'      => round($bal, 2),
                'original_rate'        => round($origRate, 6),
                'revaluation_rate'     => round($revalRate, 6),
                'original_base_amount' => $origBase,
                'revalued_base_amount' => $revalBase,
                'unrealized_gain_loss' => $unrealized,
                'status'               => $unrealized > 0 ? 'Gain' : ($unrealized < 0 ? 'Loss' : 'No Change'),
            ]);
        }

        $filtered = $rows->filter(function (array $row) use ($currencyFilter, $search) {
            if ($currencyFilter !== '' && $currencyFilter !== 'ALL' && $row['currency_code'] !== $currencyFilter) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', [
                    $row['transaction_number'] ?? '',
                    $row['party_name'] ?? '',
                    $row['currency_code'] ?? '',
                    $row['account_type'] ?? '',
                ]));
                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }
            return true;
        })->values();

        $byCurrency = $filtered->groupBy('currency_code')->map(fn ($group, $code) => [
            'currency_code'        => $code,
            'count'                => $group->count(),
            'foreign_balance'      => round((float) $group->sum('foreign_balance'), 2),
            'unrealized_gain_loss' => round((float) $group->sum('unrealized_gain_loss'), 2),
        ])->values();

        $recorded = $adjustments
            ->filter(fn (AccountsCurrencyAdjustment $adj) => $adj->adjustment_date && $adj->adjustment_date->toDateString() <= $asOf)
            ->when($currencyFilter !== '' && $currencyFilter !== 'ALL', fn ($c) => $c->where('currency_code', $currencyFilter))
            ->values();

        return [
            'rows'                     => $filtered,
            'by_currency'              => $byCurrency,
            'recorded_adjustments_net' => round((float) $recorded->sum('gain_loss'), 2),
            'recorded_adjustments'     => $recorded->map(fn (AccountsCurrencyAdjustment $a) => [
                'id'              => $a->id,
                'adjustment_date' => $a->adjustment_date?->toDateString(),
                'currency_code'   => $a->currency_code,
                'currency_name'   => $a->currency_name,
                'exchange_rate'   => (float) $a->exchange_rate,
                'gain_loss'       => (float) $a->gain_loss,
                'notes'           => $a->notes ?? '',
            ])->values(),
        ];
    }

    /* =====================================================================
     * Shared FX Rate, Date Window, Comparison & CSV Helpers
     * ===================================================================== */

    private function loadCurrencyAdjustments(?int $companyId)
    {
        return AccountsCurrencyAdjustment::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->orderBy('adjustment_date')
            ->orderBy('id')
            ->get();
    }

    private function resolveRateOnDate($adjustments, string $currencyCode, ?string $date): float
    {
        $baseCurrency = RegionalSetting::getDefaultCurrency();
        $code = strtoupper(trim($currencyCode));
        if ($code === $baseCurrency || $code === '') {
            return 1.0;
        }

        $match = $adjustments
            ->where('currency_code', $code)
            ->filter(fn (AccountsCurrencyAdjustment $a) => !$date || ($a->adjustment_date && $a->adjustment_date->toDateString() <= $date))
            ->last();

        if ($match) {
            return (float) $match->exchange_rate;
        }

        return $this->defaultRateFor($code);
    }

    private function defaultRateFor(string $currencyCode): float
    {
        $baseCurrency = RegionalSetting::getDefaultCurrency();
        $code = strtoupper(trim($currencyCode));
        if ($code === $baseCurrency || $code === '') {
            return 1.0;
        }

        return (float) (app(CurrencyConversionService::class)->getExchangeRate($code, $baseCurrency)['rate'] ?? 1.0);
    }

    private function resolveDateWindow(Request $request, string $defaultRange = 'this_month'): array
    {
        $range = $request->input('date_range', $defaultRange);
        $now = Carbon::now();

        return match ($range) {
            'today'          => [$now->toDateString(), $now->toDateString()],
            'this_week'      => [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()],
            'this_month'     => [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()],
            'previous_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'this_quarter'   => [$now->copy()->startOfQuarter()->toDateString(), $now->copy()->endOfQuarter()->toDateString()],
            'this_year'      => [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString()],
            'previous_year'  => [$now->copy()->subYear()->startOfYear()->toDateString(), $now->copy()->subYear()->endOfYear()->toDateString()],
            'custom'         => [$request->input('date_from'), $request->input('date_to')],
            default          => [null, null],
        };
    }

    private function buildComparison(
        Request $request,
        string $compareWith,
        int $comparePeriods,
        ?string $dateFrom,
        ?string $dateTo,
        int $currentCount,
        float $currentAmount,
        callable $metricsResolver
    ): ?array {
        if ($compareWith === 'none') {
            return null;
        }

        $baseFrom = $dateFrom ? Carbon::parse($dateFrom)->startOfDay() : Carbon::now()->startOfMonth();
        $baseTo = $dateTo ? Carbon::parse($dateTo)->startOfDay() : Carbon::now()->endOfMonth();
        $range = $request->input('date_range', 'this_month');

        $periods = [];
        for ($i = 1; $i <= $comparePeriods; $i++) {
            if ($compareWith === 'previous_year') {
                $pFrom = $baseFrom->copy()->subYearsNoOverflow($i);
                $pTo = $baseTo->copy()->subYearsNoOverflow($i);
            } else {
                if (in_array($range, ['this_month', 'previous_month', 'all'], true)) {
                    $pFrom = $baseFrom->copy()->subMonthsNoOverflow($i)->startOfMonth();
                    $pTo = $pFrom->copy()->endOfMonth();
                } elseif ($range === 'this_quarter') {
                    $pFrom = $baseFrom->copy()->subMonthsNoOverflow($i * 3)->startOfMonth();
                    $pTo = $pFrom->copy()->addMonthsNoOverflow(2)->endOfMonth();
                } elseif (in_array($range, ['this_year', 'previous_year'], true)) {
                    $pFrom = $baseFrom->copy()->subYearsNoOverflow($i)->startOfYear();
                    $pTo = $pFrom->copy()->endOfYear();
                } else {
                    $spanDays = max(1, (int) $baseFrom->diffInDays($baseTo) + 1);
                    $pTo = $baseFrom->copy()->subDays(($i - 1) * $spanDays + 1);
                    $pFrom = $pTo->copy()->subDays($spanDays - 1);
                }
            }

            $metrics = $metricsResolver($pFrom->toDateString(), $pTo->toDateString());
            $prevAmount = round((float) ($metrics['amount'] ?? 0), 2);
            $prevCount = (int) ($metrics['count'] ?? 0);
            $variance = round($currentAmount - $prevAmount, 2);
            $variancePct = $prevAmount != 0.0
                ? round(($variance / abs($prevAmount)) * 100, 1)
                : ($currentAmount != 0.0 ? 100.0 : 0.0);

            $periods[] = [
                'index'           => $i,
                'label'           => $pFrom->toDateString() . ' to ' . $pTo->toDateString(),
                'date_from'       => $pFrom->toDateString(),
                'date_to'         => $pTo->toDateString(),
                'count'           => $prevCount,
                'amount'          => $prevAmount,
                'variance_amount' => $variance,
                'variance_pct'    => $variancePct,
            ];
        }

        return [
            'compare_with'    => $compareWith,
            'compare_periods' => $comparePeriods,
            'current'         => [
                'label'     => $baseFrom->toDateString() . ' to ' . $baseTo->toDateString(),
                'date_from' => $baseFrom->toDateString(),
                'date_to'   => $baseTo->toDateString(),
                'count'     => $currentCount,
                'amount'    => round($currentAmount, 2),
            ],
            'periods'         => $periods,
        ];
    }

    private function buildAsOfComparison(
        string $compareWith,
        int $comparePeriods,
        string $asOf,
        float $currentAmount,
        int $currentCount,
        callable $metricsResolver
    ): ?array {
        if ($compareWith === 'none') {
            return null;
        }

        $baseDate = Carbon::parse($asOf)->startOfDay();
        $periods = [];

        for ($i = 1; $i <= $comparePeriods; $i++) {
            $compareDate = $compareWith === 'previous_year'
                ? $baseDate->copy()->subYearsNoOverflow($i)
                : $baseDate->copy()->subMonthsNoOverflow($i);

            $metrics = $metricsResolver($compareDate->toDateString());
            $prevAmount = round((float) ($metrics['amount'] ?? 0), 2);
            $prevCount = (int) ($metrics['count'] ?? 0);
            $variance = round($currentAmount - $prevAmount, 2);
            $variancePct = $prevAmount != 0.0
                ? round(($variance / abs($prevAmount)) * 100, 1)
                : ($currentAmount != 0.0 ? 100.0 : 0.0);

            $periods[] = [
                'index'           => $i,
                'label'           => 'As of ' . $compareDate->toDateString(),
                'as_of_date'      => $compareDate->toDateString(),
                'count'           => $prevCount,
                'amount'          => $prevAmount,
                'variance_amount' => $variance,
                'variance_pct'    => $variancePct,
            ];
        }

        return [
            'compare_with'    => $compareWith,
            'compare_periods' => $comparePeriods,
            'current'         => [
                'label'      => 'As of ' . $baseDate->toDateString(),
                'as_of_date' => $baseDate->toDateString(),
                'count'      => $currentCount,
                'amount'     => round($currentAmount, 2),
            ],
            'periods'         => $periods,
        ];
    }

    private function streamCustomCsv(iterable $rows, array $columnDefs, ?string $columnsParam, string $fileName): StreamedResponse
    {
        $selectedKeys = array_keys($columnDefs);
        if ($columnsParam !== null && trim($columnsParam) !== '') {
            $requested = array_values(array_filter(
                array_map('trim', explode(',', $columnsParam)),
                fn (string $k) => array_key_exists($k, $columnDefs)
            ));
            if (!empty($requested)) {
                $selectedKeys = $requested;
            }
        }

        return response()->streamDownload(function () use ($rows, $columnDefs, $selectedKeys) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_map(fn (string $k) => $columnDefs[$k][0], $selectedKeys));

            foreach ($rows as $row) {
                fputcsv($out, array_map(fn (string $k) => $columnDefs[$k][1]($row), $selectedKeys));
            }

            fclose($out);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

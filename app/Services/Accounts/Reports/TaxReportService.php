<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsBill;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsManualJournalLine;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsVendor;
use App\Models\AccountsVendorCredit;
use App\Models\Company;
use App\Models\PaymentReceipt;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zoho Books India-aligned Taxes Reports Engine:
 * - TDS Summary (TDS Payable)
 * - TDS Receivable Summary
 * - TCS Payable Summary (Form No. 27EQ)
 */
class TaxReportService
{
    public const DATE_RANGES = SalesReportService::DATE_RANGES;

    public const TDS_GROUP_BY_OPTIONS = [
        ['value' => 'section', 'label' => 'TDS Section'],
        ['value' => 'vendor',  'label' => 'Vendor'],
    ];

    public const TDS_RECEIVABLE_GROUP_BY_OPTIONS = [
        ['value' => 'transaction', 'label' => 'Transaction'],
        ['value' => 'customer',    'label' => 'Customer'],
    ];

    public const REPORT_BASIS_OPTIONS = [
        ['value' => 'cash',    'label' => 'Cash'],
        ['value' => 'accrual', 'label' => 'Accrual'],
    ];

    private const EXCLUDED_STATUSES = ['draft', 'void', 'cancelled'];

    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Shared filter dropdown options for all Taxes reports.
     */
    public function formOptions(?int $companyId): array
    {
        $vendors = collect();
        if (Schema::hasTable('accounts_vendors')) {
            $vendors = $this->helper->scopeCompany(AccountsVendor::query(), $companyId)
                ->orderBy('display_name')
                ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name', 'name', 'gstin_pan'])
                ->map(fn (AccountsVendor $v) => [
                    'id'        => $v->id,
                    'name'      => $this->resolveVendorDisplayName($v),
                    'pan_gstin' => $v->gstin_pan ?: null,
                ])
                ->filter(fn (array $v) => $v['name'] !== '')
                ->values();
        }

        $customers = collect();
        if (Schema::hasTable('accounts_customers')) {
            $customers = $this->helper->scopeCompany(AccountsCustomer::query(), $companyId)
                ->orderBy('display_name')
                ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name', 'gstin_pan', 'pan'])
                ->map(fn (AccountsCustomer $c) => [
                    'id'        => $c->id,
                    'name'      => $this->resolveCustomerDisplayName($c),
                    'pan_gstin' => $c->gstin_pan ?: ($c->pan ?: null),
                ])
                ->filter(fn (array $c) => $c['name'] !== '')
                ->values();
        }

        $tdsSections = collect();
        if (Schema::hasTable('accounts_bills')) {
            $tdsSections = $tdsSections->merge(
                $this->helper->scopeCompany(AccountsBill::query(), $companyId)
                    ->whereRaw('LOWER(tax_type) = ?', ['tds'])
                    ->whereNotNull('tax_name')
                    ->distinct()
                    ->pluck('tax_name')
            );
        }
        if (Schema::hasTable('accounts_payments_made')) {
            $tdsSections = $tdsSections->merge(
                $this->helper->scopeCompany(AccountsPaymentMade::query(), $companyId)
                    ->whereNotNull('tds_tax_name')
                    ->where('tds_amount', '>', 0)
                    ->distinct()
                    ->pluck('tds_tax_name')
            );
        }

        return [
            'date_ranges'                     => self::DATE_RANGES,
            'tds_group_by_options'            => self::TDS_GROUP_BY_OPTIONS,
            'tds_receivable_group_by_options' => self::TDS_RECEIVABLE_GROUP_BY_OPTIONS,
            'report_basis_options'            => self::REPORT_BASIS_OPTIONS,
            'tds_sections'                    => $tdsSections->filter()->unique()->sort()->values()->all(),
            'vendors'                         => $vendors,
            'customers'                       => $customers,
            'currencies'                      => ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'],
            'base_currency'                   => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
        ];
    }

    /* =====================================================================
     * 1. TDS Summary (TDS Payable)
     * ===================================================================== */

    public function tdsSummary(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_quarter',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $groupBy = ($filters['group_by'] ?? 'section') === 'vendor' ? 'vendor' : 'section';
        $vendorFilter = !empty($filters['vendor_id']) ? (int) $filters['vendor_id'] : null;
        $sectionFilter = strtolower(trim((string) ($filters['tds_section'] ?? '')));
        $currencyFilter = $filters['currency'] ?? null;

        $groups = [];
        $currencies = [];

        $accumulate = function (
            ?int $vendorId,
            string $vendorName,
            string $panGstin,
            string $section,
            float $rate,
            float $totalAmt,
            float $subjectAmt,
            float $tdsAmt,
            int $countDelta = 1
        ) use (&$groups, $groupBy, $sectionFilter): void {
            $secName = trim($section) !== '' ? trim($section) : 'TDS (Unspecified)';
            if ($sectionFilter !== '' && strtolower($secName) !== $sectionFilter) {
                return;
            }

            $key = $groupBy === 'vendor'
                ? ($vendorId ? "v:{$vendorId}:" : 'vn:' . strtolower($vendorName) . ':') . strtolower($secName)
                : strtolower($secName) . ':' . number_format($rate, 2, '.', '');

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'vendor_id'             => $vendorId,
                    'vendor_name'           => $vendorName,
                    'pan_gstin'             => $panGstin !== '' ? $panGstin : '—',
                    'tds_section'           => $secName,
                    'transaction_count'     => 0,
                    'total_amount'          => 0.0,
                    'subject_to_tds_amount' => 0.0,
                    'tds_rate'              => round($rate, 2),
                    'tds_amount'            => 0.0,
                ];
            }

            $groups[$key]['transaction_count'] += $countDelta;
            $groups[$key]['total_amount'] += $totalAmt;
            $groups[$key]['subject_to_tds_amount'] += $subjectAmt;
            $groups[$key]['tds_amount'] += $tdsAmt;
        };

        // 1. Bills with tax_type = TDS
        if (Schema::hasTable('accounts_bills')) {
            $billQ = $this->helper->scopeCompany(AccountsBill::with('vendor'), $companyId)
                ->whereRaw('LOWER(tax_type) = ?', ['tds']);
            $this->excludeDrafts($billQ);
            $this->applyDateWindow($billQ, 'bill_date', $startDate, $endDate);
            if ($vendorFilter) {
                $billQ->where('vendor_id', $vendorFilter);
            }
            if ($currencyFilter) {
                $billQ->where('currency', $currencyFilter);
            }

            foreach ($billQ->get() as $bill) {
                $vName = $this->resolveBillVendorName($bill->vendor_id, $bill->vendor, $bill->vendor_name);
                $pan = (string) ($bill->vendor?->gstin_pan ?? '');
                $subject = (float) ($bill->subtotal ?: ((float) $bill->total + (float) ($bill->tax_total ?? 0))) - (float) ($bill->discount_amount ?? 0);
                $tdsAmt = (float) ($bill->tax_total ?? 0);
                $section = $bill->tax_name ?: ('TDS ' . number_format((float) ($bill->tax_rate ?? 0), 2) . '%');
                $accumulate($bill->vendor_id, $vName, $pan, $section, (float) ($bill->tax_rate ?? 0), (float) $bill->total, $subject, $tdsAmt);
                $currencies[$bill->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)] = true;
            }
        }

        // 2. Payments Made with tds_amount > 0
        if (Schema::hasTable('accounts_payments_made')) {
            $pmQ = $this->helper->scopeCompany(AccountsPaymentMade::with('vendor'), $companyId)
                ->where('tds_amount', '>', 0);
            $this->excludeDrafts($pmQ);
            $this->applyDateWindow($pmQ, 'payment_date', $startDate, $endDate);
            if ($vendorFilter) {
                $pmQ->where('vendor_id', $vendorFilter);
            }
            if ($currencyFilter) {
                $pmQ->where('currency', $currencyFilter);
            }

            foreach ($pmQ->get() as $pm) {
                $vName = $this->resolveBillVendorName($pm->vendor_id, $pm->vendor, $pm->vendor_name);
                $pan = (string) ($pm->vendor?->gstin_pan ?? '');
                $tdsAmt = (float) $pm->tds_amount;
                $amtPaid = (float) $pm->amount_paid;
                $section = $pm->tds_tax_name ?: ('TDS ' . number_format((float) ($pm->tds_rate ?? 0), 2) . '%');
                $accumulate($pm->vendor_id, $vName, $pan, $section, (float) ($pm->tds_rate ?? 0), $amtPaid, $amtPaid, $tdsAmt);
                $currencies[$pm->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)] = true;
            }
        }

        // 3. Vendor Credits with tax_type = TDS (subtracted)
        if (Schema::hasTable('accounts_vendor_credits')) {
            $vcQ = $this->helper->scopeCompany(AccountsVendorCredit::with('vendor'), $companyId)
                ->whereRaw('LOWER(tax_type) = ?', ['tds']);
            $this->excludeDrafts($vcQ);
            $this->applyDateWindow($vcQ, 'vendor_credit_date', $startDate, $endDate);
            if ($vendorFilter) {
                $vcQ->where('vendor_id', $vendorFilter);
            }
            if ($currencyFilter) {
                $vcQ->where('currency', $currencyFilter);
            }

            foreach ($vcQ->get() as $vc) {
                $vName = $this->resolveBillVendorName($vc->vendor_id, $vc->vendor, $vc->vendor_name);
                $pan = (string) ($vc->vendor?->gstin_pan ?? '');
                $subject = (float) ($vc->subtotal ?: ((float) $vc->total + (float) ($vc->tax_amount ?? 0))) - (float) ($vc->discount_amount ?? 0);
                $tdsAmt = (float) ($vc->tax_amount ?? 0);
                $section = $vc->tax_name ?: ('TDS ' . number_format((float) ($vc->tax_rate ?? 0), 2) . '%');
                $accumulate($vc->vendor_id, $vName, $pan, $section, (float) ($vc->tax_rate ?? 0), -(float) $vc->total, -$subject, -$tdsAmt);
                $currencies[$vc->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)] = true;
            }
        }

        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        $rows = collect($groups)
            ->map(function (array $r) use ($groupBy) {
                $r['total_amount'] = round($r['total_amount'], 2);
                $r['subject_to_tds_amount'] = round($r['subject_to_tds_amount'], 2);
                $r['tds_amount'] = round($r['tds_amount'], 2);
                if ($groupBy === 'section') {
                    unset($r['vendor_id'], $r['vendor_name'], $r['pan_gstin']);
                }
                return $r;
            })
            ->filter(function (array $r) use ($search) {
                if ($search === '') {
                    return true;
                }
                return str_contains(strtolower($r['tds_section']), $search)
                    || str_contains(strtolower((string) ($r['vendor_name'] ?? '')), $search)
                    || str_contains(strtolower((string) ($r['pan_gstin'] ?? '')), $search);
            })
            ->values();

        $columns = $groupBy === 'vendor'
            ? [
                ['key' => 'vendor_name',           'label' => 'VENDOR NAME',        'align' => 'left',  'format' => 'text'],
                ['key' => 'pan_gstin',             'label' => 'PAN / GSTIN',        'align' => 'left',  'format' => 'text'],
                ['key' => 'tds_section',           'label' => 'TDS SECTION',        'align' => 'left',  'format' => 'text'],
                ['key' => 'transaction_count',     'label' => 'TRANSACTIONS',       'align' => 'right', 'format' => 'number'],
                ['key' => 'total_amount',          'label' => 'TOTAL AMOUNT',       'align' => 'right', 'format' => 'currency'],
                ['key' => 'subject_to_tds_amount', 'label' => 'AMOUNT SUBJECT TO TDS', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'tds_rate',              'label' => 'TDS RATE (%)',       'align' => 'right', 'format' => 'percent'],
                ['key' => 'tds_amount',            'label' => 'TDS AMOUNT',         'align' => 'right', 'format' => 'currency'],
            ]
            : [
                ['key' => 'tds_section',           'label' => 'TDS SECTION',           'align' => 'left',  'format' => 'text'],
                ['key' => 'transaction_count',     'label' => 'TRANSACTIONS',          'align' => 'right', 'format' => 'number'],
                ['key' => 'total_amount',          'label' => 'TOTAL AMOUNT',          'align' => 'right', 'format' => 'currency'],
                ['key' => 'subject_to_tds_amount', 'label' => 'AMOUNT SUBJECT TO TDS', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'tds_rate',              'label' => 'TDS RATE (%)',          'align' => 'right', 'format' => 'percent'],
                ['key' => 'tds_amount',            'label' => 'TDS AMOUNT',            'align' => 'right', 'format' => 'currency'],
            ];

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'tds_amount', $filters['sort_dir'] ?? 'desc', [
            'tds_section', 'vendor_name', 'transaction_count', 'total_amount', 'subject_to_tds_amount', 'tds_rate', 'tds_amount',
        ]);

        $summary = [
            'row_count'                 => $rows->count(),
            'total_transactions'        => (int) $rows->sum('transaction_count'),
            'total_amount'              => round((float) $rows->sum('total_amount'), 2),
            'total_subject_to_tds'      => round((float) $rows->sum('subject_to_tds_amount'), 2),
            'total_tds_amount'          => round((float) $rows->sum('tds_amount'), 2),
        ];

        $totalsRow = [
            ($groupBy === 'vendor' ? 'vendor_name' : 'tds_section') => 'Total',
            'transaction_count'     => $summary['total_transactions'],
            'total_amount'          => $summary['total_amount'],
            'subject_to_tds_amount' => $summary['total_subject_to_tds'],
            'tds_amount'            => $summary['total_tds_amount'],
        ];

        $labelKey = $groupBy === 'vendor' ? 'vendor_name' : 'tds_section';
        $topChart = $rows->sortByDesc('tds_amount')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck($labelKey)->all(),
            'datasets' => [
                ['label' => 'TDS Amount', 'data' => $topChart->pluck('tds_amount')->all()],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'tds-summary',
            reportName: 'TDS Summary',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: $chartData,
            meta: [
                'group_by'             => $groupBy,
                'currencies_used'      => array_keys($currencies),
                'has_mixed_currencies' => count($currencies) > 1,
            ]
        );
    }

    /* =====================================================================
     * 2. TDS Receivable Summary
     * ===================================================================== */

    public function tdsReceivableSummary(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_quarter',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $groupBy = ($filters['group_by'] ?? 'transaction') === 'customer' ? 'customer' : 'transaction';
        $customerFilter = !empty($filters['customer_id']) ? (int) $filters['customer_id'] : null;
        $currencyFilter = $filters['currency'] ?? null;

        $entries = collect();
        $currencies = [];

        // 1. Payment Receipts with TDS deducted
        if (Schema::hasTable('payment_receipts')) {
            $prQ = $this->helper->scopeCompany(PaymentReceipt::with('customer'), $companyId)
                ->where(function (Builder $q) {
                    $q->where('is_tds_deducted', true)
                        ->orWhere('tds_amount', '>', 0);
                });
            $this->excludeDrafts($prQ);
            $this->applyDateWindow($prQ, 'payment_date', $startDate, $endDate);
            if ($customerFilter) {
                $prQ->where('customer_id', $customerFilter);
            }
            if ($currencyFilter) {
                $prQ->where('currency', $currencyFilter);
            }

            foreach ($prQ->get() as $pr) {
                $cName = $pr->customer
                    ? $this->resolveCustomerDisplayName($pr->customer)
                    : (trim((string) ($pr->customer_name ?: '')) ?: 'Others');
                $pan = (string) ($pr->customer?->gstin_pan ?: ($pr->customer?->pan ?: '—'));
                $tdsAmt = (float) ($pr->tds_amount ?? 0);
                $grossAmt = (float) ($pr->amount_received ?? 0) + $tdsAmt;
                $currency = $pr->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId);

                $entries->push([
                    'customer_id'        => $pr->customer_id,
                    'transaction_date'   => $pr->payment_date ? Carbon::parse($pr->payment_date)->format('Y-m-d') : null,
                    'transaction_number' => $pr->payment_number ?: ('PR-' . $pr->id),
                    'transaction_type'   => 'Customer Payment',
                    'customer_name'      => $cName,
                    'pan_gstin'          => $pan ?: '—',
                    'gross_amount'       => round($grossAmt, 2),
                    'tds_amount'         => round($tdsAmt, 2),
                    'currency'           => $currency,
                ]);
                $currencies[$currency] = true;
            }
        }

        // 2. Published Manual Journals on "TDS Receivable" account
        if (Schema::hasTable('accounts_manual_journal_lines') && Schema::hasTable('accounts_manual_journals')) {
            $jLinesQ = AccountsManualJournalLine::with(['journal', 'account'])
                ->whereHas('journal', function (Builder $jq) use ($companyId, $startDate, $endDate, $currencyFilter) {
                    $this->helper->scopeCompany($jq, $companyId)
                        ->whereNotNull('status')
                        ->whereRaw('LOWER(status) = ?', ['published']);
                    $this->applyDateWindow($jq, 'journal_date', $startDate, $endDate);
                    if ($currencyFilter) {
                        $jq->where('currency_code', $currencyFilter);
                    }
                });

            if ($customerFilter) {
                $jLinesQ->whereRaw('LOWER(contact_type) = ?', ['customer'])
                    ->where('contact_id', $customerFilter);
            }

            $customersById = Schema::hasTable('accounts_customers')
                ? $this->helper->scopeCompany(AccountsCustomer::query(), $companyId)->get()->keyBy('id')
                : collect();

            foreach ($jLinesQ->get() as $line) {
                $accName = strtolower(trim((string) ($line->account?->account_name ?? $line->account_name ?? '')));
                if (!str_contains($accName, 'tds receivable')) {
                    continue;
                }

                $net = (float) ($line->base_debit ?: $line->debit) - (float) ($line->base_credit ?: $line->credit);
                if (abs($net) < 0.00001) {
                    continue;
                }

                $cId = (strtolower((string) $line->contact_type) === 'customer' && $line->contact_id)
                    ? (int) $line->contact_id
                    : null;
                $cust = $cId ? $customersById->get($cId) : null;
                $cName = $cust
                    ? $this->resolveCustomerDisplayName($cust)
                    : (trim((string) ($line->contact_name ?: '')) ?: 'Others');
                $pan = (string) ($cust?->gstin_pan ?: ($cust?->pan ?: '—'));
                $currency = $line->journal?->currency_code ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId);

                $entries->push([
                    'customer_id'        => $cId,
                    'transaction_date'   => $line->journal?->journal_date ? Carbon::parse($line->journal->journal_date)->format('Y-m-d') : null,
                    'transaction_number' => $line->journal?->journal_number ?: ('MJ-' . $line->journal_id),
                    'transaction_type'   => 'Manual Journal',
                    'customer_name'      => $cName,
                    'pan_gstin'          => $pan ?: '—',
                    'gross_amount'       => round($net, 2),
                    'tds_amount'         => round($net, 2),
                    'currency'           => $currency,
                ]);
                $currencies[$currency] = true;
            }
        }

        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        if ($search !== '') {
            $entries = $entries->filter(function (array $r) use ($search) {
                return str_contains(strtolower($r['customer_name']), $search)
                    || str_contains(strtolower($r['transaction_number']), $search)
                    || str_contains(strtolower($r['pan_gstin']), $search);
            })->values();
        }

        if ($groupBy === 'customer') {
            $grouped = [];
            foreach ($entries as $e) {
                $key = $e['customer_id'] ? ('id:' . $e['customer_id']) : ('name:' . strtolower($e['customer_name']));
                if (!isset($grouped[$key])) {
                    $grouped[$key] = [
                        'customer_id'       => $e['customer_id'],
                        'customer_name'     => $e['customer_name'],
                        'pan_gstin'         => $e['pan_gstin'],
                        'transaction_count' => 0,
                        'gross_amount'      => 0.0,
                        'tds_amount'        => 0.0,
                    ];
                }
                $grouped[$key]['transaction_count']++;
                $grouped[$key]['gross_amount'] += $e['gross_amount'];
                $grouped[$key]['tds_amount'] += $e['tds_amount'];
            }

            $rows = collect($grouped)->map(function (array $r) {
                $r['gross_amount'] = round($r['gross_amount'], 2);
                $r['tds_amount'] = round($r['tds_amount'], 2);
                return $r;
            })->values();

            $columns = [
                ['key' => 'customer_name',     'label' => 'CUSTOMER NAME', 'align' => 'left',  'format' => 'text'],
                ['key' => 'pan_gstin',         'label' => 'PAN / GSTIN',   'align' => 'left',  'format' => 'text'],
                ['key' => 'transaction_count', 'label' => 'TRANSACTIONS',  'align' => 'right', 'format' => 'number'],
                ['key' => 'gross_amount',      'label' => 'GROSS AMOUNT',  'align' => 'right', 'format' => 'currency'],
                ['key' => 'tds_amount',        'label' => 'TDS RECEIVABLE','align' => 'right', 'format' => 'currency'],
            ];

            $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'tds_amount', $filters['sort_dir'] ?? 'desc', [
                'customer_name', 'transaction_count', 'gross_amount', 'tds_amount',
            ]);
        } else {
            $rows = $entries;
            $columns = [
                ['key' => 'transaction_date',   'label' => 'DATE',           'align' => 'left',  'format' => 'text'],
                ['key' => 'transaction_number', 'label' => 'TRANSACTION#',   'align' => 'left',  'format' => 'text'],
                ['key' => 'transaction_type',   'label' => 'TYPE',           'align' => 'left',  'format' => 'text'],
                ['key' => 'customer_name',      'label' => 'CUSTOMER NAME',  'align' => 'left',  'format' => 'text'],
                ['key' => 'pan_gstin',          'label' => 'PAN / GSTIN',    'align' => 'left',  'format' => 'text'],
                ['key' => 'gross_amount',       'label' => 'GROSS AMOUNT',   'align' => 'right', 'format' => 'currency'],
                ['key' => 'tds_amount',         'label' => 'TDS RECEIVABLE', 'align' => 'right', 'format' => 'currency'],
            ];

            $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'transaction_date', $filters['sort_dir'] ?? 'desc', [
                'transaction_date', 'transaction_number', 'customer_name', 'gross_amount', 'tds_amount',
            ]);
        }

        $summary = [
            'row_count'          => $rows->count(),
            'total_gross_amount' => round((float) $rows->sum('gross_amount'), 2),
            'total_tds_amount'   => round((float) $rows->sum('tds_amount'), 2),
        ];

        $totalsRow = [
            ($groupBy === 'customer' ? 'customer_name' : 'transaction_date') => 'Total',
            'gross_amount' => $summary['total_gross_amount'],
            'tds_amount'   => $summary['total_tds_amount'],
        ];
        if ($groupBy === 'customer') {
            $totalsRow['transaction_count'] = (int) $rows->sum('transaction_count');
        }

        $topChart = $rows->sortByDesc('tds_amount')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck('customer_name')->all(),
            'datasets' => [
                ['label' => 'TDS Receivable', 'data' => $topChart->pluck('tds_amount')->all()],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'tds-receivable-summary',
            reportName: 'TDS Receivable Summary',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: $chartData,
            meta: [
                'group_by'             => $groupBy,
                'currencies_used'      => array_keys($currencies),
                'has_mixed_currencies' => count($currencies) > 1,
            ]
        );
    }

    /* =====================================================================
     * 3. TCS Payable Summary (Form No. 27EQ)
     * ===================================================================== */

    public function tcsPayableSummary(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_quarter',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $reportBasis = ($filters['report_basis'] ?? 'cash') === 'accrual' ? 'accrual' : 'cash';
        $customerFilter = !empty($filters['customer_id']) ? (int) $filters['customer_id'] : null;
        $currencyFilter = $filters['currency'] ?? null;

        $groups = [];
        $currencies = [];

        $accumulate = function (
            ?int $customerId,
            string $customerName,
            string $panGstin,
            string $section,
            float $rate,
            float $salesAmt,
            float $tcsAmt
        ) use (&$groups): void {
            $secName = trim($section) !== '' ? trim($section) : '206C - TCS';
            $key = ($customerId ? "c:{$customerId}:" : 'cn:' . strtolower($customerName) . ':') . strtolower($secName);

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'customer_id'        => $customerId,
                    'customer_name'      => $customerName,
                    'pan_gstin'          => $panGstin !== '' ? $panGstin : '—',
                    'tcs_section'        => $secName,
                    'transaction_count'  => 0,
                    'total_sales_amount' => 0.0,
                    'tcs_rate'           => round($rate, 2),
                    'tcs_amount'         => 0.0,
                ];
            }

            $groups[$key]['transaction_count']++;
            $groups[$key]['total_sales_amount'] += $salesAmt;
            $groups[$key]['tcs_amount'] += $tcsAmt;
        };

        $customersById = Schema::hasTable('accounts_customers')
            ? $this->helper->scopeCompany(AccountsCustomer::query(), $companyId)->get()->keyBy('id')
            : collect();

        // 1. Dynamic check if accounts_invoices has tax_type = 'TCS' columns
        if (
            Schema::hasTable('accounts_invoices')
            && Schema::hasColumn('accounts_invoices', 'tax_type')
        ) {
            $invQ = $this->helper->scopeCompany(AccountsInvoice::with('customer'), $companyId)
                ->whereRaw('LOWER(tax_type) = ?', ['tcs']);
            $this->excludeDrafts($invQ);
            $this->applyDateWindow($invQ, 'invoice_date', $startDate, $endDate);
            if ($customerFilter) {
                $invQ->where('customer_id', $customerFilter);
            }
            if ($currencyFilter) {
                $invQ->where('currency', $currencyFilter);
            }

            foreach ($invQ->get() as $inv) {
                $total = (float) $inv->total;
                $paid = (float) ($inv->amount_paid ?? 0);
                if ($reportBasis === 'cash' && $paid <= 0 && strtolower((string) $inv->status) !== 'paid') {
                    continue;
                }

                $ratio = ($reportBasis === 'cash' && $total > 0 && strtolower((string) $inv->status) !== 'paid')
                    ? min(1.0, $paid / $total)
                    : 1.0;

                $cName = $inv->customer
                    ? $this->resolveCustomerDisplayName($inv->customer)
                    : (trim((string) ($inv->customer_name ?: '')) ?: 'Others');
                $pan = (string) ($inv->customer?->gstin_pan ?: ($inv->customer?->pan ?: '—'));
                $section = (string) ($inv->tax_name ?? '206C - TCS');
                $rate = (float) ($inv->tax_rate ?? 0);
                $salesAmt = ((float) ($inv->subtotal ?: $total) - (float) ($inv->discount_amount ?? 0)) * $ratio;
                $tcsAmt = (float) ($inv->tax_total ?? 0) * $ratio;

                $accumulate($inv->customer_id, $cName, $pan, $section, $rate, $salesAmt, $tcsAmt);
                $currencies[$inv->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)] = true;
            }
        }

        // 2. Published Manual Journals on "TCS Payable" account
        if (Schema::hasTable('accounts_manual_journal_lines') && Schema::hasTable('accounts_manual_journals')) {
            $jLinesQ = AccountsManualJournalLine::with(['journal', 'account'])
                ->whereHas('journal', function (Builder $jq) use ($companyId, $startDate, $endDate, $currencyFilter) {
                    $this->helper->scopeCompany($jq, $companyId)
                        ->whereNotNull('status')
                        ->whereRaw('LOWER(status) = ?', ['published']);
                    $this->applyDateWindow($jq, 'journal_date', $startDate, $endDate);
                    if ($currencyFilter) {
                        $jq->where('currency_code', $currencyFilter);
                    }
                });

            if ($customerFilter) {
                $jLinesQ->whereRaw('LOWER(contact_type) = ?', ['customer'])
                    ->where('contact_id', $customerFilter);
            }

            foreach ($jLinesQ->get() as $line) {
                $accName = strtolower(trim((string) ($line->account?->account_name ?? $line->account_name ?? '')));
                if (!str_contains($accName, 'tcs payable')) {
                    continue;
                }

                $net = (float) ($line->base_credit ?: $line->credit) - (float) ($line->base_debit ?: $line->debit);
                if (abs($net) < 0.00001) {
                    continue;
                }

                $cId = (strtolower((string) $line->contact_type) === 'customer' && $line->contact_id)
                    ? (int) $line->contact_id
                    : null;
                $cust = $cId ? $customersById->get($cId) : null;
                $cName = $cust
                    ? $this->resolveCustomerDisplayName($cust)
                    : (trim((string) ($line->contact_name ?: '')) ?: 'Others');
                $pan = (string) ($cust?->gstin_pan ?: ($cust?->pan ?: '—'));

                $accumulate($cId, $cName, $pan, '206C - TCS Payable (Journal)', 0.0, 0.0, $net);
                $currencies[$line->journal?->currency_code ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)] = true;
            }
        }

        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        $rows = collect($groups)
            ->map(function (array $r) {
                $r['total_sales_amount'] = round($r['total_sales_amount'], 2);
                $r['tcs_amount'] = round($r['tcs_amount'], 2);
                return $r;
            })
            ->filter(function (array $r) use ($search) {
                if ($search === '') {
                    return true;
                }
                return str_contains(strtolower($r['customer_name']), $search)
                    || str_contains(strtolower($r['pan_gstin']), $search)
                    || str_contains(strtolower($r['tcs_section']), $search);
            })
            ->values();

        $columns = [
            ['key' => 'customer_name',      'label' => 'CUSTOMER NAME',      'align' => 'left',  'format' => 'text'],
            ['key' => 'pan_gstin',          'label' => 'PAN / GSTIN',        'align' => 'left',  'format' => 'text'],
            ['key' => 'tcs_section',        'label' => 'TCS SECTION',        'align' => 'left',  'format' => 'text'],
            ['key' => 'transaction_count',  'label' => 'TRANSACTIONS',       'align' => 'right', 'format' => 'number'],
            ['key' => 'total_sales_amount', 'label' => 'TOTAL SALES AMOUNT', 'align' => 'right', 'format' => 'currency'],
            ['key' => 'tcs_rate',           'label' => 'TCS RATE (%)',       'align' => 'right', 'format' => 'percent'],
            ['key' => 'tcs_amount',         'label' => 'TCS AMOUNT',         'align' => 'right', 'format' => 'currency'],
        ];

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'tcs_amount', $filters['sort_dir'] ?? 'desc', [
            'customer_name', 'tcs_section', 'transaction_count', 'total_sales_amount', 'tcs_rate', 'tcs_amount',
        ]);

        $summary = [
            'row_count'          => $rows->count(),
            'total_transactions' => (int) $rows->sum('transaction_count'),
            'total_sales_amount' => round((float) $rows->sum('total_sales_amount'), 2),
            'total_tcs_amount'   => round((float) $rows->sum('tcs_amount'), 2),
        ];

        $totalsRow = [
            'customer_name'      => 'Total',
            'transaction_count'  => $summary['total_transactions'],
            'total_sales_amount' => $summary['total_sales_amount'],
            'tcs_amount'         => $summary['total_tcs_amount'],
        ];

        $topChart = $rows->sortByDesc('tcs_amount')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck('customer_name')->all(),
            'datasets' => [
                ['label' => 'TCS Payable', 'data' => $topChart->pluck('tcs_amount')->all()],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'tcs-payable-summary',
            reportName: 'TCS Payable Summary (Form No. 27EQ)',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: $chartData,
            meta: [
                'report_basis'         => $reportBasis,
                'currencies_used'      => array_keys($currencies),
                'has_mixed_currencies' => count($currencies) > 1,
            ]
        );
    }

    /* =====================================================================
     * Shared Helpers
     * ===================================================================== */

    private function excludeDrafts(Builder $query): void
    {
        $query->where(function (Builder $q) {
            $q->whereNull('status')
                ->orWhereNotIn(DB::raw('LOWER(status)'), self::EXCLUDED_STATUSES);
        });
    }

    private function applyDateWindow(Builder $query, string $column, ?Carbon $startDate, ?Carbon $endDate): void
    {
        if ($startDate) {
            $query->whereDate($column, '>=', $startDate->toDateString());
        }
        if ($endDate) {
            $query->whereDate($column, '<=', $endDate->toDateString());
        }
    }

    private function resolveBillVendorName(?int $vendorId, ?AccountsVendor $vendor, ?string $fallbackName): string
    {
        if ($vendor) {
            $name = $this->resolveVendorDisplayName($vendor);
            if ($name !== '') {
                return $name;
            }
        }

        $trimmed = trim((string) $fallbackName);
        if ($trimmed !== '') {
            return $trimmed;
        }

        return $vendorId ? "Vendor #{$vendorId}" : 'Others';
    }

    private function resolveVendorDisplayName(AccountsVendor $vendor): string
    {
        $name = trim((string) ($vendor->display_name ?: $vendor->company_name ?: $vendor->name ?: ''));
        if ($name !== '') {
            return $name;
        }

        return trim(($vendor->first_name ?? '') . ' ' . ($vendor->last_name ?? ''));
    }

    private function resolveCustomerDisplayName(AccountsCustomer $customer): string
    {
        $name = trim((string) ($customer->display_name ?: $customer->company_name ?: ''));
        if ($name !== '') {
            return $name;
        }

        return trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? ''));
    }

    private function resolveWindow(string $rangeKey, ?string $customFrom, ?string $customTo): array
    {
        $key = strtolower(trim($rangeKey ?: 'this_quarter'));
        $now = Carbon::today();

        if ($key === 'all') {
            return ['all', null, null, 'All Time'];
        }

        if ($key === 'custom') {
            $from = $this->helper->parseDate($customFrom) ?? $now->copy()->startOfQuarter();
            $to = $this->helper->parseDate($customTo) ?? $now->copy();
            return ['custom', $from, $to, 'From ' . $from->format('d/m/Y') . ' To ' . $to->format('d/m/Y')];
        }

        $fyStart = $this->helper->fiscalYearStartFor($now, 4);
        $fyEnd = $this->helper->fiscalYearEndFor($now, 4);

        [$start, $end] = match ($key) {
            'today'                               => [$now->copy(), $now->copy()],
            'yesterday'                           => [$now->copy()->subDay(), $now->copy()->subDay()],
            'this_week'                           => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'previous_week', 'last_week'          => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'this_month'                          => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'previous_month', 'last_month'        => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_quarter'                        => [$now->copy()->startOfQuarter(), $now->copy()->endOfQuarter()],
            'previous_quarter', 'last_quarter'    => [$now->copy()->subQuarterNoOverflow()->startOfQuarter(), $now->copy()->subQuarterNoOverflow()->endOfQuarter()],
            'previous_year', 'last_year'          => [$fyStart->copy()->subYear(), $fyEnd->copy()->subYear()],
            default                               => [$fyStart, $fyEnd],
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

    private function formatReportPayload(
        ?int $companyId,
        string $reportKey,
        string $reportName,
        string $dateRangeKey,
        ?Carbon $startDate,
        ?Carbon $endDate,
        string $displayPeriod,
        array $columns,
        array $rows,
        array $summary,
        array $totalsRow,
        array $chartData,
        array $meta = []
    ): array {
        $companyName = 'All Companies';
        if ($companyId && Schema::hasTable('companies')) {
            $companyName = Company::find($companyId)?->name ?? $companyName;
        }

        return [
            'report' => [
                'key'            => $reportKey,
                'name'           => $reportName,
                'category'       => 'Taxes',
                'company_name'   => $companyName,
                'date_range'     => $dateRangeKey,
                'date_from'      => $startDate?->toDateString(),
                'date_to'        => $endDate?->toDateString(),
                'display_period' => $displayPeriod,
                'base_currency'  => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
            ],
            'columns'    => $columns,
            'summary'    => $summary,
            'totals_row' => $totalsRow,
            'chart_data' => $chartData,
            'rows'       => $rows,
            'meta'       => $meta,
        ];
    }
}

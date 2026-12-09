<?php

namespace App\Services\Accounts\Reports;

use Carbon\Carbon;

class BusinessPerformanceRatiosService
{
    public const RATIOS = [
        'current_ratio' => [
            'label'             => 'Current Ratio',
            'unit'              => 'ratio',
            'numerator_key'     => 'currentAssets',
            'numerator_label'   => 'CURRENT ASSETS',
            'denominator_key'   => 'currentLiabilities',
            'denominator_label' => 'CURRENT LIABILITIES',
            'ratio_key'         => 'currentRatio',
            'ratio_label'       => 'CURRENT RATIO',
            'kind'              => 'balance_sheet',
        ],
        'quick_ratio' => [
            'label'             => 'Quick Ratio',
            'unit'              => 'ratio',
            'numerator_key'     => 'quickAssets',
            'numerator_label'   => 'QUICK ASSETS',
            'denominator_key'   => 'currentLiabilities',
            'denominator_label' => 'CURRENT LIABILITIES',
            'ratio_key'         => 'quickRatio',
            'ratio_label'       => 'QUICK RATIO',
            'kind'              => 'balance_sheet',
        ],
        'gross_profit_margin' => [
            'label'             => 'Gross Profit Margin',
            'unit'              => 'percentage',
            'numerator_key'     => 'grossProfit',
            'numerator_label'   => 'GROSS PROFIT',
            'denominator_key'   => 'operatingIncome',
            'denominator_label' => 'OPERATING INCOME',
            'ratio_key'         => 'grossProfitMargin',
            'ratio_label'       => 'GROSS PROFIT MARGIN (%)',
            'kind'              => 'pnl',
        ],
        'net_profit_margin' => [
            'label'             => 'Net Profit Margin',
            'unit'              => 'percentage',
            'numerator_key'     => 'netProfit',
            'numerator_label'   => 'NET PROFIT',
            'denominator_key'   => 'totalIncome',
            'denominator_label' => 'TOTAL INCOME',
            'ratio_key'         => 'netProfitMargin',
            'ratio_label'       => 'NET PROFIT MARGIN (%)',
            'kind'              => 'pnl',
        ],
        'operating_profit_margin' => [
            'label'             => 'Operating Profit Margin',
            'unit'              => 'percentage',
            'numerator_key'     => 'operatingProfit',
            'numerator_label'   => 'OPERATING PROFIT',
            'denominator_key'   => 'operatingIncome',
            'denominator_label' => 'OPERATING INCOME',
            'ratio_key'         => 'operatingProfitMargin',
            'ratio_label'       => 'OPERATING PROFIT MARGIN (%)',
            'kind'              => 'pnl',
        ],
        'return_on_equity' => [
            'label'             => 'Return on Equity',
            'unit'              => 'percentage',
            'numerator_key'     => 'netProfit',
            'numerator_label'   => 'NET PROFIT',
            'denominator_key'   => 'totalEquity',
            'denominator_label' => 'TOTAL EQUITY',
            'ratio_key'         => 'returnOnEquity',
            'ratio_label'       => 'RETURN ON EQUITY (%)',
            'kind'              => 'hybrid',
        ],
        'return_on_assets' => [
            'label'             => 'Return on Assets',
            'unit'              => 'percentage',
            'numerator_key'     => 'netProfit',
            'numerator_label'   => 'NET PROFIT',
            'denominator_key'   => 'totalAssets',
            'denominator_label' => 'TOTAL ASSETS',
            'ratio_key'         => 'returnOnAssets',
            'ratio_label'       => 'RETURN ON ASSETS (%)',
            'kind'              => 'hybrid',
        ],
        'debt_to_equity' => [
            'label'             => 'Debt to Equity Ratio',
            'unit'              => 'ratio',
            'numerator_key'     => 'totalLiabilities',
            'numerator_label'   => 'TOTAL LIABILITIES',
            'denominator_key'   => 'totalEquity',
            'denominator_label' => 'TOTAL EQUITY',
            'ratio_key'         => 'debtToEquity',
            'ratio_label'       => 'DEBT TO EQUITY',
            'kind'              => 'balance_sheet',
        ],
        'ar_turnover' => [
            'label'             => 'Accounts Receivable Turnover',
            'unit'              => 'ratio',
            'numerator_key'     => 'operatingIncome',
            'numerator_label'   => 'OPERATING INCOME',
            'denominator_key'   => 'accountsReceivable',
            'denominator_label' => 'ACCOUNTS RECEIVABLE',
            'ratio_key'         => 'arTurnover',
            'ratio_label'       => 'AR TURNOVER',
            'kind'              => 'hybrid',
        ],
        'ap_turnover' => [
            'label'             => 'Accounts Payable Turnover',
            'unit'              => 'ratio',
            'numerator_key'     => 'purchasesAndCogs',
            'numerator_label'   => 'COGS & PURCHASES',
            'denominator_key'   => 'accountsPayable',
            'denominator_label' => 'ACCOUNTS PAYABLE',
            'ratio_key'         => 'apTurnover',
            'ratio_label'       => 'AP TURNOVER',
            'kind'              => 'hybrid',
        ],
    ];

    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    public static function availableRatios(): array
    {
        $list = [];
        foreach (self::RATIOS as $key => $meta) {
            $list[] = [
                'value' => $key,
                'label' => $meta['label'],
                'unit'  => $meta['unit'],
            ];
        }

        return $list;
    }

    /**
     * Build Business Performance Ratios (`r8`).
     */
    public function build(
        ?int $companyId,
        string $ratioType,
        Carbon $startDate,
        Carbon $endDate,
        string $companyName,
        string $baseCurrency,
        string $currencySymbol,
        string $basis,
        string $dateRangeKey,
        int $fyStartMonth = 4
    ): array {
        $ratioKey = array_key_exists($ratioType, self::RATIOS) ? $ratioType : 'current_ratio';
        $meta = self::RATIOS[$ratioKey];

        // Compute window boundaries for the 5 summary KPI cards
        $lastYearStart = $this->helper->fiscalYearStartFor($endDate, $fyStartMonth)->subYear();
        $lastYearEnd = $lastYearStart->copy()->addYear()->subDay();
        $priorLastYearStart = $lastYearStart->copy()->subYear();
        $priorLastYearEnd = $lastYearStart->copy()->subDay();

        $last12Start = $endDate->copy()->subMonthsNoOverflow(11)->startOfMonth();
        $last12End = $endDate->copy()->endOfMonth();
        $prior12Start = $last12Start->copy()->subYear();
        $prior12End = $last12Start->copy()->subDay();

        $last6Start = $endDate->copy()->subMonthsNoOverflow(5)->startOfMonth();
        $last6End = $endDate->copy()->endOfMonth();
        $prior6Start = $last6Start->copy()->subMonthsNoOverflow(6);
        $prior6End = $last6Start->copy()->subDay();

        $lastQStart = $endDate->copy()->subMonthsNoOverflow(2)->startOfMonth();
        $lastQEnd = $endDate->copy()->endOfMonth();
        $priorQStart = $lastQStart->copy()->subMonthsNoOverflow(3);
        $priorQEnd = $lastQStart->copy()->subDay();

        // Earliest date needed for prefetching (including FY start of earliest snapshot)
        $earliestNeeded = $startDate->copy()->min($priorLastYearStart)->min($prior12Start);
        $earliestFyStart = $this->helper->fiscalYearStartFor($earliestNeeded, $fyStartMonth);
        $latestNeeded = $endDate->copy()->max($last12End);

        $snapshotDataset = $this->helper->loadSnapshotDataset($companyId, $latestNeeded, $basis);
        $pnlDataset = $this->helper->loadPnlDataset($companyId, $earliestFyStart, $latestNeeded, $basis, []);

        // Build month-by-month rows across [startDate, endDate]
        $rows = [];
        $chart = [];
        $cursor = $startDate->copy()->startOfMonth();
        $endMonth = $endDate->copy()->startOfMonth();

        while ($cursor->lte($endMonth)) {
            $mStart = $cursor->copy()->startOfMonth();
            $mEnd = $cursor->copy()->endOfMonth();
            if ($mStart->lt($startDate)) {
                $mStart = $startDate->copy();
            }
            if ($mEnd->gt($endDate)) {
                $mEnd = $endDate->copy();
            }

            $calc = $this->computeRatioForWindow(
                $ratioKey,
                $mStart,
                $mEnd,
                $snapshotDataset,
                $pnlDataset,
                $fyStartMonth
            );

            $monthLabel = $cursor->format('M Y');
            $rows[] = [
                'month'                 => $monthLabel,
                $meta['numerator_key']   => $calc['numerator'],
                $meta['denominator_key'] => $calc['denominator'],
                $meta['ratio_key']       => $calc['ratio'],
            ];

            $chart[] = [
                'label' => $monthLabel,
                'value' => $calc['ratio'],
            ];

            $cursor->addMonthNoOverflow();
        }

        // Last month KPI
        $lastRow = !empty($rows) ? $rows[count($rows) - 1] : null;
        $lastMonthRatio = $lastRow ? (float) $lastRow[$meta['ratio_key']] : 0.0;
        $lastMonthLabel = 'FOR ' . strtoupper($endDate->format('M Y'));

        // Period summary cards
        $currPeriodCalc = $this->computeRatioForWindow($ratioKey, $startDate, $endDate, $snapshotDataset, $pnlDataset, $fyStartMonth);
        $lastYearCalc = $this->computeRatioForWindow($ratioKey, $lastYearStart, $lastYearEnd, $snapshotDataset, $pnlDataset, $fyStartMonth);
        $priorLastYearCalc = $this->computeRatioForWindow($ratioKey, $priorLastYearStart, $priorLastYearEnd, $snapshotDataset, $pnlDataset, $fyStartMonth);

        $last12Calc = $this->computeRatioForWindow($ratioKey, $last12Start, $last12End, $snapshotDataset, $pnlDataset, $fyStartMonth);
        $prior12Calc = $this->computeRatioForWindow($ratioKey, $prior12Start, $prior12End, $snapshotDataset, $pnlDataset, $fyStartMonth);

        $last6Calc = $this->computeRatioForWindow($ratioKey, $last6Start, $last6End, $snapshotDataset, $pnlDataset, $fyStartMonth);
        $prior6Calc = $this->computeRatioForWindow($ratioKey, $prior6Start, $prior6End, $snapshotDataset, $pnlDataset, $fyStartMonth);

        $lastQCalc = $this->computeRatioForWindow($ratioKey, $lastQStart, $lastQEnd, $snapshotDataset, $pnlDataset, $fyStartMonth);
        $priorQCalc = $this->computeRatioForWindow($ratioKey, $priorQStart, $priorQEnd, $snapshotDataset, $pnlDataset, $fyStartMonth);

        $fmtVal = fn (float $v): string => $meta['unit'] === 'percentage'
            ? number_format($v, 2) . '%'
            : (string) round($v, 2);

        $makeCard = function (string $label, float $val, ?float $compareVal = null) use ($fmtVal): array {
            $change = $compareVal !== null ? round($val - $compareVal, 2) : null;
            $trend = $change === null ? 'flat' : ($change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat'));

            return [
                'label'     => $label,
                'value'     => $fmtVal($val),
                'raw_value' => round($val, 2),
                'change'    => $change,
                'trend'     => $trend,
            ];
        };

        $summaryStats = [
            $makeCard($lastMonthLabel, $lastMonthRatio),
            $makeCard('LAST YEAR', $lastYearCalc['ratio'], $priorLastYearCalc['ratio']),
            $makeCard('LAST 12 MONTHS', $last12Calc['ratio'], $prior12Calc['ratio']),
            $makeCard('LAST 6 MONTHS', $last6Calc['ratio'], $prior6Calc['ratio']),
            $makeCard('LAST QUARTER', $lastQCalc['ratio'], $priorQCalc['ratio']),
        ];

        $columns = [
            ['key' => 'month', 'label' => 'MONTH'],
            ['key' => $meta['numerator_key'], 'label' => $meta['numerator_label'], 'align' => 'right', 'format' => 'currency'],
            ['key' => $meta['denominator_key'], 'label' => $meta['denominator_label'], 'align' => 'right', 'format' => 'currency'],
            ['key' => $meta['ratio_key'], 'label' => $meta['ratio_label'], 'align' => 'right', 'format' => $meta['unit'] === 'percentage' ? 'percent' : 'number'],
        ];

        $displayPeriod = 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y');

        return [
            'id'               => 'r8',
            'type'             => 'tabular_report',
            'report_name'      => $meta['label'],
            'title'            => $meta['label'],
            'module'           => 'BUSINESS OVERVIEW',
            'company_name'     => $companyName,
            'basis'            => $basis,
            'date_range'       => $dateRangeKey,
            'ratio_type'       => $ratioKey,
            'ratio_label'      => $meta['label'],
            'ratio_unit'       => $meta['unit'],
            'available_ratios' => self::availableRatios(),
            'start_date'       => $startDate->format('Y-m-d'),
            'end_date'         => $endDate->format('Y-m-d'),
            'display_period'   => $displayPeriod,
            'periodLabel'      => $displayPeriod,
            'base_currency'    => $baseCurrency,
            'currency_symbol'  => $currencySymbol,
            'summaryStats'     => $summaryStats,
            'columns'          => $columns,
            'rows'             => $rows,
            'summary'          => [
                'numerator'   => $currPeriodCalc['numerator'],
                'denominator' => $currPeriodCalc['denominator'],
                'ratio'       => $currPeriodCalc['ratio'],
                'last_month'  => $lastMonthRatio,
                'last_year'   => $lastYearCalc['ratio'],
                'last_12_m'   => $last12Calc['ratio'],
                'last_6_m'    => $last6Calc['ratio'],
                'last_q'      => $lastQCalc['ratio'],
            ],
            'chart'            => $chart,
            'footer_note'      => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function computeRatioForWindow(
        string $ratioKey,
        Carbon $startDate,
        Carbon $endDate,
        array $snapshotDataset,
        array $pnlDataset,
        int $fyStartMonth
    ): array {
        $pnl = $this->helper->slicePnlBreakdown($pnlDataset, $startDate, $endDate);
        $pt = $pnl['totals'];

        // YTD earnings for Balance Sheet snapshot as of $endDate
        $fyStart = $this->helper->fiscalYearStartFor($endDate, $fyStartMonth);
        $ytdPnl = $this->helper->slicePnlBreakdown($pnlDataset, $fyStart, $endDate);
        $ytdEarnings = (float) ($ytdPnl['totals']['net_profit_loss'] ?? 0.0);

        $snapshot = $this->helper->computeSnapshotAt($snapshotDataset, $endDate, $ytdEarnings);
        $st = $snapshot['totals'];

        $opIncome = (float) $pt['operating_income'];
        $totalIncome = round($opIncome + (float) $pt['non_operating_income'], 2);
        $grossProfit = (float) $pt['gross_profit'];
        $opProfit = (float) $pt['operating_profit'];
        $netProfit = (float) $pt['net_profit_loss'];
        $purchasesAndCogs = round((float) $pt['cost_of_goods_sold'] + (float) $pt['purchases'] + (float) $pt['vendor_credits'], 2);

        $currAssets = (float) $st['current_assets'];
        $quickAssets = round((float) $st['cash_and_equivalents'] + (float) $st['accounts_receivable'], 2);
        $currLiab = (float) $st['current_liabilities'];
        $totalAssets = (float) $st['total_assets'];
        $totalLiab = (float) $st['total_liabilities'];
        $totalEquity = (float) $st['equities'];
        $ar = (float) $st['accounts_receivable'];
        $ap = (float) $st['accounts_payable'];

        [$num, $den, $isPct] = match ($ratioKey) {
            'quick_ratio'             => [$quickAssets, $currLiab, false],
            'gross_profit_margin'     => [$grossProfit, $opIncome, true],
            'net_profit_margin'       => [$netProfit, $totalIncome, true],
            'operating_profit_margin' => [$opProfit, $opIncome, true],
            'return_on_equity'        => [$netProfit, $totalEquity, true],
            'return_on_assets'        => [$netProfit, $totalAssets, true],
            'debt_to_equity'          => [$totalLiab, $totalEquity, false],
            'ar_turnover'             => [$opIncome, $ar, false],
            'ap_turnover'             => [$purchasesAndCogs, $ap, false],
            default                   => [$currAssets, $currLiab, false],
        };

        $ratio = abs($den) > 0.00001
            ? round(($num / $den) * ($isPct ? 100.0 : 1.0), 2)
            : 0.0;

        return [
            'numerator'   => round($num, 2),
            'denominator' => round($den, 2),
            'ratio'       => $ratio,
        ];
    }
}

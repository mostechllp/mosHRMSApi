<?php

namespace App\Services\Accounts\Reports;

use Carbon\Carbon;

class MovementOfEquityService
{
    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Build Movement of Equity (`r10`) matching Zoho Books multi-period & vertical formats.
     */
    public function build(
        ?int $companyId,
        Carbon $startDate,
        Carbon $endDate,
        string $companyName,
        string $baseCurrency,
        string $currencySymbol,
        string $basis,
        string $dateRangeKey,
        string $compareWith = 'none',
        int $comparePeriods = 0,
        bool $showZeroRows = false,
        int $fyStartMonth = 4
    ): array {
        $periods = $this->resolvePeriods($startDate, $endDate, $compareWith, $comparePeriods);

        $earliestStart = $periods[0]['start'];
        $latestEnd = $periods[count($periods) - 1]['end'];
        $earliestFyStart = $this->helper->fiscalYearStartFor($earliestStart, $fyStartMonth);

        $snapshotDataset = $this->helper->loadSnapshotDataset($companyId, $latestEnd, $basis);
        $pnlDataset = $this->helper->loadPnlDataset($companyId, $earliestFyStart, $latestEnd, $basis, []);

        // Index equity accounts & descriptions from COA
        $equityAccountsMeta = [];
        foreach ($snapshotDataset['coa'] as $acc) {
            if ($acc['bucket'] === 'equity') {
                $equityAccountsMeta[$acc['account_name']] = $acc['description'] ?? '';
            }
        }

        // Compute per-period Opening, Equity Movements, Current Year Earnings, Net Changes, Closing
        $periodData = [];
        $allChangedAccountNames = [];

        foreach ($periods as $p) {
            $pStart = $p['start'];
            $pEnd = $p['end'];
            $pStartStr = $pStart->format('Y-m-d');
            $pEndStr = $pEnd->format('Y-m-d');
            $priorDay = $pStart->copy()->subDay();
            $priorStr = $priorDay->format('Y-m-d');

            // 1. Opening Equity COA + Journals before pStart
            $openingEquityAccounts = 0.0;
            foreach ($snapshotDataset['coa'] as $acc) {
                if ($acc['bucket'] === 'equity') {
                    $openingEquityAccounts += $acc['base_balance'];
                }
            }
            foreach ($snapshotDataset['journal_lines'] as $jl) {
                if ($jl['bucket'] === 'equity' && $jl['date'] <= $priorStr) {
                    $openingEquityAccounts += $jl['delta'];
                }
            }

            // Prior FY-to-date earnings before pStart (if pStart > fyStart)
            $fyStart = $this->helper->fiscalYearStartFor($pStart, $fyStartMonth);
            $priorFyEarnings = 0.0;
            if ($priorDay->gte($fyStart)) {
                $priorPnl = $this->helper->slicePnlBreakdown($pnlDataset, $fyStart, $priorDay);
                $priorFyEarnings = (float) ($priorPnl['totals']['net_profit_loss'] ?? 0.0);
            }
            $openingBalance = round($openingEquityAccounts + $priorFyEarnings, 2);

            // 2. Equity account manual journal movements within [pStart, pEnd]
            $accountMovements = [];
            foreach ($snapshotDataset['journal_lines'] as $jl) {
                if ($jl['bucket'] === 'equity' && $jl['date'] >= $pStartStr && $jl['date'] <= $pEndStr) {
                    $name = $jl['account_name'];
                    if (!isset($accountMovements[$name])) {
                        $accountMovements[$name] = 0.0;
                    }
                    $accountMovements[$name] += $jl['delta'];
                    if (!isset($equityAccountsMeta[$name])) {
                        $equityAccountsMeta[$name] = $jl['description'] ?? '';
                    }
                    $allChangedAccountNames[$name] = true;
                }
            }

            // 3. Current Year Earnings for [pStart, pEnd]
            $currPnl = $this->helper->slicePnlBreakdown($pnlDataset, $pStart, $pEnd);
            $periodEarnings = round((float) ($currPnl['totals']['net_profit_loss'] ?? 0.0), 2);

            $netChanges = round(array_sum($accountMovements) + $periodEarnings, 2);
            $closingBalance = round($openingBalance + $netChanges, 2);

            $periodData[$p['key']] = [
                'opening_balance'   => $openingBalance,
                'account_movements' => $accountMovements,
                'earnings'          => $periodEarnings,
                'net_changes'       => $netChanges,
                'closing_balance'   => $closingBalance,
            ];
        }

        $changedNames = array_keys($allChangedAccountNames);
        sort($changedNames);

        if ($showZeroRows) {
            $allCoaEquityNames = array_keys($equityAccountsMeta);
            sort($allCoaEquityNames);
            $changedNames = array_values(array_unique(array_merge($changedNames, $allCoaEquityNames)));
        }

        $pctOfCol = function (float $amount, array $pInfo): float {
            $base = abs($pInfo['closing_balance']) > 0.00001
                ? $pInfo['closing_balance']
                : $pInfo['net_changes'];

            if (abs($base) <= 0.00001) {
                return 0.0;
            }

            return round(($amount / $base) * 100, 2);
        };

        $buildRowValues = function (callable $amountForPeriod) use ($periods, $periodData, $pctOfCol): array {
            $values = [];
            foreach ($periods as $p) {
                $k = $p['key'];
                $amt = round((float) $amountForPeriod($periodData[$k]), 2);
                $values[$k] = [
                    'total'             => $amt,
                    'percent_of_column' => $pctOfCol($amt, $periodData[$k]),
                ];
            }

            return $values;
        };

        $matrixRows = [
            [
                'label'               => 'Opening Balance',
                'type'                => 'opening_balance',
                'indent'              => 1,
                'account_description' => '',
                'values'              => $buildRowValues(fn ($d) => $d['opening_balance']),
            ],
            [
                'label'               => 'Changes in Equity',
                'type'                => 'section_header',
                'indent'              => 0,
                'isHeading'           => true,
                'account_description' => '',
                'values'              => null,
            ],
        ];

        foreach ($changedNames as $accName) {
            $hasNonZero = false;
            foreach ($periods as $p) {
                if (round((float) ($periodData[$p['key']]['account_movements'][$accName] ?? 0.0), 2) != 0.0) {
                    $hasNonZero = true;
                    break;
                }
            }
            if (!$showZeroRows && !$hasNonZero) {
                continue;
            }

            $matrixRows[] = [
                'label'               => $accName,
                'type'                => 'account_row',
                'indent'              => 1,
                'account_description' => $equityAccountsMeta[$accName] ?? '',
                'values'              => $buildRowValues(fn ($d) => $d['account_movements'][$accName] ?? 0.0),
            ];
        }

        // Current Year Earnings row
        $matrixRows[] = [
            'label'               => 'Current Year Earnings',
            'type'                => 'account_row',
            'indent'              => 1,
            'isLink'              => true,
            'account_description' => '',
            'values'              => $buildRowValues(fn ($d) => $d['earnings']),
        ];

        $matrixRows[] = [
            'label'               => 'Net Changes in Equity',
            'type'                => 'total',
            'indent'              => 0,
            'isTotal'             => true,
            'account_description' => '',
            'values'              => $buildRowValues(fn ($d) => $d['net_changes']),
        ];

        $matrixRows[] = [
            'label'               => 'Closing Balance',
            'type'                => 'grand_total',
            'indent'              => 0,
            'isGrandTotal'        => true,
            'account_description' => '',
            'values'              => $buildRowValues(fn ($d) => $d['closing_balance']),
        ];

        // Primary (last/selected) period for backward-compatible flatRows
        $primaryPeriod = $periods[count($periods) - 1];
        $primaryKey = $primaryPeriod['key'];
        $primaryData = $periodData[$primaryKey];

        $flatRows = [];
        foreach ($matrixRows as $mRow) {
            $val = $mRow['values'] !== null ? ($mRow['values'][$primaryKey]['total'] ?? 0.0) : null;
            $flatRow = [
                'label'  => $mRow['label'],
                'amount' => $val,
                'indent' => $mRow['indent'],
            ];
            if (!empty($mRow['isHeading'])) {
                $flatRow['isHeading'] = true;
            }
            if (!empty($mRow['isTotal'])) {
                $flatRow['isTotal'] = true;
            }
            if (!empty($mRow['isGrandTotal'])) {
                $flatRow['isGrandTotal'] = true;
            }
            if (!empty($mRow['isLink'])) {
                $flatRow['isLink'] = true;
            }
            $flatRows[] = $flatRow;
        }

        // Columns definition
        $columns = [
            ['key' => 'account', 'label' => 'ACCOUNT'],
        ];
        foreach ($periods as $p) {
            $columns[] = [
                'key'        => $p['key'] . '_total',
                'period_key' => $p['key'],
                'group'      => $p['label'],
                'label'      => 'TOTAL',
                'align'      => 'right',
            ];
            $columns[] = [
                'key'        => $p['key'] . '_pct',
                'period_key' => $p['key'],
                'group'      => $p['label'],
                'label'      => 'TOTAL - % OF COLUMN',
                'align'      => 'right',
            ];
        }
        $columns[] = ['key' => 'account_description', 'label' => 'ACCOUNT DESCRIPTION'];

        $chart = array_map(fn ($p) => [
            'label' => $p['label'],
            'value' => $periodData[$p['key']]['closing_balance'],
        ], $periods);

        $displayPeriod = 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y');

        return [
            'id'              => 'r10',
            'type'            => 'vertical_statement',
            'report_name'     => 'Movement of Equity',
            'title'           => 'Movement of Equity',
            'module'          => 'BUSINESS OVERVIEW',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'compare_with'    => $compareWith,
            'start_date'      => $startDate->format('Y-m-d'),
            'end_date'        => $endDate->format('Y-m-d'),
            'display_period'  => $displayPeriod,
            'periodLabel'     => $displayPeriod,
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $currencySymbol,
            'periods'         => array_map(fn ($p) => [
                'key'        => $p['key'],
                'label'      => $p['label'],
                'start_date' => $p['start']->format('Y-m-d'),
                'end_date'   => $p['end']->format('Y-m-d'),
            ], $periods),
            'columns'         => $columns,
            'matrix_rows'     => $matrixRows,
            'flatRows'        => $flatRows,
            'rows'            => $flatRows,
            'summary'         => [
                'opening_balance'       => $primaryData['opening_balance'],
                'current_year_earnings' => $primaryData['earnings'],
                'net_changes_in_equity' => $primaryData['net_changes'],
                'closing_balance'       => $primaryData['closing_balance'],
            ],
            'chart'           => $chart,
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    /**
     * Resolve ordered period columns oldest -> newest.
     *
     * @return array<int, array{key: string, label: string, start: Carbon, end: Carbon}>
     */
    private function resolvePeriods(
        Carbon $startDate,
        Carbon $endDate,
        string $compareWith,
        int $comparePeriods
    ): array {
        $makePeriod = fn (Carbon $s, Carbon $e, int $idx): array => [
            'key'   => 'p_' . $s->format('Ymd') . '_' . $idx,
            'label' => strtoupper($s->format('M Y')),
            'start' => $s->copy(),
            'end'   => $e->copy(),
        ];

        if ($compareWith === 'none' && $comparePeriods <= 0) {
            return [$makePeriod($startDate, $endDate, 0)];
        }

        if ($compareWith === 'previous_year') {
            return [
                $makePeriod($startDate->copy()->subYear(), $endDate->copy()->subYear(), 0),
                $makePeriod($startDate, $endDate, 1),
            ];
        }

        if ($compareWith === 'monthly' || $comparePeriods > 0) {
            $count = max(1, min(12, $comparePeriods > 0 ? $comparePeriods : 3));
            $list = [];
            for ($i = $count; $i >= 1; $i--) {
                $pStart = $startDate->copy()->subMonthsNoOverflow($i)->startOfMonth();
                $pEnd = $pStart->copy()->endOfMonth();
                $list[] = $makePeriod($pStart, $pEnd, count($list));
            }
            $list[] = $makePeriod($startDate, $endDate, count($list));

            return $list;
        }

        if ($compareWith === 'quarterly') {
            $list = [];
            for ($i = 3; $i >= 1; $i--) {
                $pStart = $startDate->copy()->subQuartersNoOverflow($i)->startOfQuarter();
                $pEnd = $pStart->copy()->endOfQuarter();
                $list[] = [
                    'key'   => 'q_' . $pStart->format('Ymd') . '_' . count($list),
                    'label' => strtoupper($pStart->format('M')) . '-' . strtoupper($pEnd->format('M Y')),
                    'start' => $pStart,
                    'end'   => $pEnd,
                ];
            }
            $list[] = [
                'key'   => 'q_' . $startDate->format('Ymd') . '_' . count($list),
                'label' => strtoupper($startDate->format('M')) . '-' . strtoupper($endDate->format('M Y')),
                'start' => $startDate->copy(),
                'end'   => $endDate->copy(),
            ];

            return $list;
        }

        // previous_period
        $daysDiff = $startDate->diffInDays($endDate) + 1;
        $prevEnd = $startDate->copy()->subDay();
        $prevStart = $prevEnd->copy()->subDays($daysDiff - 1);

        return [
            $makePeriod($prevStart, $prevEnd, 0),
            $makePeriod($startDate, $endDate, 1),
        ];
    }
}

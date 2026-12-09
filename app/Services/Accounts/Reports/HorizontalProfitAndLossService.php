<?php

namespace App\Services\Accounts\Reports;

use Carbon\Carbon;

class HorizontalProfitAndLossService
{
    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Build Horizontal Profit and Loss (`r3`) matching Zoho Books T-account layout.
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
        array $filters = [],
        bool $showZeroRows = false
    ): array {
        $openingDate = $startDate->copy()->subDay();

        // Prefetch stock/snapshot up to endDate and P&L events for [startDate, endDate]
        $snapshotDataset = $this->helper->loadSnapshotDataset($companyId, $endDate, $basis);
        $openingStock = $this->helper->getStockBalanceAt($snapshotDataset, $openingDate);
        $closingStock = $this->helper->getStockBalanceAt($snapshotDataset, $endDate);

        $pnlDataset = $this->helper->loadPnlDataset($companyId, $startDate, $endDate, $basis, $filters);
        $breakdown = $this->helper->slicePnlBreakdown($pnlDataset, $startDate, $endDate);

        $buckets = $breakdown['buckets'];
        $t = $breakdown['totals'];

        $purchases = round((float) ($t['purchases'] ?? 0.0), 2);
        $vendorCredits = round((float) ($t['vendor_credits'] ?? 0.0), 2);
        $inventoryAdjustment = round((float) ($t['inventory_adjustment'] ?? 0.0), 2);

        $totalCogs = round((float) ($t['cost_of_goods_sold'] ?? 0.0), 2);
        $totalOpExpense = round((float) ($t['operating_expense'] ?? 0.0), 2);
        $totalNonOpExpense = round((float) ($t['non_operating_expense'] ?? 0.0), 2);

        $totalOpIncome = round((float) ($t['operating_income'] ?? 0.0), 2);
        $totalNonOpIncome = round((float) ($t['non_operating_income'] ?? 0.0), 2);

        $rightTotal = round($totalOpIncome + $closingStock + $totalNonOpIncome, 2);
        $leftPreNet = round(
            $openingStock + $purchases + $vendorCredits + $inventoryAdjustment
            + $totalCogs + $totalOpExpense + $totalNonOpExpense,
            2
        );
        $netProfitLoss = round($rightTotal - $leftPreNet, 2);
        $leftTotal = round($leftPreNet + $netProfitLoss, 2);

        $appendAccounts = function (array &$rows, array $accMap) use ($showZeroRows): void {
            ksort($accMap);
            foreach ($accMap as $name => $amt) {
                $val = round((float) $amt, 2);
                if (!$showZeroRows && $val == 0.0) {
                    continue;
                }
                $rows[] = [
                    'label'  => $name,
                    'amount' => $val,
                    'indent' => 1,
                ];
            }
        };

        // Left Side: Expense
        $leftRows = [
            ['label' => 'OPENING STOCK', 'amount' => $openingStock],
            ['label' => 'PURCHASES', 'amount' => $purchases],
            ['label' => 'VENDOR CREDITS', 'amount' => $vendorCredits],
            ['label' => 'INVENTORY ADJUSTMENT', 'amount' => $inventoryAdjustment],
            ['label' => 'COST OF GOODS SOLD', 'amount' => null, 'isHeading' => true],
        ];
        $appendAccounts($leftRows, $buckets['cost_of_goods_sold'] ?? []);
        $leftRows[] = ['label' => 'TOTAL COST OF GOODS SOLD', 'amount' => $totalCogs, 'isSubtotal' => true];

        $leftRows[] = ['label' => 'OPERATING EXPENSE', 'amount' => null, 'isHeading' => true];
        $appendAccounts($leftRows, $buckets['operating_expense'] ?? []);
        $leftRows[] = ['label' => 'TOTAL OPERATING EXPENSE', 'amount' => $totalOpExpense, 'isSubtotal' => true];

        $leftRows[] = ['label' => 'NON OPERATING EXPENSE', 'amount' => null, 'isHeading' => true];
        $appendAccounts($leftRows, $buckets['non_operating_expense'] ?? []);
        $leftRows[] = ['label' => 'TOTAL NON OPERATING EXPENSE', 'amount' => $totalNonOpExpense, 'isSubtotal' => true];

        $leftRows[] = ['label' => 'NET PROFIT/LOSS', 'amount' => $netProfitLoss, 'isTotal' => true];

        // Right Side: Income
        $rightRows = [
            ['label' => 'OPERATING INCOME', 'amount' => null, 'isHeading' => true],
        ];
        $appendAccounts($rightRows, $buckets['operating_income'] ?? []);
        $rightRows[] = ['label' => 'TOTAL OPERATING INCOME', 'amount' => $totalOpIncome, 'isSubtotal' => true];
        $rightRows[] = ['label' => 'CLOSING STOCK', 'amount' => $closingStock];
        $rightRows[] = ['label' => 'NON OPERATING INCOME', 'amount' => null, 'isHeading' => true];
        $appendAccounts($rightRows, $buckets['non_operating_income'] ?? []);
        $rightRows[] = ['label' => 'TOTAL NON OPERATING INCOME', 'amount' => $totalNonOpIncome, 'isSubtotal' => true];

        $chart = $this->buildChart($pnlDataset, $startDate, $endDate);

        $displayPeriod = 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y');

        return [
            'id'              => 'r3',
            'type'            => 'horizontal_t',
            'report_name'     => 'Horizontal Profit and Loss',
            'title'           => 'Horizontal Profit and Loss',
            'module'          => 'BUSINESS OVERVIEW',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'start_date'      => $startDate->format('Y-m-d'),
            'end_date'        => $endDate->format('Y-m-d'),
            'display_period'  => $displayPeriod,
            'periodLabel'     => $displayPeriod,
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $currencySymbol,
            'leftHeader'      => 'Expense',
            'rightHeader'     => 'Income',
            'leftRows'        => $leftRows,
            'rightRows'       => $rightRows,
            'leftTotal'       => $leftTotal,
            'rightTotal'      => $rightTotal,
            'summary'         => [
                'opening_stock'             => $openingStock,
                'purchases'                 => $purchases,
                'vendor_credits'            => $vendorCredits,
                'inventory_adjustment'      => $inventoryAdjustment,
                'cost_of_goods_sold'        => $totalCogs,
                'operating_expense'         => $totalOpExpense,
                'non_operating_expense'     => $totalNonOpExpense,
                'operating_income'          => $totalOpIncome,
                'closing_stock'             => $closingStock,
                'non_operating_income'      => $totalNonOpIncome,
                'net_profit_loss'           => $netProfitLoss,
                'left_total'                => $leftTotal,
                'right_total'               => $rightTotal,
            ],
            'chart'           => $chart,
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function buildChart(array $pnlDataset, Carbon $startDate, Carbon $endDate): array
    {
        $days = $startDate->diffInDays($endDate) + 1;
        $series = [];
        $cursor = $startDate->copy();

        if ($days <= 14) {
            while ($cursor->lte($endDate)) {
                $res = $this->helper->slicePnlBreakdown($pnlDataset, $cursor, $cursor);
                $series[] = ['label' => $cursor->format('d M'), 'value' => $res['totals']['net_profit_loss']];
                $cursor->addDay();
            }
        } elseif ($days <= 62) {
            while ($cursor->lte($endDate)) {
                $sliceEnd = $cursor->copy()->addDays(6);
                if ($sliceEnd->gt($endDate)) {
                    $sliceEnd = $endDate->copy();
                }
                $res = $this->helper->slicePnlBreakdown($pnlDataset, $cursor, $sliceEnd);
                $series[] = ['label' => $cursor->format('d M') . ' - ' . $sliceEnd->format('d M'), 'value' => $res['totals']['net_profit_loss']];
                $cursor = $sliceEnd->copy()->addDay();
            }
        } else {
            while ($cursor->lte($endDate)) {
                $sliceEnd = $cursor->copy()->endOfMonth();
                if ($sliceEnd->gt($endDate)) {
                    $sliceEnd = $endDate->copy();
                }
                $res = $this->helper->slicePnlBreakdown($pnlDataset, $cursor, $sliceEnd);
                $series[] = ['label' => $cursor->format('M Y'), 'value' => $res['totals']['net_profit_loss']];
                $cursor = $sliceEnd->copy()->addDay();
            }
        }

        return $series;
    }
}

<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsBill;
use App\Models\AccountsInvoice;
use App\Models\AccountsRecurringBill;
use App\Models\AccountsRecurringExpense;
use App\Models\AccountsRecurringInvoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CashFlowReportService
{
    /**
     * Build Cash Flow Statement (Indirect Method, `r4`).
     */
    public function buildCashFlowStatement(
        array $pnlBreakdown,
        array $openingSnapshot,
        array $closingSnapshot,
        Carbon $startDate,
        Carbon $endDate,
        string $companyName,
        string $baseCurrency,
        string $currencySymbol,
        string $basis,
        string $dateRangeKey
    ): array {
        $openTotals = $openingSnapshot['totals'];
        $closeTotals = $closingSnapshot['totals'];

        $beginningCash = round((float) $openTotals['cash_and_equivalents'], 2);
        $netIncome = round((float) ($pnlBreakdown['totals']['net_profit_loss'] ?? 0.0), 2);

        // Non-cash adjustments (Depreciation + working capital deltas)
        $depreciation = 0.0;
        foreach (($pnlBreakdown['buckets']['operating_expense'] ?? []) as $acc => $amt) {
            $norm = strtolower((string) $acc);
            if (str_contains($norm, 'depreciation') || str_contains($norm, 'amorti')) {
                $depreciation += (float) $amt;
            }
        }
        $depreciation = round($depreciation, 2);

        $arDelta = round((float) $openTotals['accounts_receivable'] - (float) $closeTotals['accounts_receivable'], 2);
        $otherCurrAssetDelta = round((float) $openTotals['other_current_assets'] - (float) $closeTotals['other_current_assets'], 2);
        $apDelta = round((float) $closeTotals['accounts_payable'] - (float) $openTotals['accounts_payable'], 2);
        $otherCurrLiabDelta = round((float) $closeTotals['other_current_liabilities'] - (float) $openTotals['other_current_liabilities'], 2);

        $nonCashAdjustments = [
            ['label' => 'Depreciation & Amortization', 'amount' => $depreciation],
            ['label' => 'Changes in Accounts Receivable', 'amount' => $arDelta],
            ['label' => 'Changes in Other Current Assets', 'amount' => $otherCurrAssetDelta],
            ['label' => 'Changes in Accounts Payable', 'amount' => $apDelta],
            ['label' => 'Changes in Other Current Liabilities', 'amount' => $otherCurrLiabDelta],
        ];
        $nonCashTotal = round(array_sum(array_column($nonCashAdjustments, 'amount')), 2);
        $operatingCashFlow = round($netIncome + $nonCashTotal, 2);

        // Investing Activities: negative change in Fixed / Non-Current / Other Assets
        $fixedAssetChange = round((float) $openTotals['fixed_assets'] - (float) $closeTotals['fixed_assets'], 2);
        $nonCurrAssetChange = round((float) $openTotals['non_current_assets'] - (float) $closeTotals['non_current_assets'], 2);
        $otherAssetChange = round((float) $openTotals['other_assets'] - (float) $closeTotals['other_assets'], 2);
        $investingCashFlow = round($fixedAssetChange + $nonCurrAssetChange + $otherAssetChange, 2);

        // Financing Activities: change in Non-Current Liabilities, Other Liabilities, and Equity (excluding Current Year Earnings)
        $longTermLiabChange = round((float) $closeTotals['non_current_liabilities'] - (float) $openTotals['non_current_liabilities'], 2);
        $otherLiabChange = round((float) $closeTotals['other_liabilities'] - (float) $openTotals['other_liabilities'], 2);
        $openEquityExclCy = (float) $openTotals['equities'] - (float) ($openingSnapshot['buckets']['equity']['Current Year Earnings'] ?? 0.0);
        $closeEquityExclCy = (float) $closeTotals['equities'] - (float) ($closingSnapshot['buckets']['equity']['Current Year Earnings'] ?? 0.0);
        $equityChange = round($closeEquityExclCy - $openEquityExclCy, 2);
        $financingCashFlow = round($longTermLiabChange + $otherLiabChange + $equityChange, 2);

        $netChangeInCash = round($operatingCashFlow + $investingCashFlow + $financingCashFlow, 2);
        $endingCash = round($beginningCash + $netChangeInCash, 2);

        $flatRows = [
            ['label' => 'Beginning Cash Balance', 'amount' => $beginningCash, 'indent' => 0, 'isHeading' => true],
            ['label' => 'Cash Flow from Operating Activities', 'amount' => null, 'indent' => 0, 'isHeading' => true],
            ['label' => 'Net Income', 'amount' => $netIncome, 'indent' => 1, 'isLink' => true],
            ['label' => 'Non-cash adjustments', 'amount' => null, 'indent' => 1, 'isHeading' => true],
        ];

        foreach ($nonCashAdjustments as $adj) {
            if ($adj['amount'] != 0.0) {
                $flatRows[] = ['label' => $adj['label'], 'amount' => $adj['amount'], 'indent' => 2];
            }
        }

        $flatRows[] = ['label' => 'Non-cash adjustments Total', 'amount' => $nonCashTotal, 'indent' => 1, 'isHeading' => true];
        $flatRows[] = ['label' => 'Net cash provided by Operating Activities', 'amount' => $operatingCashFlow, 'indent' => 0, 'isTotal' => true];

        $flatRows[] = ['label' => 'Cash Flow from Investing Activities', 'amount' => null, 'indent' => 0, 'isHeading' => true];
        if ($fixedAssetChange != 0.0) {
            $flatRows[] = ['label' => 'Fixed Assets', 'amount' => $fixedAssetChange, 'indent' => 1];
        }
        if ($nonCurrAssetChange != 0.0) {
            $flatRows[] = ['label' => 'Non Current Assets', 'amount' => $nonCurrAssetChange, 'indent' => 1];
        }
        if ($otherAssetChange != 0.0) {
            $flatRows[] = ['label' => 'Other Assets', 'amount' => $otherAssetChange, 'indent' => 1];
        }
        $flatRows[] = ['label' => 'Net cash provided by Investing Activities', 'amount' => $investingCashFlow, 'indent' => 0, 'isTotal' => true];

        $flatRows[] = ['label' => 'Cash Flow from Financing Activities', 'amount' => null, 'indent' => 0, 'isHeading' => true];
        if ($longTermLiabChange != 0.0) {
            $flatRows[] = ['label' => 'Long Term Liabilities', 'amount' => $longTermLiabChange, 'indent' => 1];
        }
        if ($otherLiabChange != 0.0) {
            $flatRows[] = ['label' => 'Other Liabilities', 'amount' => $otherLiabChange, 'indent' => 1];
        }
        if ($equityChange != 0.0) {
            $flatRows[] = ['label' => 'Equities', 'amount' => $equityChange, 'indent' => 1];
        }
        $flatRows[] = ['label' => 'Net cash provided by Financing Activities', 'amount' => $financingCashFlow, 'indent' => 0, 'isTotal' => true];

        $flatRows[] = ['label' => 'Net Change in cash', 'amount' => $netChangeInCash, 'indent' => 0, 'isHeading' => true];
        $flatRows[] = ['label' => 'Ending Cash Balance', 'amount' => $endingCash, 'indent' => 0, 'isGrandTotal' => true];

        return [
            'id'              => 'r4',
            'type'            => 'vertical_statement',
            'report_name'     => 'Cash Flow Statement',
            'title'           => 'Cash Flow Statement',
            'module'          => 'BUSINESS OVERVIEW',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'start_date'      => $startDate->format('Y-m-d'),
            'end_date'        => $endDate->format('Y-m-d'),
            'display_period'  => 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y'),
            'periodLabel'     => 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $currencySymbol,
            'columns'         => [
                ['key' => 'account', 'label' => 'ACCOUNT'],
                ['key' => 'total', 'label' => 'TOTAL'],
            ],
            'summary'         => [
                'beginning_cash'      => $beginningCash,
                'operating_cash_flow' => $operatingCashFlow,
                'investing_cash_flow' => $investingCashFlow,
                'financing_cash_flow' => $financingCashFlow,
                'net_change_in_cash'  => $netChangeInCash,
                'ending_cash'         => $endingCash,
            ],
            'flatRows'        => $flatRows,
            'rows'            => $flatRows,
            'chart'           => [
                ['label' => 'Operating', 'value' => $operatingCashFlow],
                ['label' => 'Investing', 'value' => $investingCashFlow],
                ['label' => 'Financing', 'value' => $financingCashFlow],
                ['label' => 'Net Change', 'value' => $netChangeInCash],
            ],
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    /**
     * Build Cash Flow Forecasting (`r9`).
     */
    public function buildCashFlowForecasting(
        ?int $companyId,
        float $beginningCash,
        Carbon $startDate,
        Carbon $endDate,
        string $interval,
        string $forecastPeriodKey,
        string $companyName,
        string $baseCurrency,
        string $currencySymbol
    ): array {
        $buckets = $this->buildPeriodBuckets($startDate, $endDate, $interval);
        $periodLabels = array_column($buckets, 'label');
        $count = count($buckets);

        $inflows = array_fill(0, $count, 0.0);
        $outflows = array_fill(0, $count, 0.0);

        $startStr = $startDate->format('Y-m-d');
        $endStr = $endDate->format('Y-m-d');

        // 1. Open Invoices due in forecast window
        if (Schema::hasTable('accounts_invoices')) {
            $openInvoices = AccountsInvoice::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'paid'])
                ->where('balance_due', '>', 0)
                ->whereDate(DB::raw('COALESCE(due_date, invoice_date)'), '>=', $startStr)
                ->whereDate(DB::raw('COALESCE(due_date, invoice_date)'), '<=', $endStr)
                ->get();

            foreach ($openInvoices as $inv) {
                $targetDate = Carbon::parse($inv->due_date ?: $inv->invoice_date);
                $idx = $this->findBucketIndex($buckets, $targetDate);
                if ($idx !== null) {
                    $inflows[$idx] += (float) $inv->balance_due;
                }
            }
        }

        // 2. Active Recurring Invoices projected across buckets
        if (Schema::hasTable('accounts_recurring_invoices')) {
            $recInvoices = AccountsRecurringInvoice::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereRaw('LOWER(status) = ?', ['active'])
                ->get();

            foreach ($recInvoices as $rec) {
                $this->projectRecurringAmount(
                    $buckets,
                    $inflows,
                    (float) $rec->total,
                    (string) ($rec->repeat_every ?: 'month'),
                    $rec->next_invoice_date ? Carbon::parse($rec->next_invoice_date) : $startDate->copy(),
                    $rec->end_date ? Carbon::parse($rec->end_date) : null
                );
            }
        }

        // 3. Open Bills due in forecast window
        if (Schema::hasTable('accounts_bills')) {
            $openBills = AccountsBill::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'paid'])
                ->where('balance_due', '>', 0)
                ->whereDate(DB::raw('COALESCE(due_date, bill_date)'), '>=', $startStr)
                ->whereDate(DB::raw('COALESCE(due_date, bill_date)'), '<=', $endStr)
                ->get();

            foreach ($openBills as $bill) {
                $targetDate = Carbon::parse($bill->due_date ?: $bill->bill_date);
                $idx = $this->findBucketIndex($buckets, $targetDate);
                if ($idx !== null) {
                    $outflows[$idx] += (float) $bill->balance_due;
                }
            }
        }

        // 4. Active Recurring Bills & Recurring Expenses
        if (Schema::hasTable('accounts_recurring_bills')) {
            $recBills = AccountsRecurringBill::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereRaw('LOWER(status) = ?', ['active'])
                ->get();

            foreach ($recBills as $rec) {
                $this->projectRecurringAmount(
                    $buckets,
                    $outflows,
                    (float) $rec->total,
                    (string) ($rec->repeat_every ?: 'month'),
                    $rec->next_bill_date ? Carbon::parse($rec->next_bill_date) : $startDate->copy(),
                    $rec->end_date ? Carbon::parse($rec->end_date) : null
                );
            }
        }

        if (Schema::hasTable('accounts_recurring_expenses')) {
            $recExpenses = AccountsRecurringExpense::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereRaw('LOWER(status) = ?', ['active'])
                ->get();

            foreach ($recExpenses as $rec) {
                $this->projectRecurringAmount(
                    $buckets,
                    $outflows,
                    (float) $rec->amount,
                    (string) ($rec->repeat_every ?: 'month'),
                    $rec->next_expense_date ? Carbon::parse($rec->next_expense_date) : $startDate->copy(),
                    $rec->end_date ? Carbon::parse($rec->end_date) : null
                );
            }
        }

        $beginningSeries = [];
        $netOperatingSeries = [];
        $assumptionSeries = array_fill(0, $count, 0.0);
        $investingSeries = array_fill(0, $count, 0.0);
        $financingSeries = array_fill(0, $count, 0.0);
        $netChangeSeries = [];
        $endingSeries = [];

        $runningCash = round($beginningCash, 2);
        for ($i = 0; $i < $count; $i++) {
            $in = round($inflows[$i], 2);
            $out = round($outflows[$i], 2);
            $netOp = round($in - $out, 2);
            $netChange = $netOp;
            $ending = round($runningCash + $netChange, 2);

            $beginningSeries[] = $runningCash;
            $netOperatingSeries[] = $netOp;
            $netChangeSeries[] = $netChange;
            $endingSeries[] = $ending;

            $runningCash = $ending;
        }

        $totalMoneyIn = round(array_sum($inflows), 2);
        $totalMoneyOut = round(array_sum($outflows), 2);
        $endingProjected = $count > 0 ? $endingSeries[$count - 1] : round($beginningCash, 2);

        $rows = [
            ['label' => '1 Beginning Cash Balance', 'values' => $beginningSeries, 'isHighlight' => true],
            ['label' => 'A. Cash Flow from Operating Activities', 'values' => null, 'isHeading' => true],
            ['label' => 'Net Income', 'values' => $netOperatingSeries],
            ['label' => 'Cash flow Assumption Adjustment', 'values' => $assumptionSeries],
            ['label' => 'Net cash provided by Operating Activities', 'values' => $netOperatingSeries, 'isSubtotal' => true],
            ['label' => 'B. Cash Flow from Investing Activities', 'values' => null, 'isHeading' => true],
            ['label' => 'Net cash provided by Investing Activities', 'values' => $investingSeries, 'isSubtotal' => true],
            ['label' => 'C. Cash Flow from Financing Activities', 'values' => null, 'isHeading' => true],
            ['label' => 'Net cash provided by Financing Activities', 'values' => $financingSeries, 'isSubtotal' => true],
            ['label' => '2 Net Change in cash (A) + (B) + (C)', 'values' => $netChangeSeries, 'isHighlight' => true],
            ['label' => 'Ending Cash Balance 1 + 2', 'values' => $endingSeries, 'isGrandTotal' => true],
        ];

        $chart = [];
        for ($i = 0; $i < $count; $i++) {
            $chart[] = ['label' => $periodLabels[$i], 'value' => $endingSeries[$i]];
        }

        $fmtMoney = fn (float $v): string => $currencySymbol . number_format($v, 2);

        return [
            'id'              => 'r9',
            'type'            => 'forecast',
            'report_name'     => 'Cash Flow Forecasting',
            'title'           => 'Cash Flow Forecasting',
            'module'          => 'BUSINESS OVERVIEW',
            'company_name'    => $companyName,
            'forecast_period' => $forecastPeriodKey,
            'interval'        => $interval,
            'start_date'      => $startDate->format('Y-m-d'),
            'end_date'        => $endDate->format('Y-m-d'),
            'display_period'  => 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y'),
            'periodLabel'     => 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $currencySymbol,
            'accountHeader'   => 'ACCOUNT',
            'hideTotal'       => true,
            'summaryStats'    => [
                ['label' => 'TOTAL MONEY IN', 'value' => $fmtMoney($totalMoneyIn), 'color' => 'green'],
                ['label' => 'TOTAL MONEY OUT', 'value' => $fmtMoney($totalMoneyOut), 'color' => 'blue'],
                ['label' => 'BEGINNING ACTUAL BALANCE', 'value' => $fmtMoney($beginningCash)],
                ['label' => 'ENDING PROJECTED BALANCE', 'value' => $fmtMoney($endingProjected)],
            ],
            'summary'         => [
                'total_money_in'            => $totalMoneyIn,
                'total_money_out'           => $totalMoneyOut,
                'beginning_actual_balance'  => round($beginningCash, 2),
                'ending_projected_balance'  => $endingProjected,
            ],
            'periods'         => $periodLabels,
            'rows'            => $rows,
            'chart'           => $chart,
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function buildPeriodBuckets(Carbon $startDate, Carbon $endDate, string $interval): array
    {
        $buckets = [];
        $cursor = $startDate->copy();

        if ($interval === 'weekly') {
            while ($cursor->lte($endDate)) {
                $sliceEnd = $cursor->copy()->addDays(6);
                if ($sliceEnd->gt($endDate)) {
                    $sliceEnd = $endDate->copy();
                }
                $buckets[] = [
                    'start' => $cursor->copy(),
                    'end'   => $sliceEnd,
                    'label' => strtoupper($cursor->format('d M')),
                ];
                $cursor = $sliceEnd->copy()->addDay();
            }
        } else {
            while ($cursor->lte($endDate)) {
                $sliceEnd = $cursor->copy()->endOfMonth();
                if ($sliceEnd->gt($endDate)) {
                    $sliceEnd = $endDate->copy();
                }
                $buckets[] = [
                    'start' => $cursor->copy(),
                    'end'   => $sliceEnd,
                    'label' => strtoupper($cursor->format('M Y')),
                ];
                $cursor = $sliceEnd->copy()->addDay();
            }
        }

        return $buckets;
    }

    private function findBucketIndex(array $buckets, Carbon $date): ?int
    {
        foreach ($buckets as $idx => $b) {
            if ($date->betweenIncluded($b['start'], $b['end'])) {
                return $idx;
            }
        }
        return null;
    }

    private function projectRecurringAmount(
        array $buckets,
        array &$targetSeries,
        float $amount,
        string $repeatEvery,
        Carbon $nextDate,
        ?Carbon $endDate
    ): void {
        if ($amount <= 0 || empty($buckets)) {
            return;
        }

        $windowStart = $buckets[0]['start'];
        $windowEnd = $buckets[count($buckets) - 1]['end'];
        $cursor = $nextDate->copy();
        $norm = strtolower(trim($repeatEvery));

        $step = function (Carbon $d) use ($norm): Carbon {
            if (str_contains($norm, 'week')) {
                return $d->addWeek();
            }
            if (str_contains($norm, 'quarter')) {
                return $d->addMonthsNoOverflow(3);
            }
            if (str_contains($norm, 'year')) {
                return $d->addYear();
            }
            return $d->addMonthNoOverflow();
        };

        $guard = 0;
        while ($cursor->lt($windowStart) && $guard < 120) {
            $cursor = $step($cursor);
            $guard++;
        }

        while ($cursor->lte($windowEnd) && $guard < 240) {
            if ($endDate && $cursor->gt($endDate)) {
                break;
            }
            $idx = $this->findBucketIndex($buckets, $cursor);
            if ($idx !== null) {
                $targetSeries[$idx] += $amount;
            }
            $cursor = $step($cursor);
            $guard++;
        }
    }
}

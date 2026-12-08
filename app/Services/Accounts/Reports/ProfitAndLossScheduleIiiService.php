<?php

namespace App\Services\Accounts\Reports;

use Carbon\Carbon;

class ProfitAndLossScheduleIiiService
{
    private const EMPLOYEE_BENEFIT_KEYWORDS = ['salary', 'salaries', 'wages', 'payroll', 'employee', 'bonus', 'gratuity', 'pf', 'esi', 'staff'];
    private const FINANCE_COST_KEYWORDS = ['interest expense', 'bank fees', 'bank charges', 'finance cost', 'loan interest', 'credit card charges'];
    private const DEPRECIATION_KEYWORDS = ['depreciation', 'amortisation', 'amortization'];
    private const CURRENT_TAX_KEYWORDS = ['current tax', 'income tax', 'provision for tax', 'corporate tax'];
    private const DEFERRED_TAX_KEYWORDS = ['deferred tax'];
    private const EXCEPTIONAL_KEYWORDS = ['exceptional'];
    private const EXTRAORDINARY_KEYWORDS = ['extraordinary'];

    /**
     * Build Profit and Loss (Schedule III) report payload matching frontend `r2` structure.
     */
    public function build(
        array $currentBreakdown,
        ?array $previousBreakdown,
        Carbon $startDate,
        Carbon $endDate,
        ?Carbon $prevStart,
        ?Carbon $prevEnd,
        string $companyName,
        string $baseCurrency,
        string $currencySymbol,
        string $basis,
        string $dateRangeKey,
        string $compareWith,
        array $chart = []
    ): array {
        $curr = $this->mapBucketsToScheduleIii($currentBreakdown);
        $prev = $previousBreakdown ? $this->mapBucketsToScheduleIii($previousBreakdown) : null;

        $currColLabel = strtoupper($startDate->format('M Y'));
        $prevColLabel = $prevStart ? strtoupper($prevStart->format('M Y')) : 'PREVIOUS';
        $comparisonPeriod = ($prevStart && $prevEnd)
            ? 'From ' . $prevStart->format('d/m/Y') . ' to ' . $prevEnd->format('d/m/Y')
            : null;

        $row = function (
            string $label,
            string $key,
            array $flags = [],
            string $note = ''
        ) use ($curr, $prev): array {
            $currVal = array_key_exists($key, $curr) ? round((float) $curr[$key], 2) : null;
            $prevVal = ($prev !== null && array_key_exists($key, $prev)) ? round((float) $prev[$key], 2) : 0.0;

            if ($key === '') {
                $currVal = 0.0;
                $prevVal = 0.0;
            }

            return array_merge([
                'label'    => $label,
                'note'     => $note,
                'current'  => $currVal,
                'previous' => $prevVal,
            ], $flags);
        };

        $rows = [
            $row('I. Revenue from operations', 'revenue_from_operations', ['isSection' => true]),
            $row('II. Other Income', 'other_income', ['isSection' => true]),
            $row('III. Total Revenue (I + II)', 'total_revenue', ['isTotal' => true]),
            $row('IV. Expenses', 'expenses_heading', ['isHeading' => true]),
            $row('1. Cost of materials consumed', 'cost_of_materials', ['indent' => true]),
            $row('2. Purchases of stock in trade', 'purchases_of_stock', ['indent' => true]),
            $row('3. Changes in Inventories of finished goods work-in-progress and Stock-in-trade', 'changes_in_inventories', ['indent' => true]),
            $row('4. Employee benefits expense', 'employee_benefits', ['indent' => true]),
            $row('5. Finance Costs', 'finance_costs', ['indent' => true]),
            $row('6. Depreciation And Amortization Expense', 'depreciation', ['indent' => true]),
            $row('7. Other Expenses', 'other_expenses', ['indent' => true]),
            $row('V. Profit before exceptional and extraordinary items and tax (III - IV)', 'profit_before_exceptional', ['isTotal' => true]),
            $row('VI. Exceptional Items', 'exceptional_items'),
            $row('VII. Profit before extraordinary items and tax (V-VI)', 'profit_before_extraordinary', ['isTotal' => true]),
            $row('VIII. Extraordinary Items', 'extraordinary_items'),
            $row('IX. Profit before tax (VII - VIII)', 'profit_before_tax', ['isTotal' => true]),
            $row('X. Tax Expense', 'tax_heading', ['isHeading' => true]),
            $row('1. Current tax', 'current_tax', ['indent' => true]),
            $row('2. Deferred tax', 'deferred_tax', ['indent' => true]),
            $row('XI. Profit (Loss) for the period from continuing operations (IX - X)', 'profit_continuing', ['isTotal' => true]),
            $row('XII. Profit (Loss) from discontinuing operations', 'discontinuing_profit'),
            $row('XIII. Tax expense of discontinuing operations', 'discontinuing_tax'),
            $row('XIV. Profit (Loss) from Discontinuing operations (after tax) (XII - XIII)', 'discontinuing_net', ['isTotal' => true]),
            $row('XV. Profit (Loss) for the period (XI + XIV)', 'net_profit_period', ['isGrandTotal' => true]),
        ];

        return [
            'id'                => 'r2',
            'type'              => 'schedule_iii',
            'report_name'       => 'Profit and Loss (Schedule III)',
            'title'             => 'Profit and Loss (Schedule III)',
            'subtitle'          => 'Statement of Profit and Loss as per Schedule III of the Companies Act',
            'module'            => 'BUSINESS OVERVIEW',
            'company_name'      => $companyName,
            'basis'             => $basis,
            'date_range'        => $dateRangeKey,
            'start_date'        => $startDate->format('Y-m-d'),
            'end_date'          => $endDate->format('Y-m-d'),
            'display_period'    => 'From ' . $startDate->format('d/m/Y') . ' to ' . $endDate->format('d/m/Y'),
            'periodLabel'       => 'From ' . $startDate->format('d/m/Y') . ' to ' . $endDate->format('d/m/Y'),
            'compare_with'      => $compareWith,
            'comparison_period' => $comparisonPeriod,
            'base_currency'     => $baseCurrency,
            'currency_symbol'   => $currencySymbol,
            'columns'           => ['PARTICULARS', 'NOTE NO.', $currColLabel, $prevColLabel],
            'rows'              => $rows,
            'summary'           => $curr,
            'previous_summary'  => $prev,
            'chart'             => $chart,
            'footer_note'       => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function mapBucketsToScheduleIii(array $breakdown): array
    {
        $buckets = $breakdown['buckets'] ?? [];
        $totals = $breakdown['totals'] ?? [];

        $revenueFromOps = (float) ($totals['operating_income'] ?? 0);
        $otherIncome = (float) ($totals['non_operating_income'] ?? 0);
        $totalRevenue = $revenueFromOps + $otherIncome;

        $costOfMaterials = 0.0;
        $purchasesOfStock = 0.0;
        $changesInInv = 0.0;
        foreach (($buckets['cost_of_goods_sold'] ?? []) as $acc => $amt) {
            $norm = strtolower((string) $acc);
            if (str_contains($norm, 'purchase')) {
                $purchasesOfStock += (float) $amt;
            } elseif (str_contains($norm, 'inventory') || str_contains($norm, 'stock')) {
                $changesInInv += (float) $amt;
            } else {
                $costOfMaterials += (float) $amt;
            }
        }

        $employeeBenefits = 0.0;
        $financeCosts = 0.0;
        $depreciation = 0.0;
        $otherExpenses = 0.0;
        $exceptional = 0.0;
        $extraordinary = 0.0;
        $currentTax = 0.0;
        $deferredTax = 0.0;

        $expenseBuckets = array_merge(
            $buckets['operating_expense'] ?? [],
            $buckets['non_operating_expense'] ?? []
        );

        foreach ($expenseBuckets as $acc => $amt) {
            $norm = strtolower((string) $acc);
            $val = (float) $amt;

            if ($this->matchesAny($norm, self::EXCEPTIONAL_KEYWORDS)) {
                $exceptional += $val;
            } elseif ($this->matchesAny($norm, self::EXTRAORDINARY_KEYWORDS)) {
                $extraordinary += $val;
            } elseif ($this->matchesAny($norm, self::DEFERRED_TAX_KEYWORDS)) {
                $deferredTax += $val;
            } elseif ($this->matchesAny($norm, self::CURRENT_TAX_KEYWORDS)) {
                $currentTax += $val;
            } elseif ($this->matchesAny($norm, self::EMPLOYEE_BENEFIT_KEYWORDS)) {
                $employeeBenefits += $val;
            } elseif ($this->matchesAny($norm, self::FINANCE_COST_KEYWORDS)) {
                $financeCosts += $val;
            } elseif ($this->matchesAny($norm, self::DEPRECIATION_KEYWORDS)) {
                $depreciation += $val;
            } else {
                $otherExpenses += $val;
            }
        }

        $totalExpenses = $costOfMaterials + $purchasesOfStock + $changesInInv
            + $employeeBenefits + $financeCosts + $depreciation + $otherExpenses;

        $profitBeforeExceptional = $totalRevenue - $totalExpenses;
        $profitBeforeExtraordinary = $profitBeforeExceptional - $exceptional;
        $profitBeforeTax = $profitBeforeExtraordinary - $extraordinary;
        $totalTax = $currentTax + $deferredTax;
        $profitContinuing = $profitBeforeTax - $totalTax;
        $discontinuingProfit = 0.0;
        $discontinuingTax = 0.0;
        $discontinuingNet = $discontinuingProfit - $discontinuingTax;
        $netProfitPeriod = $profitContinuing + $discontinuingNet;

        return [
            'revenue_from_operations'     => round($revenueFromOps, 2),
            'other_income'                => round($otherIncome, 2),
            'total_revenue'               => round($totalRevenue, 2),
            'expenses_heading'            => 0.0,
            'cost_of_materials'           => round($costOfMaterials, 2),
            'purchases_of_stock'          => round($purchasesOfStock, 2),
            'changes_in_inventories'      => round($changesInInv, 2),
            'employee_benefits'           => round($employeeBenefits, 2),
            'finance_costs'               => round($financeCosts, 2),
            'depreciation'                => round($depreciation, 2),
            'other_expenses'              => round($otherExpenses, 2),
            'profit_before_exceptional'   => round($profitBeforeExceptional, 2),
            'exceptional_items'           => round($exceptional, 2),
            'profit_before_extraordinary' => round($profitBeforeExtraordinary, 2),
            'extraordinary_items'         => round($extraordinary, 2),
            'profit_before_tax'           => round($profitBeforeTax, 2),
            'tax_heading'                 => 0.0,
            'current_tax'                 => round($currentTax, 2),
            'deferred_tax'                => round($deferredTax, 2),
            'profit_continuing'           => round($profitContinuing, 2),
            'discontinuing_profit'        => round($discontinuingProfit, 2),
            'discontinuing_tax'           => round($discontinuingTax, 2),
            'discontinuing_net'           => round($discontinuingNet, 2),
            'net_profit_period'           => round($netProfitPeriod, 2),
        ];
    }

    private function matchesAny(string $haystack, array $keywords): bool
    {
        foreach ($keywords as $kw) {
            if (str_contains($haystack, $kw)) {
                return true;
            }
        }
        return false;
    }
}

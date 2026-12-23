<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBudget;
use App\Models\Company;
use App\Services\Accounts\LedgerPostingService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BudgetReportApiController extends ApiController
{
    private const PNL_SECTIONS = [
        'income'       => 'Income',
        'otherIncome'  => 'Other Income',
        'cogs'         => 'Cost of Goods Sold',
        'expense'      => 'Expense',
        'otherExpense' => 'Other Expense',
    ];

    private const BS_SECTIONS = [
        'asset'     => 'Assets',
        'liability' => 'Liabilities',
        'equity'    => 'Equity',
    ];

    private const PERIOD_MAP = [
        'monthly'     => 'Monthly',
        'quarterly'   => 'Quarterly',
        'half_yearly' => 'Half-Yearly',
        'yearly'      => 'Yearly',
    ];

    public function __construct(private readonly LedgerPostingService $ledgerService)
    {
    }

    /**
     * Dropdown filter options for Budgets reports (list of created budgets, fiscal years, basis).
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $budgets = AccountsBudget::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (AccountsBudget $b) => [
                'id'                    => $b->id,
                'name'                  => $b->name,
                'fiscal_year'           => $b->fiscal_year,
                'budget_period'         => $b->budget_period,
                'period_label'          => self::PERIOD_MAP[$b->budget_period] ?? 'Monthly',
                'start_date'            => $b->start_date?->toDateString(),
                'end_date'              => $b->end_date?->toDateString(),
                'include_balance_sheet' => (bool) $b->include_balance_sheet,
                'currency_code'         => $b->currency_code ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
            ])
            ->values();

        return $this->success([
            'budgets'              => $budgets,
            'report_basis_options' => [
                ['value' => 'accrual', 'label' => 'Accrual'],
                ['value' => 'cash',    'label' => 'Cash'],
            ],
            'periods' => array_values(self::PERIOD_MAP),
        ]);
    }

    /**
     * Generate the Budget Vs Actuals report (r71).
     */
    public function budgetVsActuals(Request $request): JsonResponse
    {
        $request->validate([
            'budget_id'         => 'nullable|integer',
            'date_from'         => 'nullable|date',
            'date_to'           => 'nullable|date|after_or_equal:date_from',
            'start_date'        => 'nullable|date',
            'end_date'          => 'nullable|date',
            'report_basis'      => 'nullable|in:accrual,cash,Accrual,Cash',
            'basis'             => 'nullable|in:accrual,cash,Accrual,Cash',
            'include_zero_rows' => 'nullable|boolean',
            'search'            => 'nullable|string|max:150',
        ]);

        return $this->success($this->buildBudgetVsActualsReport($request));
    }

    /**
     * Export Budget Vs Actuals report as CSV (respects optional ?columns=...).
     */
    public function exportBudgetVsActuals(Request $request): StreamedResponse
    {
        $report = $this->buildBudgetVsActualsReport($request);

        $columnDefs = [
            'section'      => ['Section', fn ($r) => $r['section_label'] ?? ''],
            'account_name' => ['Account', fn ($r) => $r['account_name']],
            'account_code' => ['Account Code', fn ($r) => $r['account_code'] ?? ''],
            'budgeted'     => ['Budgeted', fn ($r) => $r['budgeted'] !== null ? number_format((float) $r['budgeted'], 2, '.', '') : ''],
            'actual'       => ['Actual', fn ($r) => $r['actual'] !== null ? number_format((float) $r['actual'], 2, '.', '') : ''],
            'variance'     => ['Variance', fn ($r) => $r['variance'] !== null ? number_format((float) $r['variance'], 2, '.', '') : ''],
            'variance_pct' => ['Variance %', fn ($r) => $r['variance_pct'] !== null ? number_format((float) $r['variance_pct'], 1, '.', '') . '%' : ''],
        ];

        $selectedKeys = array_keys($columnDefs);
        $columnsParam = $request->input('columns');
        if ($columnsParam !== null && trim((string) $columnsParam) !== '') {
            $requested = array_values(array_filter(
                array_map('trim', explode(',', (string) $columnsParam)),
                fn (string $k) => array_key_exists($k, $columnDefs)
            ));
            if (!empty($requested)) {
                $selectedKeys = $requested;
            }
        }

        $fileName = 'budget_vs_actuals_report_' . now()->format('Ymd_His') . '.csv';

        return response()->streamDownload(function () use ($report, $columnDefs, $selectedKeys) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_map(fn (string $k) => $columnDefs[$k][0], $selectedKeys));

            foreach ($report['rows'] as $row) {
                fputcsv($out, array_map(fn (string $k) => $columnDefs[$k][1]($row), $selectedKeys));
            }

            fclose($out);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function buildBudgetVsActualsReport(Request $request): array
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $companyName = $companyId
            ? (Company::find($companyId)?->company_name ?? config('app.name', 'Company'))
            : config('app.name', 'Company');

        $basisInput = strtolower((string) ($request->input('report_basis') ?? $request->input('basis', 'accrual')));
        $basis = $basisInput === 'cash' ? 'Cash' : 'Accrual';
        $includeZeroRows = filter_var($request->input('include_zero_rows', true), FILTER_VALIDATE_BOOLEAN);
        $search = strtolower(trim((string) $request->input('search', '')));

        // Resolve budget (explicit budget_id or latest created budget for this company)
        $budgetQuery = AccountsBudget::query()->with('lines');
        if ($companyId !== null) {
            $budgetQuery->where('company_id', $companyId);
        } else {
            $budgetQuery->whereNull('company_id');
        }
        if ($request->filled('budget_id')) {
            $budget = $budgetQuery->find((int) $request->input('budget_id'));
        } else {
            $budget = $budgetQuery->orderByDesc('start_date')->orderByDesc('id')->first();
        }

        if (!$budget) {
            $today = Carbon::today();
            return [
                'report' => [
                    'id'              => 'r71',
                    'name'            => 'Budget Vs Actuals',
                    'category'        => 'Budgets',
                    'budget_id'       => null,
                    'budget_name'     => null,
                    'fiscal_year'     => null,
                    'budget_period'   => null,
                    'basis'           => $basis,
                    'date_from'       => $today->copy()->startOfMonth()->toDateString(),
                    'date_to'         => $today->copy()->endOfMonth()->toDateString(),
                    'currency_code'   => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                ],
                'periods' => [],
                'summary' => [
                    'budgeted_income'     => 0.0,
                    'actual_income'       => 0.0,
                    'budgeted_expense'    => 0.0,
                    'actual_expense'      => 0.0,
                    'budgeted_net_profit' => 0.0,
                    'actual_net_profit'   => 0.0,
                    'net_profit_variance' => 0.0,
                    'account_count'       => 0,
                ],
                'rows'    => [],
                'message' => 'No budget found. Create a budget under Controls -> Budgets to compare against actuals.',
            ];
        }

        $budgetStart = $budget->start_date ? $budget->start_date->copy()->startOfDay() : Carbon::now()->startOfYear();
        $budgetEnd = $budget->end_date ? $budget->end_date->copy()->endOfDay() : Carbon::now()->endOfYear();

        $customFrom = $request->input('date_from') ?? $request->input('start_date');
        $customTo = $request->input('date_to') ?? $request->input('end_date');

        $startDate = $customFrom ? Carbon::parse($customFrom)->startOfDay() : $budgetStart->copy();
        $endDate = $customTo ? Carbon::parse($customTo)->endOfDay() : $budgetEnd->copy();

        $allPeriods = $this->generatePeriodWindows($budgetStart, $budgetEnd, (string) $budget->budget_period);
        // Keep periods overlapping the active filter window
        $activePeriods = array_values(array_filter(
            $allPeriods,
            fn (array $p) => $p['end']->gte($startDate) && $p['start']->lte($endDate)
        ));
        if (empty($activePeriods)) {
            $activePeriods = $allPeriods;
        }
        $periodLabels = array_column($activePeriods, 'label');

        // Load Chart of Accounts & Actual Ledger Postings
        $chartIndex = $this->ledgerService->loadChartOfAccounts($companyId);
        $postings = $this->ledgerService->collectPostings($companyId, $startDate, $endDate, $basis, $chartIndex);

        $sections = self::PNL_SECTIONS;
        if ($budget->include_balance_sheet) {
            $sections = array_merge($sections, self::BS_SECTIONS);
        }

        // Index actual amounts per account (total + per period)
        $actualsByKey = [];
        foreach ($postings as $p) {
            $sectionKey = $this->resolveSectionKey((string) $p['account_type'], (string) $p['account_category']);
            if (!array_key_exists($sectionKey, $sections)) {
                continue;
            }

            $accKey = $this->accountMapKey($p['account_id'] ? (int) $p['account_id'] : null, (string) $p['account']);
            if (!isset($actualsByKey[$accKey])) {
                $actualsByKey[$accKey] = [
                    'account_id'       => $p['account_id'] ? (int) $p['account_id'] : null,
                    'account_name'     => (string) $p['account'],
                    'account_code'     => $p['account_code'],
                    'account_type'     => (string) $p['account_type'],
                    'account_category' => (string) $p['account_category'],
                    'section_key'      => $sectionKey,
                    'total'            => 0.0,
                    'by_period'        => array_fill_keys($periodLabels, 0.0),
                ];
            }

            $isDebitNormal = in_array($sectionKey, ['cogs', 'expense', 'otherExpense', 'asset'], true);
            $net = $isDebitNormal
                ? ((float) $p['debit'] - (float) $p['credit'])
                : ((float) $p['credit'] - (float) $p['debit']);

            $actualsByKey[$accKey]['total'] += $net;

            $postDate = Carbon::parse($p['date'])->startOfDay();
            foreach ($activePeriods as $per) {
                if ($postDate->betweenIncluded($per['start'], $per['end'])) {
                    $actualsByKey[$accKey]['by_period'][$per['label']] += $net;
                    break;
                }
            }
        }

        // Index budget lines per account
        $budgetByKey = [];
        foreach ($budget->lines as $line) {
            $accKey = $this->accountMapKey($line->account_id ? (int) $line->account_id : null, (string) $line->account_name);
            $periodAmts = [];
            $sumBudget = 0.0;
            foreach ($periodLabels as $label) {
                $val = round((float) ($line->period_amounts[$label] ?? 0.0), 2);
                $periodAmts[$label] = $val;
                $sumBudget += $val;
            }

            $budgetByKey[$accKey] = [
                'account_id'       => $line->account_id ? (int) $line->account_id : null,
                'account_name'     => (string) $line->account_name,
                'account_code'     => $line->account?->account_code,
                'account_type'     => (string) $line->account_type,
                'account_category' => (string) $line->account_category,
                'section_key'      => (string) $line->section_key,
                'total'            => round($sumBudget, 2),
                'by_period'        => $periodAmts,
            ];
        }

        // Combine budget lines + any actual-only accounts inside active sections
        $allKeys = array_unique(array_merge(array_keys($budgetByKey), array_keys($actualsByKey)));
        $combinedBySection = [];
        foreach (array_keys($sections) as $sk) {
            $combinedBySection[$sk] = [];
        }

        foreach ($allKeys as $accKey) {
            $b = $budgetByKey[$accKey] ?? null;
            $a = $actualsByKey[$accKey] ?? null;
            $meta = $b ?? $a;
            $secKey = $meta['section_key'];
            if (!isset($combinedBySection[$secKey])) {
                continue;
            }

            $accountName = $meta['account_name'];
            if ($search !== '' && !str_contains(strtolower($accountName), $search) && !str_contains(strtolower((string) ($meta['account_code'] ?? '')), $search)) {
                continue;
            }

            $budgeted = round((float) ($b['total'] ?? 0.0), 2);
            $actual = round((float) ($a['total'] ?? 0.0), 2);
            if (!$includeZeroRows && $budgeted == 0.0 && $actual == 0.0) {
                continue;
            }

            $variance = round($actual - $budgeted, 2);
            $variancePct = $budgeted != 0.0
                ? round(($variance / abs($budgeted)) * 100, 1)
                : ($actual != 0.0 ? 100.0 : 0.0);

            $periodBreakdown = [];
            foreach ($periodLabels as $label) {
                $pBudget = round((float) ($b['by_period'][$label] ?? 0.0), 2);
                $pActual = round((float) ($a['by_period'][$label] ?? 0.0), 2);
                $pVar = round($pActual - $pBudget, 2);
                $periodBreakdown[$label] = [
                    'budgeted'     => $pBudget,
                    'actual'       => $pActual,
                    'variance'     => $pVar,
                    'variance_pct' => $pBudget != 0.0 ? round(($pVar / abs($pBudget)) * 100, 1) : ($pActual != 0.0 ? 100.0 : 0.0),
                ];
            }

            $combinedBySection[$secKey][] = [
                'section_key'      => $secKey,
                'section_label'    => $sections[$secKey],
                'account_id'       => $meta['account_id'],
                'account_code'     => $meta['account_code'],
                'account_name'     => $accountName,
                'account_type'     => $meta['account_type'],
                'account_category' => $meta['account_category'],
                'budgeted'         => $budgeted,
                'actual'           => $actual,
                'variance'         => $variance,
                'variance_pct'     => $variancePct,
                'periods'          => $periodBreakdown,
                'indent'           => true,
            ];
        }

        // Assemble structured rows with section headings, section totals, and P&L Net Profit summary
        $rows = [];
        $budgetIncome = 0.0;
        $actualIncome = 0.0;
        $budgetExpense = 0.0;
        $actualExpense = 0.0;
        $accountCount = 0;

        foreach ($sections as $secKey => $secLabel) {
            $secRows = $combinedBySection[$secKey] ?? [];
            usort($secRows, fn (array $x, array $y) => strcmp($x['account_name'], $y['account_name']));

            if (empty($secRows) && !$includeZeroRows) {
                continue;
            }

            $rows[] = [
                'section_key'   => $secKey,
                'section_label' => $secLabel,
                'account_name'  => $secLabel,
                'budgeted'      => null,
                'actual'        => null,
                'variance'      => null,
                'variance_pct'  => null,
                'isHeading'     => true,
            ];

            $secBudget = 0.0;
            $secActual = 0.0;
            foreach ($secRows as $sr) {
                $rows[] = $sr;
                $secBudget += $sr['budgeted'];
                $secActual += $sr['actual'];
                $accountCount++;
            }

            $secBudget = round($secBudget, 2);
            $secActual = round($secActual, 2);
            $secVar = round($secActual - $secBudget, 2);
            $secVarPct = $secBudget != 0.0 ? round(($secVar / abs($secBudget)) * 100, 1) : ($secActual != 0.0 ? 100.0 : 0.0);

            if (in_array($secKey, ['income', 'otherIncome'], true)) {
                $budgetIncome += $secBudget;
                $actualIncome += $secActual;
            } elseif (in_array($secKey, ['cogs', 'expense', 'otherExpense'], true)) {
                $budgetExpense += $secBudget;
                $actualExpense += $secActual;
            }

            $rows[] = [
                'section_key'   => $secKey,
                'section_label' => $secLabel,
                'account_name'  => 'Total ' . $secLabel,
                'budgeted'      => $secBudget,
                'actual'        => $secActual,
                'variance'      => $secVar,
                'variance_pct'  => $secVarPct,
                'isTotal'       => true,
            ];
        }

        $budgetNet = round($budgetIncome - $budgetExpense, 2);
        $actualNet = round($actualIncome - $actualExpense, 2);
        $netVar = round($actualNet - $budgetNet, 2);
        $netVarPct = $budgetNet != 0.0 ? round(($netVar / abs($budgetNet)) * 100, 1) : ($actualNet != 0.0 ? 100.0 : 0.0);

        $rows[] = [
            'section_key'   => 'net_profit_loss',
            'section_label' => 'Summary',
            'account_name'  => 'Net Profit / Loss',
            'budgeted'      => $budgetNet,
            'actual'        => $actualNet,
            'variance'      => $netVar,
            'variance_pct'  => $netVarPct,
            'isTotal'       => true,
            'isNetProfit'   => true,
        ];

        return [
            'report' => [
                'id'            => 'r71',
                'name'          => 'Budget Vs Actuals',
                'category'      => 'Budgets',
                'company_name'  => $companyName,
                'budget_id'     => $budget->id,
                'budget_name'   => $budget->name,
                'fiscal_year'   => $budget->fiscal_year,
                'budget_period' => self::PERIOD_MAP[$budget->budget_period] ?? 'Monthly',
                'basis'         => $basis,
                'date_from'     => $startDate->toDateString(),
                'date_to'       => $endDate->toDateString(),
                'currency_code' => $budget->currency_code ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
            ],
            'periods' => $periodLabels,
            'summary' => [
                'budgeted_income'     => round($budgetIncome, 2),
                'actual_income'       => round($actualIncome, 2),
                'budgeted_expense'    => round($budgetExpense, 2),
                'actual_expense'      => round($actualExpense, 2),
                'budgeted_net_profit' => $budgetNet,
                'actual_net_profit'   => $actualNet,
                'net_profit_variance' => $netVar,
                'account_count'       => $accountCount,
            ],
            'rows' => $rows,
        ];
    }

    private function accountMapKey(?int $accountId, string $accountName): string
    {
        $cleanName = strtolower(trim($accountName));
        if ($cleanName !== '') {
            return $cleanName;
        }
        return $accountId ? ('id_' . $accountId) : 'uncategorized';
    }

    private function resolveSectionKey(string $accountType, string $accountCategory): string
    {
        return match ($accountType) {
            'Other Income'       => 'otherIncome',
            'Cost Of Goods Sold' => 'cogs',
            'Other Expense'      => 'otherExpense',
            default              => match (strtolower($accountCategory)) {
                'income'    => 'income',
                'expense'   => 'expense',
                'asset'     => 'asset',
                'liability' => 'liability',
                'equity'    => 'equity',
                default     => 'expense',
            },
        };
    }

    /**
     * Build ordered period windows matching BudgetApiController::generatePeriodLabels().
     */
    private function generatePeriodWindows(Carbon $startDate, Carbon $endDate, string $budgetPeriod): array
    {
        $windows = [];
        $cursor = $startDate->copy()->startOfMonth();
        $end = $endDate->copy()->endOfMonth();

        if ($budgetPeriod === 'monthly') {
            while ($cursor->lte($end) && count($windows) < 24) {
                $pStart = $cursor->copy()->startOfMonth();
                $pEnd = $cursor->copy()->endOfMonth();
                $windows[] = [
                    'label' => strtoupper($cursor->format('M Y')),
                    'start' => $pStart,
                    'end'   => $pEnd,
                ];
                $cursor->addMonth();
            }
        } elseif ($budgetPeriod === 'quarterly') {
            $q = 1;
            while ($cursor->lte($end) && $q <= 8) {
                $qEnd = $cursor->copy()->addMonths(2)->endOfMonth();
                if ($qEnd->gt($end)) {
                    $qEnd = $end->copy();
                }
                $windows[] = [
                    'label' => "Q{$q} (" . $cursor->format('M') . ' - ' . $qEnd->format('M Y') . ')',
                    'start' => $cursor->copy()->startOfMonth(),
                    'end'   => $qEnd,
                ];
                $cursor->addMonths(3);
                $q++;
            }
        } elseif ($budgetPeriod === 'half_yearly') {
            $h = 1;
            while ($cursor->lte($end) && $h <= 4) {
                $hEnd = $cursor->copy()->addMonths(5)->endOfMonth();
                if ($hEnd->gt($end)) {
                    $hEnd = $end->copy();
                }
                $windows[] = [
                    'label' => "H{$h} (" . $cursor->format('M Y') . ' - ' . $hEnd->format('M Y') . ')',
                    'start' => $cursor->copy()->startOfMonth(),
                    'end'   => $hEnd,
                ];
                $cursor->addMonths(6);
                $h++;
            }
        } else {
            $windows[] = [
                'label' => $startDate->format('M Y') . ' - ' . $endDate->format('M Y'),
                'start' => $startDate->copy()->startOfDay(),
                'end'   => $endDate->copy()->endOfDay(),
            ];
        }

        return $windows;
    }
}

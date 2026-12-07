<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBudget;
use App\Models\AccountsBudgetLine;
use App\Models\AccountsChartOfAccount;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BudgetApiController extends ApiController
{
    private const BASE_CURRENCY = 'INR';

    private const PERIOD_MAP = [
        'monthly'     => 'Monthly',
        'quarterly'   => 'Quarterly',
        'half_yearly' => 'Half-Yearly',
        'yearly'      => 'Yearly',
    ];

    private const PNL_INCOME_SECTIONS = ['income', 'otherIncome'];
    private const PNL_EXPENSE_SECTIONS = ['cogs', 'expense', 'otherExpense'];

    /**
     * Display a listing of budgets with filters and summary statistics.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'period'      => 'nullable|string|max:30',
            'fiscal_year' => 'nullable|string|max:50',
            'search'      => 'nullable|string|max:150',
            'sort_by'     => 'nullable|in:name,fiscal_year,budget_period,total_income,total_expense,net_profit_loss,created_at',
            'sort_dir'    => 'nullable|in:asc,desc',
            'per_page'    => 'nullable|integer|min:1|max:200',
        ]);

        $companyId = auth('api')->user()?->company_id;

        $baseQuery = AccountsBudget::query();
        $this->applyCompanyScope($baseQuery, $companyId);

        $summaryRow = (clone $baseQuery)
            ->selectRaw('COUNT(*) as total_budgets')
            ->selectRaw("SUM(CASE WHEN budget_period = 'monthly' THEN 1 ELSE 0 END) as monthly_count")
            ->selectRaw("SUM(CASE WHEN budget_period = 'quarterly' THEN 1 ELSE 0 END) as quarterly_count")
            ->selectRaw("SUM(CASE WHEN budget_period = 'half_yearly' THEN 1 ELSE 0 END) as half_yearly_count")
            ->selectRaw("SUM(CASE WHEN budget_period = 'yearly' THEN 1 ELSE 0 END) as yearly_count")
            ->first();

        $query = (clone $baseQuery)->with('lines');

        if ($request->filled('period') && strtolower($request->period) !== 'all') {
            $normalizedPeriod = $this->normalizePeriod($request->period);
            if ($normalizedPeriod) {
                $query->where('budget_period', $normalizedPeriod);
            }
        }

        if ($request->filled('fiscal_year') && strtolower($request->fiscal_year) !== 'all') {
            $query->where('fiscal_year', trim($request->fiscal_year));
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('fiscal_year', 'like', "%{$search}%")
                    ->orWhere('budget_period', 'like', "%{$search}%");
            });
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');
        $query->orderBy($sortBy, $sortDir)->orderByDesc('id');

        $perPage = max(1, (int) $request->input('per_page', 50));
        $paginated = $query->paginate($perPage);

        $paginated->getCollection()->transform(fn (AccountsBudget $budget) => $this->formatBudget($budget));

        return $this->success([
            'budgets' => $paginated->items(),
            'summary' => [
                'total_budgets'     => (int) ($summaryRow->total_budgets ?? 0),
                'monthly_count'     => (int) ($summaryRow->monthly_count ?? 0),
                'quarterly_count'   => (int) ($summaryRow->quarterly_count ?? 0),
                'half_yearly_count' => (int) ($summaryRow->half_yearly_count ?? 0),
                'yearly_count'      => (int) ($summaryRow->yearly_count ?? 0),
            ],
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
            ],
        ]);
    }

    /**
     * Return dropdown options: fiscal years, periods, and active accounts grouped by category.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $accountsQuery = AccountsChartOfAccount::query()->where('status', 'active');
        $this->applyCompanyScope($accountsQuery, $companyId);
        $accounts = $accountsQuery
            ->orderBy('account_category')
            ->orderBy('account_type')
            ->orderBy('account_name')
            ->get(['id', 'account_name', 'account_code', 'account_type', 'account_category']);

        $formatAccount = fn (AccountsChartOfAccount $a) => [
            'id'               => $a->id,
            'name'             => $a->account_name,
            'account_name'     => $a->account_name,
            'account_code'     => $a->account_code,
            'account_type'     => $a->account_type,
            'account_category' => $a->account_category,
            'section_key'      => $this->resolveSectionKey($a->account_type, $a->account_category),
        ];

        $now = Carbon::now();
        $currentFyStartYear = $now->month >= 4 ? $now->year : $now->year - 1;
        $fiscalYears = [];
        for ($offset = -1; $offset <= 2; $offset++) {
            $startYear = $currentFyStartYear + $offset;
            $endYear = $startYear + 1;
            $fiscalYears[] = [
                'label'      => "Apr {$startYear} - Mar {$endYear}",
                'start_date' => "{$startYear}-04-01",
                'end_date'   => "{$endYear}-03-31",
            ];
        }

        return $this->success([
            'base_currency' => self::BASE_CURRENCY,
            'fiscal_years'  => $fiscalYears,
            'periods'       => array_values(self::PERIOD_MAP),
            'accounts'      => [
                'income'    => $accounts->where('account_category', 'income')->map($formatAccount)->values(),
                'expense'   => $accounts->where('account_category', 'expense')->map($formatAccount)->values(),
                'asset'     => $accounts->where('account_category', 'asset')->map($formatAccount)->values(),
                'liability' => $accounts->where('account_category', 'liability')->map($formatAccount)->values(),
                'equity'    => $accounts->where('account_category', 'equity')->map($formatAccount)->values(),
                'all'       => $accounts->map($formatAccount)->values(),
            ],
        ]);
    }

    /**
     * Store a newly created budget.
     */
    public function store(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $payload = $this->normalizeAndValidatePayload($request, $companyId);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $budget = DB::transaction(function () use ($payload, $user, $companyId) {
            $budget = AccountsBudget::create([
                'company_id'            => $companyId,
                'name'                  => $payload['name'],
                'fiscal_year'           => $payload['fiscal_year'],
                'start_date'            => $payload['start_date'],
                'end_date'              => $payload['end_date'],
                'budget_period'         => $payload['budget_period'],
                'include_balance_sheet' => $payload['include_balance_sheet'],
                'currency_code'         => $payload['currency_code'],
                'total_income'          => $payload['total_income'],
                'total_expense'         => $payload['total_expense'],
                'net_profit_loss'       => $payload['net_profit_loss'],
                'created_by'            => $user?->id,
                'updated_by'            => $user?->id,
            ]);

            $this->syncBudgetLines($budget, $payload['lines']);

            return $budget->fresh('lines');
        });

        return $this->success(
            $this->formatBudget($budget, true),
            'Budget created successfully.',
            201
        );
    }

    /**
     * Display a specific budget with full period breakdown and section totals.
     */
    public function show(AccountsBudget $budget): JsonResponse
    {
        if (!$this->ensureCompanyAccess($budget)) {
            return $this->error('Budget not found.', 404);
        }

        $budget->load('lines');

        return $this->success($this->formatBudget($budget, true));
    }

    /**
     * Update an existing budget (details, selected accounts, and/or period amounts).
     */
    public function update(Request $request, AccountsBudget $budget): JsonResponse
    {
        if (!$this->ensureCompanyAccess($budget)) {
            return $this->error('Budget not found.', 404);
        }

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $payload = $this->normalizeAndValidatePayload($request, $companyId, $budget);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $updated = DB::transaction(function () use ($budget, $payload, $user) {
            $budget->update([
                'name'                  => $payload['name'],
                'fiscal_year'           => $payload['fiscal_year'],
                'start_date'            => $payload['start_date'],
                'end_date'              => $payload['end_date'],
                'budget_period'         => $payload['budget_period'],
                'include_balance_sheet' => $payload['include_balance_sheet'],
                'currency_code'         => $payload['currency_code'],
                'total_income'          => $payload['total_income'],
                'total_expense'         => $payload['total_expense'],
                'net_profit_loss'       => $payload['net_profit_loss'],
                'updated_by'            => $user?->id,
            ]);

            $this->syncBudgetLines($budget, $payload['lines']);

            return $budget->fresh('lines');
        });

        return $this->success(
            $this->formatBudget($updated, true),
            'Budget updated successfully.'
        );
    }

    /**
     * Auto-fill period amounts for one or all budget accounts.
     *
     * Supported modes:
     * - fixed_amount:         same amount for every period
     * - adjust_by_amount:     initial amount adjusted by +/- adjustment_value each period
     * - adjust_by_percentage: initial amount compounded by +/- adjustment_value % each period
     * - previous_budget:      copy amounts from source_budget_id, optionally adjusted by percentage or amount
     */
    public function autofill(Request $request, AccountsBudget $budget): JsonResponse
    {
        if (!$this->ensureCompanyAccess($budget)) {
            return $this->error('Budget not found.', 404);
        }

        $validated = $request->validate([
            'mode'             => 'required|in:fixed_amount,adjust_by_amount,adjust_by_percentage,previous_budget',
            'account_id'       => 'nullable|integer',
            'account_name'     => 'nullable|string|max:255',
            'amount'           => 'required_if:mode,fixed_amount,adjust_by_amount,adjust_by_percentage|nullable|numeric',
            'adjustment_value' => 'required_if:mode,adjust_by_amount,adjust_by_percentage|nullable|numeric',
            'source_budget_id' => 'required_if:mode,previous_budget|nullable|integer',
            'adjustment_type'  => 'nullable|in:none,amount,percentage',
        ]);

        $budget->load('lines');
        if ($budget->lines->isEmpty()) {
            return $this->error('This budget has no accounts to autofill.', 422);
        }

        $periods = $this->generatePeriodLabels($budget->start_date, $budget->end_date, $budget->budget_period);

        $sourceBudget = null;
        if ($validated['mode'] === 'previous_budget') {
            $sourceBudget = AccountsBudget::with('lines')->find($validated['source_budget_id']);
            if (!$sourceBudget || !$this->ensureCompanyAccess($sourceBudget)) {
                return $this->error('Source budget not found.', 404);
            }
        }

        $targetLines = $budget->lines->filter(function (AccountsBudgetLine $line) use ($validated) {
            if (!empty($validated['account_id'])) {
                return (int) $line->account_id === (int) $validated['account_id'];
            }
            if (!empty($validated['account_name'])) {
                return strcasecmp($line->account_name, trim($validated['account_name'])) === 0;
            }
            return true;
        });

        if ($targetLines->isEmpty()) {
            return $this->error('Matching account line not found in this budget.', 404);
        }

        $user = auth('api')->user();

        $updated = DB::transaction(function () use ($budget, $targetLines, $periods, $validated, $sourceBudget, $user) {
            foreach ($targetLines as $line) {
                $newAmounts = [];
                $mode = $validated['mode'];

                if ($mode === 'fixed_amount') {
                    $val = round((float) $validated['amount'], 2);
                    foreach ($periods as $p) {
                        $newAmounts[$p] = $val;
                    }
                } elseif ($mode === 'adjust_by_amount') {
                    $running = (float) $validated['amount'];
                    $step = (float) $validated['adjustment_value'];
                    foreach ($periods as $idx => $p) {
                        $newAmounts[$p] = round($idx === 0 ? $running : ($running += $step), 2);
                    }
                } elseif ($mode === 'adjust_by_percentage') {
                    $running = (float) $validated['amount'];
                    $pct = (float) $validated['adjustment_value'];
                    foreach ($periods as $idx => $p) {
                        if ($idx > 0) {
                            $running = $running * (1 + ($pct / 100));
                        }
                        $newAmounts[$p] = round($running, 2);
                    }
                } elseif ($mode === 'previous_budget' && $sourceBudget) {
                    $sourceLine = $sourceBudget->lines->first(function (AccountsBudgetLine $sl) use ($line) {
                        if ($line->account_id && $sl->account_id) {
                            return (int) $sl->account_id === (int) $line->account_id;
                        }
                        return strcasecmp($sl->account_name, $line->account_name) === 0;
                    });

                    $sourceValues = $sourceLine ? array_values($sourceLine->period_amounts ?? []) : [];
                    $adjType = $validated['adjustment_type'] ?? 'none';
                    $adjVal = (float) ($validated['adjustment_value'] ?? 0);

                    foreach ($periods as $idx => $p) {
                        $base = isset($sourceValues[$idx]) ? (float) $sourceValues[$idx] : 0.0;
                        if ($adjType === 'percentage') {
                            $base = $base * (1 + ($adjVal / 100));
                        } elseif ($adjType === 'amount') {
                            $base = $base + $adjVal;
                        }
                        $newAmounts[$p] = round($base, 2);
                    }
                }

                $line->update([
                    'period_amounts' => $newAmounts,
                    'total_amount'   => round(array_sum($newAmounts), 2),
                ]);
            }

            $this->recalculateBudgetTotals($budget, $user?->id);

            return $budget->fresh('lines');
        });

        return $this->success(
            $this->formatBudget($updated, true),
            'Budget amounts autofilled successfully.'
        );
    }

    /**
     * Clone an existing budget.
     */
    public function clone(Request $request, AccountsBudget $budget): JsonResponse
    {
        if (!$this->ensureCompanyAccess($budget)) {
            return $this->error('Budget not found.', 404);
        }

        $validated = $request->validate([
            'name'        => 'nullable|string|max:150',
            'fiscal_year' => 'nullable|string|max:50',
        ]);

        $user = auth('api')->user();
        $companyId = $user?->company_id ?? $budget->company_id;

        $newName = trim((string) ($validated['name'] ?? ($budget->name . ' (Copy)')));
        $dupQuery = AccountsBudget::query()->where('name', $newName);
        $this->applyCompanyScope($dupQuery, $companyId);
        if ($dupQuery->exists()) {
            $newName .= ' ' . now()->format('His');
        }

        $fiscalYear = trim((string) ($validated['fiscal_year'] ?? $budget->fiscal_year));
        [$startDate, $endDate] = $this->parseFiscalYearDates($fiscalYear);
        $newPeriods = $this->generatePeriodLabels($startDate, $endDate, $budget->budget_period);

        $copy = DB::transaction(function () use ($budget, $newName, $fiscalYear, $startDate, $endDate, $newPeriods, $user, $companyId) {
            $budget->load('lines');

            $copy = AccountsBudget::create([
                'company_id'            => $companyId,
                'name'                  => $newName,
                'fiscal_year'           => $fiscalYear,
                'start_date'            => $startDate->toDateString(),
                'end_date'              => $endDate->toDateString(),
                'budget_period'         => $budget->budget_period,
                'include_balance_sheet' => $budget->include_balance_sheet,
                'currency_code'         => $budget->currency_code,
                'total_income'          => $budget->total_income,
                'total_expense'         => $budget->total_expense,
                'net_profit_loss'       => $budget->net_profit_loss,
                'created_by'            => $user?->id,
                'updated_by'            => $user?->id,
            ]);

            foreach ($budget->lines as $line) {
                $oldValues = array_values($line->period_amounts ?? []);
                $mappedAmounts = [];
                foreach ($newPeriods as $idx => $label) {
                    $mappedAmounts[$label] = round((float) ($oldValues[$idx] ?? 0), 2);
                }

                AccountsBudgetLine::create([
                    'budget_id'        => $copy->id,
                    'account_id'       => $line->account_id,
                    'account_name'     => $line->account_name,
                    'account_type'     => $line->account_type,
                    'account_category' => $line->account_category,
                    'section_key'      => $line->section_key,
                    'period_amounts'   => $mappedAmounts,
                    'total_amount'     => round(array_sum($mappedAmounts), 2),
                ]);
            }

            $this->recalculateBudgetTotals($copy, $user?->id);

            return $copy->fresh('lines');
        });

        return $this->success(
            $this->formatBudget($copy, true),
            'Budget cloned successfully.',
            201
        );
    }

    /**
     * Export a budget breakdown as CSV.
     */
    public function export(AccountsBudget $budget): StreamedResponse|JsonResponse
    {
        if (!$this->ensureCompanyAccess($budget)) {
            return $this->error('Budget not found.', 404);
        }

        $budget->load('lines');
        $periods = $this->generatePeriodLabels($budget->start_date, $budget->end_date, $budget->budget_period);
        $safeName = preg_replace('/[^A-Za-z0-9_\-]/', '_', $budget->name) ?: 'budget';
        $fileName = "{$safeName}_{$budget->id}.csv";

        return response()->streamDownload(function () use ($budget, $periods) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_merge(['Account', 'Category', 'Type'], $periods, ['Total']));

            foreach ($budget->lines as $line) {
                $row = [$line->account_name, ucfirst($line->account_category), $line->account_type];
                foreach ($periods as $p) {
                    $row[] = number_format((float) ($line->period_amounts[$p] ?? 0), 2, '.', '');
                }
                $row[] = number_format((float) $line->total_amount, 2, '.', '');
                fputcsv($out, $row);
            }

            fclose($out);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Soft-delete a budget.
     */
    public function destroy(AccountsBudget $budget): JsonResponse
    {
        if (!$this->ensureCompanyAccess($budget)) {
            return $this->error('Budget not found.', 404);
        }

        $budget->delete();

        return $this->success(null, 'Budget deleted successfully.');
    }

    /* =====================================================================
     * Internal Helpers
     * ===================================================================== */

    /**
     * Validate and normalize both camelCase (frontend) and snake_case payloads.
     */
    private function normalizeAndValidatePayload(
        Request $request,
        ?int $companyId,
        ?AccountsBudget $existing = null
    ): array|JsonResponse {
        $rawPeriod = $request->input(
            'budget_period',
            $request->input('period', $existing?->budget_period ?? 'monthly')
        );
        $budgetPeriod = $this->normalizePeriod((string) $rawPeriod);

        $fiscalYear = trim((string) $request->input(
            'fiscal_year',
            $request->input('fiscalYear', $existing?->fiscal_year ?? '')
        ));

        $normalized = [
            'name'                  => trim((string) $request->input('name', $existing?->name ?? '')),
            'fiscal_year'           => $fiscalYear,
            'budget_period'         => $budgetPeriod,
            'include_balance_sheet' => filter_var(
                $request->input('include_balance_sheet', $request->input('includeBalanceSheet', $existing?->include_balance_sheet ?? false)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'currency_code'         => strtoupper(trim((string) $request->input('currency_code', $request->input('currency', $existing?->currency_code ?? self::BASE_CURRENCY)))),
        ];

        $validated = validator($normalized, [
            'name'                  => 'required|string|max:150',
            'fiscal_year'           => 'required|string|max:50',
            'budget_period'         => 'required|in:monthly,quarterly,half_yearly,yearly',
            'include_balance_sheet' => 'boolean',
            'currency_code'         => 'required|string|max:10',
        ])->validate();

        // Unique budget name per company.
        $dupQuery = AccountsBudget::query()->where('name', $validated['name']);
        $this->applyCompanyScope($dupQuery, $companyId);
        if ($existing) {
            $dupQuery->where('id', '!=', $existing->id);
        }
        if ($dupQuery->exists()) {
            return $this->error("A budget named '{$validated['name']}' already exists.", 422);
        }

        // Parse start/end dates from fiscal_year or explicit start_date/end_date.
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $startDate = Carbon::parse($request->input('start_date'))->startOfDay();
            $endDate = Carbon::parse($request->input('end_date'))->startOfDay();
            if ($endDate->lt($startDate)) {
                return $this->error('End date must be on or after start date.', 422);
            }
        } else {
            [$startDate, $endDate] = $this->parseFiscalYearDates($validated['fiscal_year']);
        }

        $periods = $this->generatePeriodLabels($startDate, $endDate, $validated['budget_period']);
        $preparedLines = $this->extractAndPrepareLines(
            $request,
            $companyId,
            $periods,
            (bool) $validated['include_balance_sheet'],
            $existing
        );

        $totalIncome = 0.0;
        $totalExpense = 0.0;
        foreach ($preparedLines as $line) {
            if (in_array($line['section_key'], self::PNL_INCOME_SECTIONS, true)) {
                $totalIncome += $line['total_amount'];
            } elseif (in_array($line['section_key'], self::PNL_EXPENSE_SECTIONS, true)) {
                $totalExpense += $line['total_amount'];
            }
        }

        return [
            'name'                  => $validated['name'],
            'fiscal_year'           => $validated['fiscal_year'],
            'start_date'            => $startDate->toDateString(),
            'end_date'              => $endDate->toDateString(),
            'budget_period'         => $validated['budget_period'],
            'include_balance_sheet' => (bool) $validated['include_balance_sheet'],
            'currency_code'         => $validated['currency_code'],
            'lines'                 => $preparedLines,
            'total_income'          => round($totalIncome, 2),
            'total_expense'         => round($totalExpense, 2),
            'net_profit_loss'       => round($totalIncome - $totalExpense, 2),
        ];
    }

    /**
     * Extract budget lines from either:
     * 1) `lines` array: [{ account_id, account_name, period_amounts: {...} }]
     * 2) `budgetData` object + account name/id lists (`incomeAccounts`, `expenseAccounts`, etc.)
     */
    private function extractAndPrepareLines(
        Request $request,
        ?int $companyId,
        array $periods,
        bool $includeBalanceSheet,
        ?AccountsBudget $existing = null
    ): array {
        $accountsQuery = AccountsChartOfAccount::query();
        $this->applyCompanyScope($accountsQuery, $companyId);
        $allAccounts = $accountsQuery->get();

        $byId = $allAccounts->keyBy('id');
        $byName = $allAccounts->keyBy(fn ($a) => strtolower($a->account_name));

        $linesByKey = [];

        $addLine = function (?AccountsChartOfAccount $account, string $fallbackName, string $fallbackSection, array $rawAmounts = []) use (&$linesByKey, $periods, $includeBalanceSheet) {
            $category = $account?->account_category ?? $this->categoryFromSection($fallbackSection);
            if (!$includeBalanceSheet && in_array($category, ['asset', 'liability', 'equity'], true)) {
                return;
            }

            $accountName = $account?->account_name ?? trim($fallbackName);
            if ($accountName === '') {
                return;
            }

            $accountType = $account?->account_type ?? $this->defaultTypeFromSection($fallbackSection);
            $sectionKey = $account
                ? $this->resolveSectionKey($account->account_type, $account->account_category)
                : $fallbackSection;

            $periodAmounts = [];
            foreach ($periods as $p) {
                $val = $rawAmounts[$p] ?? 0;
                $periodAmounts[$p] = round((float) $val, 2);
            }

            $dedupeKey = $account ? "id:{$account->id}" : 'name:' . strtolower($accountName);
            $linesByKey[$dedupeKey] = [
                'account_id'       => $account?->id,
                'account_name'     => $accountName,
                'account_type'     => $accountType,
                'account_category' => $category,
                'section_key'      => $sectionKey,
                'period_amounts'   => $periodAmounts,
                'total_amount'     => round(array_sum($periodAmounts), 2),
            ];
        };

        // Format 1: Explicit `lines` array
        if ($request->has('lines') && is_array($request->input('lines'))) {
            foreach ($request->input('lines') as $rawLine) {
                $accountId = $rawLine['account_id'] ?? $rawLine['accountId'] ?? null;
                $accountName = trim((string) ($rawLine['account_name'] ?? $rawLine['account'] ?? ''));
                $account = ($accountId && $byId->has((int) $accountId))
                    ? $byId->get((int) $accountId)
                    : ($accountName !== '' ? $byName->get(strtolower($accountName)) : null);

                $section = $rawLine['section_key'] ?? $rawLine['sectionKey'] ?? 'expense';
                $amounts = is_array($rawLine['period_amounts'] ?? null)
                    ? $rawLine['period_amounts']
                    : (is_array($rawLine['periodAmounts'] ?? null) ? $rawLine['periodAmounts'] : []);

                $addLine($account, $accountName, $section, $amounts);
            }
        } else {
            // Format 2: `budgetData` + account picker arrays (`incomeAccounts`, `expenseAccounts`, etc.)
            $budgetData = $request->input('budgetData', $request->input('budget_data', []));
            if (is_array($budgetData)) {
                foreach ($budgetData as $sectionKey => $accountsMap) {
                    if (!is_array($accountsMap)) {
                        continue;
                    }
                    foreach ($accountsMap as $accKey => $amounts) {
                        $account = is_numeric($accKey) && $byId->has((int) $accKey)
                            ? $byId->get((int) $accKey)
                            : $byName->get(strtolower((string) $accKey));
                        $addLine($account, (string) $accKey, (string) $sectionKey, is_array($amounts) ? $amounts : []);
                    }
                }
            }

            $listMappings = [
                'incomeAccounts'    => 'income',
                'income_accounts'   => 'income',
                'expenseAccounts'   => 'expense',
                'expense_accounts'  => 'expense',
                'assetAccounts'     => 'asset',
                'asset_accounts'    => 'asset',
                'liabilityAccounts' => 'liability',
                'liability_accounts' => 'liability',
                'equityAccounts'    => 'equity',
                'equity_accounts'   => 'equity',
            ];

            foreach ($listMappings as $inputKey => $fallbackSection) {
                $items = $request->input($inputKey, []);
                if (!is_array($items)) {
                    continue;
                }
                foreach ($items as $item) {
                    $account = is_numeric($item) && $byId->has((int) $item)
                        ? $byId->get((int) $item)
                        : $byName->get(strtolower((string) $item));
                    $dedupeKey = $account ? "id:{$account->id}" : 'name:' . strtolower((string) $item);
                    if (!isset($linesByKey[$dedupeKey])) {
                        $addLine($account, (string) $item, $fallbackSection, []);
                    }
                }
            }

            // If updating metadata only without passing lines/budgetData, preserve existing lines mapped to new periods.
            if (empty($linesByKey) && $existing) {
                $existing->loadMissing('lines');
                foreach ($existing->lines as $oldLine) {
                    $oldAccount = $oldLine->account_id ? $byId->get($oldLine->account_id) : null;
                    $addLine($oldAccount, $oldLine->account_name, $oldLine->section_key, $oldLine->period_amounts ?? []);
                }
            }
        }

        return array_values($linesByKey);
    }

    private function syncBudgetLines(AccountsBudget $budget, array $lines): void
    {
        $budget->lines()->delete();

        foreach ($lines as $line) {
            AccountsBudgetLine::create(array_merge($line, [
                'budget_id' => $budget->id,
            ]));
        }
    }

    private function recalculateBudgetTotals(AccountsBudget $budget, ?int $userId): void
    {
        $budget->load('lines');
        $totalIncome = 0.0;
        $totalExpense = 0.0;

        foreach ($budget->lines as $line) {
            if (in_array($line->section_key, self::PNL_INCOME_SECTIONS, true)) {
                $totalIncome += (float) $line->total_amount;
            } elseif (in_array($line->section_key, self::PNL_EXPENSE_SECTIONS, true)) {
                $totalExpense += (float) $line->total_amount;
            }
        }

        $budget->update([
            'total_income'    => round($totalIncome, 2),
            'total_expense'   => round($totalExpense, 2),
            'net_profit_loss' => round($totalIncome - $totalExpense, 2),
            'updated_by'      => $userId,
        ]);
    }

    /**
     * Normalize period strings like "Monthly", "Half-Yearly", "half_yearly".
     */
    private function normalizePeriod(string $raw): ?string
    {
        $clean = strtolower(str_replace(['-', ' '], '_', trim($raw)));
        return array_key_exists($clean, self::PERIOD_MAP) ? $clean : null;
    }

    /**
     * Parse fiscal year strings such as "Apr 2026 - Mar 2027" or "Jan 2026 - Dec 2026".
     */
    private function parseFiscalYearDates(string $fiscalYear): array
    {
        $parts = preg_split('/\s*[-–—]\s*/u', trim($fiscalYear));
        if (count($parts) === 2) {
            try {
                $start = Carbon::parse('01 ' . trim($parts[0]))->startOfMonth();
                $end = Carbon::parse('01 ' . trim($parts[1]))->endOfMonth();
                if ($end->gte($start)) {
                    return [$start, $end];
                }
            } catch (\Throwable) {
                // Fall back to current fiscal year below.
            }
        }

        $now = Carbon::now();
        $startYear = $now->month >= 4 ? $now->year : $now->year - 1;
        return [
            Carbon::create($startYear, 4, 1)->startOfDay(),
            Carbon::create($startYear + 1, 3, 31)->startOfDay(),
        ];
    }

    /**
     * Generate ordered period column labels for a budget.
     */
    private function generatePeriodLabels(Carbon $startDate, Carbon $endDate, string $budgetPeriod): array
    {
        $labels = [];
        $cursor = $startDate->copy()->startOfMonth();
        $end = $endDate->copy()->endOfMonth();

        if ($budgetPeriod === 'monthly') {
            while ($cursor->lte($end) && count($labels) < 24) {
                $labels[] = strtoupper($cursor->format('M Y'));
                $cursor->addMonth();
            }
        } elseif ($budgetPeriod === 'quarterly') {
            $q = 1;
            while ($cursor->lte($end) && $q <= 8) {
                $qEnd = $cursor->copy()->addMonths(2)->endOfMonth();
                if ($qEnd->gt($end)) {
                    $qEnd = $end->copy();
                }
                $labels[] = "Q{$q} (" . $cursor->format('M') . ' - ' . $qEnd->format('M Y') . ')';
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
                $labels[] = "H{$h} (" . $cursor->format('M Y') . ' - ' . $hEnd->format('M Y') . ')';
                $cursor->addMonths(6);
                $h++;
            }
        } else {
            $labels[] = $startDate->format('M Y') . ' - ' . $endDate->format('M Y');
        }

        return $labels;
    }

    private function resolveSectionKey(string $accountType, string $accountCategory): string
    {
        return match ($accountType) {
            'Other Income'       => 'otherIncome',
            'Cost Of Goods Sold' => 'cogs',
            'Other Expense'      => 'otherExpense',
            default              => match ($accountCategory) {
                'income'    => 'income',
                'expense'   => 'expense',
                'asset'     => 'asset',
                'liability' => 'liability',
                'equity'    => 'equity',
                default     => 'expense',
            },
        };
    }

    private function categoryFromSection(string $sectionKey): string
    {
        return match ($sectionKey) {
            'income', 'otherIncome'        => 'income',
            'cogs', 'expense', 'otherExpense' => 'expense',
            'asset'                        => 'asset',
            'liability'                    => 'liability',
            'equity'                       => 'equity',
            default                        => 'expense',
        };
    }

    private function defaultTypeFromSection(string $sectionKey): string
    {
        return match ($sectionKey) {
            'income'       => 'Income',
            'otherIncome'  => 'Other Income',
            'cogs'         => 'Cost Of Goods Sold',
            'otherExpense' => 'Other Expense',
            'asset'        => 'Other Asset',
            'liability'    => 'Other Liability',
            'equity'       => 'Equity',
            default        => 'Expense',
        };
    }

    private function applyCompanyScope($query, ?int $companyId): void
    {
        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }
    }

    private function ensureCompanyAccess(AccountsBudget $budget): bool
    {
        $companyId = auth('api')->user()?->company_id;
        if (!$companyId || !$budget->company_id) {
            return true;
        }

        return (int) $budget->company_id === (int) $companyId;
    }

    /**
     * Format a budget model for API responses.
     */
    private function formatBudget(AccountsBudget $budget, bool $includePeriodTotals = false): array
    {
        $periods = $this->generatePeriodLabels($budget->start_date, $budget->end_date, $budget->budget_period);

        $budgetData = [
            'income'       => [],
            'otherIncome'  => [],
            'cogs'         => [],
            'expense'      => [],
            'otherExpense' => [],
        ];

        if ($budget->include_balance_sheet) {
            $budgetData['asset'] = [];
            $budgetData['liability'] = [];
            $budgetData['equity'] = [];
        }

        $incomeAccounts = [];
        $expenseAccounts = [];
        $assetAccounts = [];
        $liabilityAccounts = [];
        $equityAccounts = [];

        $lines = $budget->relationLoaded('lines') ? $budget->lines : collect();

        foreach ($lines as $line) {
            $section = $line->section_key;
            if (!array_key_exists($section, $budgetData)) {
                $budgetData[$section] = [];
            }

            $amounts = [];
            foreach ($periods as $p) {
                $amounts[$p] = round((float) ($line->period_amounts[$p] ?? 0), 2);
            }
            $budgetData[$section][$line->account_name] = $amounts;

            match ($line->account_category) {
                'income'    => $incomeAccounts[] = $line->account_name,
                'expense'   => $expenseAccounts[] = $line->account_name,
                'asset'     => $assetAccounts[] = $line->account_name,
                'liability' => $liabilityAccounts[] = $line->account_name,
                'equity'    => $equityAccounts[] = $line->account_name,
                default     => null,
            };
        }

        $data = [
            'id'                    => $budget->id,
            'name'                  => $budget->name,
            'fiscalYear'            => $budget->fiscal_year,
            'fiscal_year'           => $budget->fiscal_year,
            'start_date'            => $budget->start_date?->toDateString(),
            'end_date'              => $budget->end_date?->toDateString(),
            'period'                => self::PERIOD_MAP[$budget->budget_period] ?? 'Monthly',
            'budget_period'         => $budget->budget_period,
            'includeBalanceSheet'   => (bool) $budget->include_balance_sheet,
            'include_balance_sheet' => (bool) $budget->include_balance_sheet,
            'currency_code'         => $budget->currency_code,
            'periods'               => $periods,
            'incomeAccounts'        => array_values(array_unique($incomeAccounts)),
            'expenseAccounts'       => array_values(array_unique($expenseAccounts)),
            'assetAccounts'         => array_values(array_unique($assetAccounts)),
            'liabilityAccounts'     => array_values(array_unique($liabilityAccounts)),
            'equityAccounts'        => array_values(array_unique($equityAccounts)),
            'budgetData'            => $budgetData,
            'total_income'          => (float) $budget->total_income,
            'total_expense'         => (float) $budget->total_expense,
            'net_profit_loss'       => (float) $budget->net_profit_loss,
            'created_at'            => $budget->created_at?->toISOString(),
            'updated_at'            => $budget->updated_at?->toISOString(),
            'lines'                 => $lines->map(fn (AccountsBudgetLine $l) => [
                'id'               => $l->id,
                'account_id'       => $l->account_id,
                'account_name'     => $l->account_name,
                'account_type'     => $l->account_type,
                'account_category' => $l->account_category,
                'section_key'      => $l->section_key,
                'period_amounts'   => $l->period_amounts ?? [],
                'total_amount'     => (float) $l->total_amount,
            ])->values(),
        ];

        if ($includePeriodTotals) {
            $periodIncome = array_fill_keys($periods, 0.0);
            $periodExpense = array_fill_keys($periods, 0.0);
            $periodNet = array_fill_keys($periods, 0.0);

            foreach ($lines as $line) {
                foreach ($periods as $p) {
                    $val = (float) ($line->period_amounts[$p] ?? 0);
                    if (in_array($line->section_key, self::PNL_INCOME_SECTIONS, true)) {
                        $periodIncome[$p] = round($periodIncome[$p] + $val, 2);
                    } elseif (in_array($line->section_key, self::PNL_EXPENSE_SECTIONS, true)) {
                        $periodExpense[$p] = round($periodExpense[$p] + $val, 2);
                    }
                }
            }

            foreach ($periods as $p) {
                $periodNet[$p] = round($periodIncome[$p] - $periodExpense[$p], 2);
            }

            $data['period_totals'] = [
                'income'          => $periodIncome,
                'expense'         => $periodExpense,
                'net_profit_loss' => $periodNet,
            ];
        }

        return $data;
    }
}

<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountantReportExport;
use App\Http\Controllers\Api\ApiController;
use App\Models\Company;
use App\Services\Accounts\LedgerPostingService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;

class AccountantReportApiController extends ApiController
{
    private const ACCOUNT_TYPE_SUMMARY_GROUPS = [
        'Asset' => [
            'Other Current Asset',
            'Cash',
            'Bank',
            'Accounts Receivable',
            'Fixed Asset',
            'Stock',
            'Other Asset',
            'Payment Clearing',
        ],
        'Equity' => [
            'Equity',
        ],
        'Expense' => [
            'Expense',
            'Cost Of Goods Sold',
            'Other Expense',
        ],
        'Income' => [
            'Income',
            'Other Income',
        ],
        'Liability' => [
            'Other Current Liability',
            'Accounts Payable',
            'Non Current Liability',
            'Long Term Liability',
            'Credit Card',
            'Other Liability',
            'Overseas Tax Payable',
        ],
    ];

    private const TRIAL_BALANCE_GROUPS = [
        'asset'     => 'Assets',
        'liability' => 'Liabilities',
        'equity'    => 'Equities',
        'income'    => 'Income',
        'expense'   => 'Expense',
    ];

    public function __construct(private readonly LedgerPostingService $ledgerService)
    {
    }

    /**
     * Shared filter form options for Accountant reports.
     */
    public function formOptions(Request $request): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $chartIndex = $this->ledgerService->loadChartOfAccounts($companyId);

        $accounts = $chartIndex['list']->map(fn ($acc) => [
            'id'               => $acc->id,
            'account_name'     => $acc->account_name,
            'account_code'     => $acc->account_code,
            'account_type'     => $acc->account_type,
            'account_category' => $acc->account_category,
        ])->values();

        return $this->success([
            'date_ranges' => [
                ['value' => 'today', 'label' => 'Today'],
                ['value' => 'this_week', 'label' => 'This week'],
                ['value' => 'this_month', 'label' => 'This month'],
                ['value' => 'this_quarter', 'label' => 'This quarter'],
                ['value' => 'this_year', 'label' => 'This year'],
                ['value' => 'yesterday', 'label' => 'Yesterday'],
                ['value' => 'last_week', 'label' => 'Last week'],
                ['value' => 'last_month', 'label' => 'Last month'],
                ['value' => 'last_quarter', 'label' => 'Last quarter'],
                ['value' => 'last_year', 'label' => 'Last year'],
                ['value' => 'custom', 'label' => 'Custom'],
            ],
            'report_basis_options' => [
                ['value' => 'accrual', 'label' => 'Accrual'],
                ['value' => 'cash', 'label' => 'Cash'],
            ],
            'account_types'      => array_keys(LedgerPostingService::ACCOUNT_TYPE_MAP),
            'account_categories' => ['asset', 'liability', 'equity', 'income', 'expense'],
            'transaction_types'  => [
                'Manual Journal',
                'Invoice',
                'Credit Note',
                'Bill',
                'Vendor Credit',
                'Expense',
                'Customer Payment',
                'Payment Receipt',
                'Vendor Payment',
                'Payment Made',
                'Bank Transaction',
                'Currency Adjustment',
            ],
            'accounts'           => $accounts,
            'base_currency'      => 'AED',
        ]);
    }

    /**
     * 1. Account Type Summary (r64)
     */
    public function accountTypeSummary(Request $request): JsonResponse
    {
        return $this->success($this->buildAccountTypeSummaryReport($request));
    }

    public function exportAccountTypeSummary(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildAccountTypeSummaryReport($request);

        return $this->dispatchExport($request, $report, 'account_type_summary');
    }

    public function exportAccountTypeSummaryPdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildAccountTypeSummaryReport($request);

        return $this->downloadPdf($request, $report, 'account_type_summary');
    }

    public function exportAccountTypeSummaryExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildAccountTypeSummaryReport($request);

        return $this->downloadExcel($request, $report, 'account_type_summary');
    }

    /**
     * 2. General Ledger (r67)
     */
    public function generalLedger(Request $request): JsonResponse
    {
        return $this->success($this->buildGeneralLedgerReport($request));
    }

    public function exportGeneralLedger(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildGeneralLedgerReport($request);

        return $this->dispatchExport($request, $report, 'general_ledger');
    }

    public function exportGeneralLedgerPdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildGeneralLedgerReport($request);

        return $this->downloadPdf($request, $report, 'general_ledger');
    }

    public function exportGeneralLedgerExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildGeneralLedgerReport($request);

        return $this->downloadExcel($request, $report, 'general_ledger');
    }

    /**
     * 3. Detailed General Ledger (r68)
     */
    public function detailedGeneralLedger(Request $request): JsonResponse
    {
        return $this->success($this->buildDetailedGeneralLedgerReport($request));
    }

    public function exportDetailedGeneralLedger(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildDetailedGeneralLedgerReport($request);

        return $this->dispatchExport($request, $report, 'detailed_general_ledger');
    }

    public function exportDetailedGeneralLedgerPdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildDetailedGeneralLedgerReport($request);

        return $this->downloadPdf($request, $report, 'detailed_general_ledger');
    }

    public function exportDetailedGeneralLedgerExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildDetailedGeneralLedgerReport($request);

        return $this->downloadExcel($request, $report, 'detailed_general_ledger');
    }

    /**
     * 4. Trial Balance (r70)
     */
    public function trialBalance(Request $request): JsonResponse
    {
        return $this->success($this->buildTrialBalanceReport($request));
    }

    public function exportTrialBalance(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildTrialBalanceReport($request);

        return $this->dispatchExport($request, $report, 'trial_balance');
    }

    public function exportTrialBalancePdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildTrialBalanceReport($request);

        return $this->downloadPdf($request, $report, 'trial_balance');
    }

    public function exportTrialBalanceExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildTrialBalanceReport($request);

        return $this->downloadExcel($request, $report, 'trial_balance');
    }

    /**
     * 5. Account Transactions (r63)
     */
    public function accountTransactions(Request $request): JsonResponse
    {
        return $this->success($this->buildAccountTransactionsReport($request));
    }

    public function exportAccountTransactions(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildAccountTransactionsReport($request);

        return $this->dispatchExport($request, $report, 'account_transactions');
    }

    public function exportAccountTransactionsPdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildAccountTransactionsReport($request);

        return $this->downloadPdf($request, $report, 'account_transactions');
    }

    public function exportAccountTransactionsExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildAccountTransactionsReport($request);

        return $this->downloadExcel($request, $report, 'account_transactions');
    }

    /**
     * 6. Account Type Transactions (r65)
     */
    public function accountTypeTransactions(Request $request): JsonResponse
    {
        return $this->success($this->buildAccountTypeTransactionsReport($request));
    }

    public function exportAccountTypeTransactions(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildAccountTypeTransactionsReport($request);

        return $this->dispatchExport($request, $report, 'account_type_transactions');
    }

    public function exportAccountTypeTransactionsPdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildAccountTypeTransactionsReport($request);

        return $this->downloadPdf($request, $report, 'account_type_transactions');
    }

    public function exportAccountTypeTransactionsExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildAccountTypeTransactionsReport($request);

        return $this->downloadExcel($request, $report, 'account_type_transactions');
    }

    /**
     * 7. Day Book (r66)
     */
    public function dayBook(Request $request): JsonResponse
    {
        return $this->success($this->buildDayBookReport($request));
    }

    public function exportDayBook(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildDayBookReport($request);

        return $this->dispatchExport($request, $report, 'day_book');
    }

    public function exportDayBookPdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildDayBookReport($request);

        return $this->downloadPdf($request, $report, 'day_book');
    }

    public function exportDayBookExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildDayBookReport($request);

        return $this->downloadExcel($request, $report, 'day_book');
    }

    /**
     * 8. Journal Report (r69)
     */
    public function journalReport(Request $request): JsonResponse
    {
        return $this->success($this->buildJournalReport($request));
    }

    public function exportJournalReport(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildJournalReport($request);

        return $this->dispatchExport($request, $report, 'journal_report');
    }

    public function exportJournalReportPdf(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildJournalReport($request);

        return $this->downloadPdf($request, $report, 'journal_report');
    }

    public function exportJournalReportExcel(Request $request)
    {
        $this->authenticateFromToken($request);
        $report = $this->buildJournalReport($request);

        return $this->downloadExcel($request, $report, 'journal_report');
    }

    private function buildAccountTypeSummaryReport(Request $request): array
    {
        [$companyId, $companyName, $dateRangeKey, $startDate, $endDate, $basis, $baseCurrency] = $this->extractPeriodContext($request);
        $showZeroRows = filter_var($request->input('show_zero_rows', $request->input('include_zero_balance', true)), FILTER_VALIDATE_BOOLEAN);
        $categoryFilter = strtolower(trim((string) $request->input('account_category', '')));
        $typeFilter = strtolower(trim((string) $request->input('account_type', '')));

        $chartIndex = $this->ledgerService->loadChartOfAccounts($companyId);
        $postings = $this->ledgerService->collectPostings($companyId, $startDate, $endDate, $basis, $chartIndex);

        $totalsByType = [];
        foreach ($postings as $row) {
            $type = $row['account_type'];
            if (!isset($totalsByType[$type])) {
                $totalsByType[$type] = ['debit' => 0.0, 'credit' => 0.0];
            }
            $totalsByType[$type]['debit'] += (float) $row['debit'];
            $totalsByType[$type]['credit'] += (float) $row['credit'];
        }

        $rows = [];
        $grandDebit = 0.0;
        $grandCredit = 0.0;

        foreach (self::ACCOUNT_TYPE_SUMMARY_GROUPS as $groupLabel => $types) {
            if ($categoryFilter !== '' && strtolower($groupLabel) !== $categoryFilter) {
                continue;
            }

            $groupRows = [];
            foreach ($types as $typeName) {
                if ($typeFilter !== '' && strtolower($typeName) !== $typeFilter) {
                    continue;
                }
                $debit = round((float) ($totalsByType[$typeName]['debit'] ?? 0.0), 2);
                $credit = round((float) ($totalsByType[$typeName]['credit'] ?? 0.0), 2);

                if (!$showZeroRows && $debit == 0.0 && $credit == 0.0) {
                    continue;
                }

                $grandDebit += $debit;
                $grandCredit += $credit;

                $groupRows[] = [
                    'accountType' => $typeName,
                    'debit'       => $debit,
                    'credit'      => $credit,
                    'indent'      => true,
                ];
            }

            if (!empty($groupRows) || $showZeroRows) {
                $rows[] = [
                    'accountType' => $groupLabel,
                    'debit'       => null,
                    'credit'      => null,
                    'isHeading'   => true,
                ];
                foreach ($groupRows as $gr) {
                    $rows[] = $gr;
                }
            }
        }

        return [
            'report_name'     => 'Account Type Summary',
            'module'          => 'ACCOUNTANT',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'start_date'      => $startDate->format('Y-m-d'),
            'end_date'        => $endDate->format('Y-m-d'),
            'display_period'  => 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $this->getCurrencySymbol($baseCurrency),
            'columns'         => [
                ['key' => 'accountType', 'label' => 'ACCOUNT TYPE'],
                ['key' => 'debit', 'label' => 'DEBIT', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'credit', 'label' => 'CREDIT', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows'            => $rows,
            'summary'         => [
                'total_debit'  => round($grandDebit, 2),
                'total_credit' => round($grandCredit, 2),
            ],
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function buildGeneralLedgerReport(Request $request): array
    {
        [$companyId, $companyName, $dateRangeKey, $startDate, $endDate, $basis, $baseCurrency] = $this->extractPeriodContext($request);
        $showZeroRows = filter_var($request->input('show_zero_rows', $request->input('include_zero_balance', true)), FILTER_VALIDATE_BOOLEAN);
        $accountIdFilter = $request->input('account_id');
        $accountNameFilter = strtolower(trim((string) $request->input('account_name', '')));
        $search = strtolower(trim((string) $request->input('search', '')));

        $chartIndex = $this->ledgerService->loadChartOfAccounts($companyId);
        $postings = $this->ledgerService->collectPostings($companyId, $startDate, $endDate, $basis, $chartIndex);

        $aggregated = [];
        foreach ($chartIndex['list'] as $acc) {
            $key = strtolower(trim((string) $acc->account_name));
            $aggregated[$key] = [
                'account_id'       => (int) $acc->id,
                'account'          => (string) $acc->account_name,
                'account_code'     => $acc->account_code,
                'account_type'     => (string) $acc->account_type,
                'account_category' => strtolower((string) $acc->account_category),
                'debit'            => 0.0,
                'credit'           => 0.0,
            ];
        }

        foreach ($postings as $p) {
            $key = strtolower(trim((string) $p['account']));
            if (!isset($aggregated[$key])) {
                $aggregated[$key] = [
                    'account_id'       => $p['account_id'],
                    'account'          => $p['account'],
                    'account_code'     => $p['account_code'],
                    'account_type'     => $p['account_type'],
                    'account_category' => $p['account_category'],
                    'debit'            => 0.0,
                    'credit'           => 0.0,
                ];
            }
            $aggregated[$key]['debit'] += (float) $p['debit'];
            $aggregated[$key]['credit'] += (float) $p['credit'];
        }

        ksort($aggregated);

        $rows = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach ($aggregated as $item) {
            if ($accountIdFilter && (int) $item['account_id'] !== (int) $accountIdFilter) {
                continue;
            }
            if ($accountNameFilter !== '' && strtolower($item['account']) !== $accountNameFilter) {
                continue;
            }
            if ($search !== '' && !str_contains(strtolower($item['account']), $search) && !str_contains(strtolower((string) $item['account_code']), $search)) {
                continue;
            }

            $debit = round($item['debit'], 2);
            $credit = round($item['credit'], 2);
            if (!$showZeroRows && $debit == 0.0 && $credit == 0.0) {
                continue;
            }

            $isDebitNormal = $this->ledgerService->isDebitNormal($item['account_category']);
            $balance = round($isDebitNormal ? ($debit - $credit) : ($credit - $debit), 2);

            $totalDebit += $debit;
            $totalCredit += $credit;

            $rows[] = [
                'account_id'       => $item['account_id'],
                'account'          => $item['account'],
                'account_code'     => $item['account_code'],
                'account_type'     => $item['account_type'],
                'account_category' => $item['account_category'],
                'debit'            => $debit,
                'credit'           => $credit,
                'balance'          => $balance,
            ];
        }

        return [
            'report_name'     => 'General Ledger',
            'module'          => 'ACCOUNTANT',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'start_date'      => $startDate->format('Y-m-d'),
            'end_date'        => $endDate->format('Y-m-d'),
            'display_period'  => 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $this->getCurrencySymbol($baseCurrency),
            'columns'         => [
                ['key' => 'account', 'label' => 'ACCOUNT'],
                ['key' => 'debit', 'label' => 'DEBIT', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'credit', 'label' => 'CREDIT', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'balance', 'label' => 'BALANCE', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows'            => $rows,
            'summary'         => [
                'total_debit'  => round($totalDebit, 2),
                'total_credit' => round($totalCredit, 2),
                'count'        => count($rows),
            ],
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function buildDetailedGeneralLedgerReport(Request $request): array
    {
        [$companyId, $companyName, $dateRangeKey, $startDate, $endDate, $basis, $baseCurrency] = $this->extractPeriodContext($request);
        $accountIdFilter = $request->input('account_id');
        $accountNameFilter = strtolower(trim((string) $request->input('account_name', '')));
        $txnTypeFilter = strtolower(trim((string) $request->input('transaction_type', '')));
        $search = strtolower(trim((string) $request->input('search', '')));

        $chartIndex = $this->ledgerService->loadChartOfAccounts($companyId);
        $postings = $this->ledgerService->collectPostings($companyId, $startDate, $endDate, $basis, $chartIndex);

        $filtered = $postings->filter(function (array $row) use ($accountIdFilter, $accountNameFilter, $txnTypeFilter, $search) {
            if ($accountIdFilter && (int) ($row['account_id'] ?? 0) !== (int) $accountIdFilter) {
                return false;
            }
            if ($accountNameFilter !== '' && strtolower((string) $row['account']) !== $accountNameFilter) {
                return false;
            }
            if ($txnTypeFilter !== '' && strtolower((string) $row['transactionType']) !== $txnTypeFilter) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', [
                    $row['account'] ?? '',
                    $row['transactionDetails'] ?? '',
                    $row['transactionType'] ?? '',
                    $row['transactionNo'] ?? '',
                    $row['referenceNo'] ?? '',
                ]));
                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }
            return true;
        });

        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $rows = [];

        foreach ($filtered as $row) {
            $debit = round((float) $row['debit'], 2);
            $credit = round((float) $row['credit'], 2);
            $totalDebit += $debit;
            $totalCredit += $credit;

            $rows[] = [
                'date'               => $row['date'],
                'account_id'         => $row['account_id'],
                'account'            => $row['account'],
                'transactionDetails' => $row['transactionDetails'],
                'transactionType'    => $row['transactionType'],
                'transactionNo'      => $row['transactionNo'],
                'referenceNo'        => $row['referenceNo'],
                'entity_id'          => $row['entity_id'],
                'debit'              => $debit,
                'credit'             => $credit,
            ];
        }

        return [
            'report_name'     => 'Detailed General Ledger',
            'module'          => 'ACCOUNTANT',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'start_date'      => $startDate->format('Y-m-d'),
            'end_date'        => $endDate->format('Y-m-d'),
            'display_period'  => 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $this->getCurrencySymbol($baseCurrency),
            'columns'         => [
                ['key' => 'date', 'label' => 'DATE'],
                ['key' => 'account', 'label' => 'ACCOUNT'],
                ['key' => 'transactionDetails', 'label' => 'TRANSACTION DETAILS'],
                ['key' => 'transactionType', 'label' => 'TRANSACTION TYPE'],
                ['key' => 'transactionNo', 'label' => 'TRANSACTION#', 'format' => 'link'],
                ['key' => 'referenceNo', 'label' => 'REFERENCE#'],
                ['key' => 'debit', 'label' => 'DEBIT', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'credit', 'label' => 'CREDIT', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows'            => $rows,
            'summary'         => [
                'total_debit'  => round($totalDebit, 2),
                'total_credit' => round($totalCredit, 2),
                'count'        => count($rows),
            ],
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function buildTrialBalanceReport(Request $request): array
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $companyName = $companyId ? (Company::find($companyId)?->company_name ?? config('app.name', 'Company')) : config('app.name', 'Company');

        $asOfInput = $request->input('as_of') ?? $request->input('end_date') ?? $request->input('date_to');
        $dateRangeKey = strtolower((string) $request->input('date_range', 'today'));
        if ($asOfInput) {
            $asOfDate = $this->parseDate($asOfInput) ?? Carbon::today();
        } else {
            [, $asOfDate] = $this->resolveDateRange($dateRangeKey, null, null);
        }

        $basisInput = strtolower((string) ($request->input('report_basis') ?? $request->input('basis', 'accrual')));
        $basis = $basisInput === 'cash' ? 'Cash' : 'Accrual';
        $baseCurrency = strtoupper((string) ($request->input('currency') ?: 'AED'));
        $showZeroRows = filter_var($request->input('show_zero_rows', $request->input('include_zero_balance', false)), FILTER_VALIDATE_BOOLEAN);

        $chartIndex = $this->ledgerService->loadChartOfAccounts($companyId);
        $postings = $this->ledgerService->collectPostings($companyId, null, $asOfDate, $basis, $chartIndex);

        $accountsMap = [];
        foreach ($chartIndex['list'] as $acc) {
            $key = strtolower(trim((string) $acc->account_name));
            $accountsMap[$key] = [
                'account_id'       => (int) $acc->id,
                'account'          => (string) $acc->account_name,
                'account_code'     => $acc->account_code,
                'account_category' => strtolower((string) $acc->account_category),
                'debit'            => 0.0,
                'credit'           => 0.0,
            ];
        }

        foreach ($postings as $p) {
            $key = strtolower(trim((string) $p['account']));
            if (!isset($accountsMap[$key])) {
                $accountsMap[$key] = [
                    'account_id'       => $p['account_id'],
                    'account'          => $p['account'],
                    'account_code'     => $p['account_code'],
                    'account_category' => $p['account_category'],
                    'debit'            => 0.0,
                    'credit'           => 0.0,
                ];
            }
            $accountsMap[$key]['debit'] += (float) $p['debit'];
            $accountsMap[$key]['credit'] += (float) $p['credit'];
        }

        $rows = [];
        $totalNetDebit = 0.0;
        $totalNetCredit = 0.0;

        foreach (self::TRIAL_BALANCE_GROUPS as $catKey => $groupLabel) {
            $rows[] = [
                'account'   => $groupLabel,
                'netDebit'  => null,
                'netCredit' => null,
                'isHeading' => true,
            ];

            $groupItems = array_filter($accountsMap, fn (array $item) => $item['account_category'] === $catKey);
            usort($groupItems, fn (array $a, array $b) => strcmp($a['account'], $b['account']));

            foreach ($groupItems as $item) {
                $net = round($item['debit'] - $item['credit'], 2);
                $netDebit = $net > 0 ? $net : 0.0;
                $netCredit = $net < 0 ? abs($net) : 0.0;

                if (!$showZeroRows && $netDebit == 0.0 && $netCredit == 0.0) {
                    continue;
                }

                $totalNetDebit += $netDebit;
                $totalNetCredit += $netCredit;

                $rows[] = [
                    'account_id'   => $item['account_id'],
                    'account_code' => $item['account_code'],
                    'account'      => $item['account'],
                    'netDebit'     => round($netDebit, 2),
                    'netCredit'    => round($netCredit, 2),
                    'indent'       => true,
                ];
            }
        }

        $totalNetDebit = round($totalNetDebit, 2);
        $totalNetCredit = round($totalNetCredit, 2);
        $difference = round(abs($totalNetDebit - $totalNetCredit), 2);

        $rows[] = [
            'account'   => 'Total for Trial Balance',
            'netDebit'  => $totalNetDebit,
            'netCredit' => $totalNetCredit,
            'isTotal'   => true,
        ];

        return [
            'report_name'     => 'Trial Balance',
            'module'          => 'ACCOUNTANT',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'as_of'           => $asOfDate->format('Y-m-d'),
            'display_period'  => 'As of ' . $asOfDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $this->getCurrencySymbol($baseCurrency),
            'columns'         => [
                ['key' => 'account', 'label' => 'ACCOUNT'],
                ['key' => 'netDebit', 'label' => 'NET DEBIT', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'netCredit', 'label' => 'NET CREDIT', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows'            => $rows,
            'summary'         => [
                'total_debit'  => $totalNetDebit,
                'total_credit' => $totalNetCredit,
                'is_balanced'  => $difference < 0.01,
                'difference'   => $difference,
            ],
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function buildAccountTransactionsReport(Request $request): array
    {
        [$companyId, $companyName, $dateRangeKey, $startDate, $endDate, $basis, $baseCurrency] = $this->extractPeriodContext($request);

        $chartIndex = $this->ledgerService->loadChartOfAccounts($companyId);
        $postings = $this->ledgerService->collectPostings($companyId, $startDate, $endDate, $basis, $chartIndex);
        $filtered = $this->filterPostings($request, $postings);

        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $rows = [];

        foreach ($filtered as $row) {
            $debit = round((float) $row['debit'], 2);
            $credit = round((float) $row['credit'], 2);
            $totalDebit += $debit;
            $totalCredit += $credit;

            $rows[] = [
                'date'               => $row['date'],
                'account_id'         => $row['account_id'],
                'account'            => $row['account'],
                'accountType'        => $row['account_type'],
                'transactionDetails' => $row['transactionDetails'],
                'transactionType'    => $row['transactionType'],
                'transactionNo'      => $row['transactionNo'],
                'referenceNo'        => $row['referenceNo'],
                'entity_id'          => $row['entity_id'],
                'debit'              => $debit,
                'credit'             => $credit,
                'amount'             => round($debit - $credit, 2),
            ];
        }

        return [
            'report_id'       => 'r63',
            'report_name'     => 'Account Transactions',
            'module'          => 'ACCOUNTANT',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'start_date'      => $startDate->format('Y-m-d'),
            'end_date'        => $endDate->format('Y-m-d'),
            'display_period'  => 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $this->getCurrencySymbol($baseCurrency),
            'columns'         => [
                ['key' => 'date', 'label' => 'DATE'],
                ['key' => 'account', 'label' => 'ACCOUNT'],
                ['key' => 'transactionDetails', 'label' => 'TRANSACTION DETAILS'],
                ['key' => 'transactionType', 'label' => 'TRANSACTION TYPE'],
                ['key' => 'transactionNo', 'label' => 'TRANSACTION#', 'format' => 'link'],
                ['key' => 'referenceNo', 'label' => 'REFERENCE#'],
                ['key' => 'debit', 'label' => 'DEBIT', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'credit', 'label' => 'CREDIT', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'amount', 'label' => 'AMOUNT', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows'            => $rows,
            'summary'         => [
                'total_debit'  => round($totalDebit, 2),
                'total_credit' => round($totalCredit, 2),
                'net_amount'   => round($totalDebit - $totalCredit, 2),
                'count'        => count($rows),
            ],
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function buildAccountTypeTransactionsReport(Request $request): array
    {
        [$companyId, $companyName, $dateRangeKey, $startDate, $endDate, $basis, $baseCurrency] = $this->extractPeriodContext($request);

        $chartIndex = $this->ledgerService->loadChartOfAccounts($companyId);
        $postings = $this->ledgerService->collectPostings($companyId, $startDate, $endDate, $basis, $chartIndex);
        $filtered = $this->filterPostings($request, $postings);

        $grouped = $filtered->groupBy(fn (array $row) => $row['account_type'] ?: 'Other');
        $orderedTypes = [];
        foreach (self::ACCOUNT_TYPE_SUMMARY_GROUPS as $types) {
            foreach ($types as $t) {
                $orderedTypes[] = $t;
            }
        }
        foreach ($grouped->keys() as $extraType) {
            if (!in_array($extraType, $orderedTypes, true)) {
                $orderedTypes[] = $extraType;
            }
        }

        $rows = [];
        $grandDebit = 0.0;
        $grandCredit = 0.0;
        $txnCount = 0;
        $typeCount = 0;

        foreach ($orderedTypes as $typeName) {
            $group = $grouped->get($typeName);
            if (!$group || $group->isEmpty()) {
                continue;
            }

            $typeCount++;
            $rows[] = [
                'date'               => $typeName,
                'account'            => null,
                'transactionDetails' => null,
                'transactionType'    => null,
                'transactionNo'      => null,
                'referenceNo'        => null,
                'debit'              => null,
                'credit'             => null,
                'isHeading'          => true,
            ];

            $typeDebit = 0.0;
            $typeCredit = 0.0;
            foreach ($group as $row) {
                $debit = round((float) $row['debit'], 2);
                $credit = round((float) $row['credit'], 2);
                $typeDebit += $debit;
                $typeCredit += $credit;
                $grandDebit += $debit;
                $grandCredit += $credit;
                $txnCount++;

                $rows[] = [
                    'date'               => $row['date'],
                    'account_id'         => $row['account_id'],
                    'account'            => $row['account'],
                    'accountType'        => $typeName,
                    'transactionDetails' => $row['transactionDetails'],
                    'transactionType'    => $row['transactionType'],
                    'transactionNo'      => $row['transactionNo'],
                    'referenceNo'        => $row['referenceNo'],
                    'entity_id'          => $row['entity_id'],
                    'debit'              => $debit,
                    'credit'             => $credit,
                    'indent'             => true,
                ];
            }

            $rows[] = [
                'date'               => 'Total for ' . $typeName,
                'account'            => null,
                'transactionDetails' => null,
                'transactionType'    => null,
                'transactionNo'      => null,
                'referenceNo'        => null,
                'debit'              => round($typeDebit, 2),
                'credit'             => round($typeCredit, 2),
                'isTotal'            => true,
            ];
        }

        return [
            'report_id'       => 'r65',
            'report_name'     => 'Account Type Transactions',
            'module'          => 'ACCOUNTANT',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'start_date'      => $startDate->format('Y-m-d'),
            'end_date'        => $endDate->format('Y-m-d'),
            'display_period'  => 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $this->getCurrencySymbol($baseCurrency),
            'columns'         => [
                ['key' => 'date', 'label' => 'DATE'],
                ['key' => 'account', 'label' => 'ACCOUNT'],
                ['key' => 'transactionDetails', 'label' => 'TRANSACTION DETAILS'],
                ['key' => 'transactionType', 'label' => 'TRANSACTION TYPE'],
                ['key' => 'transactionNo', 'label' => 'TRANSACTION#', 'format' => 'link'],
                ['key' => 'referenceNo', 'label' => 'REFERENCE#'],
                ['key' => 'debit', 'label' => 'DEBIT', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'credit', 'label' => 'CREDIT', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows'            => $rows,
            'summary'         => [
                'type_count'   => $typeCount,
                'count'        => $txnCount,
                'total_debit'  => round($grandDebit, 2),
                'total_credit' => round($grandCredit, 2),
            ],
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function buildDayBookReport(Request $request): array
    {
        $defaultRange = ($request->filled('start_date') || $request->filled('date_from')) ? 'custom' : 'today';
        [$companyId, $companyName, $dateRangeKey, $startDate, $endDate, $basis, $baseCurrency] = $this->extractPeriodContext($request, $defaultRange);

        $chartIndex = $this->ledgerService->loadChartOfAccounts($companyId);
        $postings = $this->ledgerService->collectPostings($companyId, $startDate, $endDate, $basis, $chartIndex);
        $filtered = $this->filterPostings($request, $postings);

        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $rows = [];

        foreach ($filtered as $row) {
            $debit = round((float) $row['debit'], 2);
            $credit = round((float) $row['credit'], 2);
            $totalDebit += $debit;
            $totalCredit += $credit;

            $rows[] = [
                'date'               => $row['date'],
                'account_id'         => $row['account_id'],
                'account'            => $row['account'],
                'transactionDetails' => $row['transactionDetails'],
                'transactionType'    => $row['transactionType'],
                'transactionNo'      => $row['transactionNo'],
                'referenceNo'        => $row['referenceNo'],
                'entity_id'          => $row['entity_id'],
                'debit'              => $debit,
                'credit'             => $credit,
            ];
        }

        return [
            'report_id'       => 'r66',
            'report_name'     => 'Day Book',
            'module'          => 'ACCOUNTANT',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'start_date'      => $startDate->format('Y-m-d'),
            'end_date'        => $endDate->format('Y-m-d'),
            'display_period'  => $startDate->isSameDay($endDate)
                ? 'On ' . $startDate->format('d/m/Y')
                : 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $this->getCurrencySymbol($baseCurrency),
            'columns'         => [
                ['key' => 'date', 'label' => 'DATE'],
                ['key' => 'account', 'label' => 'ACCOUNT'],
                ['key' => 'transactionDetails', 'label' => 'TRANSACTION DETAILS'],
                ['key' => 'transactionType', 'label' => 'TRANSACTION TYPE'],
                ['key' => 'transactionNo', 'label' => 'TRANSACTION#', 'format' => 'link'],
                ['key' => 'referenceNo', 'label' => 'REFERENCE#'],
                ['key' => 'debit', 'label' => 'DEBIT', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'credit', 'label' => 'CREDIT', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows'            => $rows,
            'summary'         => [
                'total_debit'  => round($totalDebit, 2),
                'total_credit' => round($totalCredit, 2),
                'count'        => count($rows),
            ],
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function buildJournalReport(Request $request): array
    {
        [$companyId, $companyName, $dateRangeKey, $startDate, $endDate, $basis, $baseCurrency] = $this->extractPeriodContext($request);

        $chartIndex = $this->ledgerService->loadChartOfAccounts($companyId);
        $postings = $this->ledgerService->collectPostings($companyId, $startDate, $endDate, $basis, $chartIndex);
        $filtered = $this->filterPostings($request, $postings);

        // Group into balanced journal entries (Date + Transaction Type + Transaction #)
        $entries = $filtered->groupBy(function (array $row) {
            $txnNo = trim((string) ($row['transactionNo'] ?? '')) ?: ('row_' . ($row['_sort_seq'] ?? 0));
            return $row['date'] . '|' . $row['transactionType'] . '|' . $txnNo;
        });

        $rows = [];
        $grandDebit = 0.0;
        $grandCredit = 0.0;
        $lineCount = 0;

        foreach ($entries as $group) {
            $first = $group->first();
            $txnType = $first['transactionType'] ?: 'Journal';
            $txnNo = $first['transactionNo'] ?: '';
            $ref = $first['referenceNo'] ?: '';
            $headerLabel = trim($first['date'] . ' — ' . $txnType . ($txnNo !== '' ? " #{$txnNo}" : ''));

            $rows[] = [
                'account'            => $headerLabel,
                'transactionDetails' => $ref !== '' ? "Ref: {$ref}" : '',
                'debit'              => null,
                'credit'             => null,
                'isHeading'          => true,
            ];

            $entryDebit = 0.0;
            $entryCredit = 0.0;

            foreach ($group as $line) {
                $debit = round((float) $line['debit'], 2);
                $credit = round((float) $line['credit'], 2);
                $entryDebit += $debit;
                $entryCredit += $credit;
                $grandDebit += $debit;
                $grandCredit += $credit;
                $lineCount++;

                $rows[] = [
                    'date'               => $line['date'],
                    'account_id'         => $line['account_id'],
                    'account'            => $line['account'],
                    'transactionDetails' => $line['transactionDetails'],
                    'transactionType'    => $txnType,
                    'transactionNo'      => $txnNo,
                    'referenceNo'        => $ref,
                    'debit'              => $debit,
                    'credit'             => $credit,
                    'indent'             => true,
                ];
            }

            $rows[] = [
                'account'            => 'Total',
                'transactionDetails' => null,
                'debit'              => round($entryDebit, 2),
                'credit'             => round($entryCredit, 2),
                'isTotal'            => true,
            ];
        }

        return [
            'report_id'       => 'r69',
            'report_name'     => 'Journal Report',
            'module'          => 'ACCOUNTANT',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'start_date'      => $startDate->format('Y-m-d'),
            'end_date'        => $endDate->format('Y-m-d'),
            'display_period'  => 'From ' . $startDate->format('d/m/Y') . ' To ' . $endDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $this->getCurrencySymbol($baseCurrency),
            'columns'         => [
                ['key' => 'account', 'label' => 'ACCOUNT'],
                ['key' => 'transactionDetails', 'label' => 'TRANSACTION DETAILS'],
                ['key' => 'debit', 'label' => 'DEBIT', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'credit', 'label' => 'CREDIT', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows'            => $rows,
            'summary'         => [
                'total_journals' => $entries->count(),
                'total_lines'    => $lineCount,
                'total_debit'    => round($grandDebit, 2),
                'total_credit'   => round($grandCredit, 2),
            ],
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function filterPostings(Request $request, \Illuminate\Support\Collection $postings): \Illuminate\Support\Collection
    {
        $accountIdFilter = $request->input('account_id');
        $accountNameFilter = strtolower(trim((string) $request->input('account_name', '')));
        $accountTypeFilter = strtolower(trim((string) $request->input('account_type', '')));
        $categoryFilter = strtolower(trim((string) $request->input('account_category', '')));
        $txnTypeFilter = strtolower(trim((string) $request->input('transaction_type', '')));
        $search = strtolower(trim((string) $request->input('search', '')));

        return $postings->filter(function (array $row) use ($accountIdFilter, $accountNameFilter, $accountTypeFilter, $categoryFilter, $txnTypeFilter, $search) {
            if ($accountIdFilter && (int) ($row['account_id'] ?? 0) !== (int) $accountIdFilter) {
                return false;
            }
            if ($accountNameFilter !== '' && strtolower((string) $row['account']) !== $accountNameFilter) {
                return false;
            }
            if ($accountTypeFilter !== '' && strtolower((string) ($row['account_type'] ?? '')) !== $accountTypeFilter) {
                return false;
            }
            if ($categoryFilter !== '' && strtolower((string) ($row['account_category'] ?? '')) !== $categoryFilter) {
                return false;
            }
            if ($txnTypeFilter !== '' && $txnTypeFilter !== 'all' && strtolower((string) $row['transactionType']) !== $txnTypeFilter) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', [
                    $row['account'] ?? '',
                    $row['account_type'] ?? '',
                    $row['transactionDetails'] ?? '',
                    $row['transactionType'] ?? '',
                    $row['transactionNo'] ?? '',
                    $row['referenceNo'] ?? '',
                ]));
                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }
            return true;
        });
    }

    private function extractPeriodContext(Request $request, string $defaultRange = 'this_month'): array
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $companyName = $companyId ? (Company::find($companyId)?->company_name ?? config('app.name', 'Company')) : config('app.name', 'Company');

        $dateRangeKey = strtolower((string) $request->input('date_range', $defaultRange));
        [$startDate, $endDate] = $this->resolveDateRange(
            $dateRangeKey,
            $request->input('start_date') ?? $request->input('date_from'),
            $request->input('end_date') ?? $request->input('date_to')
        );

        $basisInput = strtolower((string) ($request->input('report_basis') ?? $request->input('basis', 'accrual')));
        $basis = $basisInput === 'cash' ? 'Cash' : 'Accrual';
        $baseCurrency = strtoupper((string) ($request->input('currency') ?: 'AED'));

        return [$companyId, $companyName, $dateRangeKey, $startDate, $endDate, $basis, $baseCurrency];
    }

    private function dispatchExport(Request $request, array $report, string $filePrefix)
    {
        $format = strtolower((string) $request->input('format', 'pdf'));
        if ($format === 'pdf') {
            return $this->downloadPdf($request, $report, $filePrefix);
        }

        return $this->downloadExcel($request, $report, $filePrefix);
    }

    private function downloadPdf(Request $request, array $report, string $filePrefix)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $filename = $filePrefix . '_' . now()->format('YmdHis') . '.pdf';
        $orientation = count($report['columns']) > 5 ? 'landscape' : 'portrait';

        $pdf = Pdf::loadView('pdf.accountant_report', [
            'report' => $report,
        ])->setPaper('a4', $orientation);

        if ($request->boolean('preview')) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    private function downloadExcel(Request $request, array $report, string $filePrefix)
    {
        $headings = array_map(fn ($col) => $col['label'], $report['columns']);
        $rows = [];

        foreach ($report['rows'] as $row) {
            $line = [];
            foreach ($report['columns'] as $col) {
                $key = $col['key'];
                $val = $row[$key] ?? null;

                if (($col['format'] ?? '') === 'currency') {
                    $line[] = $val !== null ? number_format((float) $val, 2, '.', '') : '';
                } elseif (!empty($row['indent']) && $col === $report['columns'][0]) {
                    $line[] = '    ' . ($val ?? '');
                } else {
                    $line[] = $val ?? '';
                }
            }
            $rows[] = $line;
        }

        $filename = $filePrefix . '_' . now()->format('YmdHis');
        $format = strtolower((string) $request->input('format', 'xlsx'));
        $ext = $format === 'csv' ? 'csv' : 'xlsx';
        $writerType = $format === 'csv' ? \Maatwebsite\Excel\Excel::CSV : \Maatwebsite\Excel\Excel::XLSX;

        return Excel::download(
            new AccountantReportExport($rows, $headings, $report['report_name']),
            "{$filename}.{$ext}",
            $writerType
        );
    }

    private function resolveDateRange(string $key, ?string $customStart, ?string $customEnd): array
    {
        $parsedStart = $this->parseDate($customStart);
        $parsedEnd = $this->parseDate($customEnd);

        if ($key === 'custom' && $parsedStart && $parsedEnd) {
            return [$parsedStart, $parsedEnd];
        }

        $now = Carbon::today();

        return match ($key) {
            'today'        => [$now->copy(), $now->copy()],
            'yesterday'    => [$now->copy()->subDay(), $now->copy()->subDay()],
            'this_week'    => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'last_week'    => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'last_month'   => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_quarter' => [$now->copy()->startOfQuarter(), $now->copy()->endOfQuarter()],
            'last_quarter' => [$now->copy()->subQuarterNoOverflow()->startOfQuarter(), $now->copy()->subQuarterNoOverflow()->endOfQuarter()],
            'this_year'    => [$now->copy()->startOfYear(), $now->copy()->endOfYear()],
            'last_year'    => [$now->copy()->subYear()->startOfYear(), $now->copy()->subYear()->endOfYear()],
            default        => $parsedStart && $parsedEnd
                ? [$parsedStart, $parsedEnd]
                : [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
        };
    }

    private function parseDate(?string $value): ?Carbon
    {
        if (!$value) {
            return null;
        }
        $trimmed = trim($value);
        try {
            if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $trimmed)) {
                return Carbon::createFromFormat('d/m/Y', $trimmed)->startOfDay();
            }
            if (preg_match('/^\d{2}-\d{2}-\d{4}$/', $trimmed)) {
                return Carbon::createFromFormat('d-m-Y', $trimmed)->startOfDay();
            }
            return Carbon::parse($trimmed)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function getCurrencySymbol(?string $currencyCode): string
    {
        $code = strtoupper(trim((string) $currencyCode));

        return match ($code) {
            'INR' => '₹',
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'AED' => 'AED ',
            'SAR' => 'SAR ',
            'JPY' => '¥',
            'RUB' => '₽',
            'CNY' => '¥',
            default => $code ? ($code . ' ') : 'AED ',
        };
    }

    private function authenticateFromToken(Request $request): void
    {
        if (!$request->bearerToken() && $request->has('token')) {
            try {
                $user = auth('api')->setToken($request->token)->user();
                if ($user) {
                    auth('api')->setUser($user);
                }
            } catch (\Throwable $e) {
                // Ignore
            }
        }

        if (!auth('api')->check()) {
            abort(403, 'Forbidden - Access denied. Please provide a valid token.');
        }
    }
}

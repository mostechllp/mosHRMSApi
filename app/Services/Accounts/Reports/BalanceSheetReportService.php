<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsBankAccount;
use App\Models\AccountsBankTransaction;
use App\Models\AccountsBill;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsInvoice;
use App\Models\AccountsManualJournalLine;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BalanceSheetReportService
{
    /**
     * Compute Balance Sheet account buckets and totals as of a given date.
     */
    public function computeSnapshot(
        ?int $companyId,
        Carbon $asOfDate,
        string $basis,
        float $currentYearEarnings = 0.0
    ): array {
        $asOfStr = $asOfDate->format('Y-m-d');

        $buckets = [
            'cash'                    => [],
            'bank'                    => [],
            'accounts_receivable'     => [],
            'inventory'               => [],
            'other_current_asset'     => [],
            'fixed_asset'             => [],
            'non_current_asset'       => [],
            'other_asset'             => [],
            'accounts_payable'        => [],
            'other_current_liability' => [],
            'non_current_liability'   => [],
            'other_liability'         => [],
            'equity'                  => [],
        ];

        // 1. Chart of Accounts base balances
        $coaTypes = [];
        if (Schema::hasTable('accounts_chart_of_accounts')) {
            $accounts = AccountsChartOfAccount::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where(fn ($q) => $q->whereNull('status')->orWhereRaw('LOWER(status) != ?', ['inactive']))
                ->get();

            foreach ($accounts as $acc) {
                $bucket = $this->mapAccountTypeToBucket((string) $acc->account_type);
                $coaTypes[$acc->id] = $bucket;
                if ($bucket && (float) $acc->balance != 0.0) {
                    $this->addBucket($buckets, $bucket, (string) $acc->account_name, (float) $acc->balance);
                }
            }
        }

        // 2. Bank Accounts & Bank Transactions up to asOfDate
        if (Schema::hasTable('accounts_bank_accounts')) {
            $bankAccounts = AccountsBankAccount::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where('is_active', true)
                ->get();

            foreach ($bankAccounts as $bank) {
                $bankName = (string) ($bank->account_name ?: $bank->bank_name ?: 'Bank Account');
                $targetBucket = strtolower((string) $bank->account_type) === 'cash' ? 'cash' : 'bank';

                if (Schema::hasTable('accounts_bank_transactions')) {
                    $txns = AccountsBankTransaction::query()
                        ->where('bank_account_id', $bank->id)
                        ->whereDate('transaction_date', '<=', $asOfStr)
                        ->where(fn ($q) => $q->whereNull('status')->orWhereRaw('LOWER(status) != ?', ['void']))
                        ->get();

                    $netTxn = 0.0;
                    foreach ($txns as $txn) {
                        $tType = strtolower((string) $txn->transaction_type);
                        $amt = (float) $txn->amount;
                        if (in_array($tType, ['credit', 'deposit', 'inflow', 'receipt'], true)) {
                            $netTxn += $amt;
                        } else {
                            $netTxn -= $amt;
                        }
                    }

                    if ($netTxn != 0.0) {
                        $this->addBucket($buckets, $targetBucket, $bankName, $netTxn);
                    }
                }
            }
        }

        // 3. Accrual-basis Accounts Receivable & Accounts Payable from open Invoices/Bills
        if ($basis === 'Accrual') {
            if (Schema::hasTable('accounts_invoices')) {
                $openReceivables = (float) AccountsInvoice::query()
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'paid'])
                    ->whereDate('invoice_date', '<=', $asOfStr)
                    ->sum('balance_due');

                if ($openReceivables != 0.0) {
                    $this->addBucket($buckets, 'accounts_receivable', 'Accounts Receivable', $openReceivables);
                }
            }

            if (Schema::hasTable('accounts_bills')) {
                $openPayables = (float) AccountsBill::query()
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'paid'])
                    ->whereDate('bill_date', '<=', $asOfStr)
                    ->sum('balance_due');

                if ($openPayables != 0.0) {
                    $this->addBucket($buckets, 'accounts_payable', 'Accounts Payable', $openPayables);
                }
            }
        }

        // 4. Published Manual Journal Lines up to asOfDate
        if (Schema::hasTable('accounts_manual_journal_lines') && Schema::hasTable('accounts_manual_journals')) {
            $lines = AccountsManualJournalLine::with(['journal', 'account'])
                ->whereHas('journal', function ($q) use ($companyId, $asOfStr) {
                    $q->when($companyId, fn ($s) => $s->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                        ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void'])
                        ->whereDate('journal_date', '<=', $asOfStr);
                })
                ->get();

            foreach ($lines as $line) {
                $acc = $line->account;
                if (!$acc) {
                    continue;
                }
                $bucket = $coaTypes[$acc->id] ?? $this->mapAccountTypeToBucket((string) $acc->account_type);
                if (!$bucket) {
                    continue;
                }

                $debit = (float) ($line->base_debit ?: $line->debit);
                $credit = (float) ($line->base_credit ?: $line->credit);
                $isAsset = in_array($bucket, [
                    'cash', 'bank', 'accounts_receivable', 'inventory',
                    'other_current_asset', 'fixed_asset', 'non_current_asset', 'other_asset',
                ], true);

                $delta = $isAsset ? ($debit - $credit) : ($credit - $debit);
                if ($delta != 0.0) {
                    $this->addBucket($buckets, $bucket, (string) $acc->account_name, $delta);
                }
            }
        }

        // 5. Current Year Earnings under Equity
        if ($currentYearEarnings != 0.0) {
            $this->addBucket($buckets, 'equity', 'Current Year Earnings', $currentYearEarnings);
        }

        $sum = fn (string $k): float => round(array_sum($buckets[$k]), 2);

        $cashTotal = $sum('cash');
        $bankTotal = $sum('bank');
        $cashAndEqTotal = round($cashTotal + $bankTotal, 2);
        $arTotal = $sum('accounts_receivable');
        $invTotal = $sum('inventory');
        $otherCurrAssetTotal = round($sum('other_current_asset') + $invTotal, 2);
        $currentAssetsTotal = round($cashAndEqTotal + $arTotal + $otherCurrAssetTotal, 2);

        $nonCurrAssetTotal = $sum('non_current_asset');
        $fixedAssetTotal = $sum('fixed_asset');
        $otherAssetTotal = $sum('other_asset');
        $totalAssets = round($currentAssetsTotal + $nonCurrAssetTotal + $fixedAssetTotal + $otherAssetTotal, 2);

        $apTotal = $sum('accounts_payable');
        $otherCurrLiabTotal = $sum('other_current_liability');
        $currentLiabTotal = round($apTotal + $otherCurrLiabTotal, 2);

        $nonCurrLiabTotal = $sum('non_current_liability');
        $otherLiabTotal = $sum('other_liability');
        $totalLiabilities = round($currentLiabTotal + $nonCurrLiabTotal + $otherLiabTotal, 2);

        $totalEquities = $sum('equity');
        $totalLiabilitiesAndEquities = round($totalLiabilities + $totalEquities, 2);

        return [
            'buckets' => $buckets,
            'totals'  => [
                'cash'                          => $cashTotal,
                'bank'                          => $bankTotal,
                'cash_and_equivalents'          => $cashAndEqTotal,
                'accounts_receivable'           => $arTotal,
                'inventory'                     => $invTotal,
                'other_current_assets'          => $otherCurrAssetTotal,
                'current_assets'                => $currentAssetsTotal,
                'non_current_assets'            => $nonCurrAssetTotal,
                'fixed_assets'                  => $fixedAssetTotal,
                'other_assets'                  => $otherAssetTotal,
                'total_assets'                  => $totalAssets,
                'accounts_payable'              => $apTotal,
                'other_current_liabilities'     => $otherCurrLiabTotal,
                'current_liabilities'           => $currentLiabTotal,
                'non_current_liabilities'       => $nonCurrLiabTotal,
                'other_liabilities'             => $otherLiabTotal,
                'total_liabilities'             => $totalLiabilities,
                'equities'                      => $totalEquities,
                'total_liabilities_and_equities'=> $totalLiabilitiesAndEquities,
            ],
        ];
    }

    /**
     * Build Vertical Balance Sheet (`r5`).
     */
    public function buildBalanceSheet(
        array $snapshot,
        Carbon $asOfDate,
        string $companyName,
        string $baseCurrency,
        string $currencySymbol,
        string $basis,
        string $dateRangeKey,
        bool $showZeroRows = false
    ): array {
        $t = $snapshot['totals'];
        $b = $snapshot['buckets'];

        $flatRows = [];
        $addHeading = function (string $label, int $indent) use (&$flatRows): void {
            $flatRows[] = ['label' => $label, 'amount' => null, 'indent' => $indent, 'isHeading' => true];
        };
        $addAccounts = function (array $accMap, int $indent) use (&$flatRows, $showZeroRows): void {
            ksort($accMap);
            foreach ($accMap as $name => $amt) {
                $val = round((float) $amt, 2);
                if (!$showZeroRows && $val == 0.0) {
                    continue;
                }
                $flatRows[] = ['label' => $name, 'amount' => $val, 'indent' => $indent];
            }
        };
        $addTotal = function (string $label, float $amount, int $indent, bool $isGrand = false) use (&$flatRows): void {
            $flatRows[] = [
                'label'        => $label,
                'amount'       => round($amount, 2),
                'indent'       => $indent,
                $isGrand ? 'isGrandTotal' : 'isTotal' => true,
            ];
        };

        // Assets
        $addHeading('Assets', 0);
        $addHeading('Current Assets', 1);
        $addHeading('Cash and Cash Equivalents', 2);
        $addHeading('Cash', 3);
        $addAccounts($b['cash'], 4);
        $addTotal('Total for Cash', $t['cash'], 3);
        $addHeading('Bank', 3);
        $addAccounts($b['bank'], 4);
        $addTotal('Total for Bank', $t['bank'], 3);
        $addTotal('Total for Cash and Cash Equivalents', $t['cash_and_equivalents'], 2);

        $addHeading('Accounts Receivable', 2);
        $addAccounts($b['accounts_receivable'], 3);
        $addTotal('Total for Accounts Receivable', $t['accounts_receivable'], 2);

        $addHeading('Other current assets', 2);
        $addAccounts(array_merge($b['inventory'], $b['other_current_asset']), 3);
        $addTotal('Total for Other current assets', $t['other_current_assets'], 2);
        $addTotal('Total for Current Assets', $t['current_assets'], 1);

        $addHeading('Non Current Assets', 1);
        $addAccounts($b['non_current_asset'], 2);
        $addTotal('Total for Non Current Assets', $t['non_current_assets'], 1);

        $addHeading('Fixed Assets', 1);
        $addAccounts($b['fixed_asset'], 2);
        $addTotal('Total for Fixed Assets', $t['fixed_assets'], 1);

        $addHeading('Other Assets', 1);
        $addAccounts($b['other_asset'], 2);
        $addTotal('Total for Other Assets', $t['other_assets'], 1);

        $addTotal('Total for Assets', $t['total_assets'], 0, true);

        // Liabilities & Equities
        $addHeading('Liabilities & Equities', 0);
        $addHeading('Liabilities', 1);
        $addHeading('Current Liabilities', 2);
        $addHeading('Accounts Payable', 3);
        $addAccounts($b['accounts_payable'], 4);
        $addTotal('Total for Accounts Payable', $t['accounts_payable'], 3);

        $addHeading('Other Current Liabilities', 3);
        $addAccounts($b['other_current_liability'], 4);
        $addTotal('Total for Other Current Liabilities', $t['other_current_liabilities'], 3);
        $addTotal('Total for Current Liabilities', $t['current_liabilities'], 2);

        $addHeading('Non Current Liabilities', 2);
        $addAccounts($b['non_current_liability'], 3);
        $addTotal('Total for Non Current Liabilities', $t['non_current_liabilities'], 2);

        $addHeading('Other Liabilities', 2);
        $addAccounts($b['other_liability'], 3);
        $addTotal('Total for Other Liabilities', $t['other_liabilities'], 2);
        $addTotal('Total for Liabilities', $t['total_liabilities'], 1);

        $addHeading('Equities', 1);
        $addAccounts($b['equity'], 2);
        $addTotal('Total for Equities', $t['equities'], 1);

        $addTotal('Total for Liabilities & Equities', $t['total_liabilities_and_equities'], 0, true);

        return [
            'id'              => 'r5',
            'type'            => 'vertical_statement',
            'report_name'     => 'Balance Sheet',
            'title'           => 'Balance Sheet',
            'module'          => 'BUSINESS OVERVIEW',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'as_of_date'      => $asOfDate->format('Y-m-d'),
            'display_period'  => 'As of ' . $asOfDate->format('d/m/Y'),
            'periodLabel'     => 'As of ' . $asOfDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $currencySymbol,
            'columns'         => [
                ['key' => 'account', 'label' => 'ACCOUNT'],
                ['key' => 'total', 'label' => 'TOTAL'],
            ],
            'summary'         => $t,
            'flatRows'        => $flatRows,
            'rows'            => $flatRows,
            'chart'           => [
                ['label' => 'Assets', 'value' => $t['total_assets']],
                ['label' => 'Liabilities', 'value' => $t['total_liabilities']],
                ['label' => 'Equities', 'value' => $t['equities']],
            ],
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    /**
     * Build Horizontal Balance Sheet (`r6`).
     */
    public function buildHorizontalBalanceSheet(
        array $snapshot,
        Carbon $asOfDate,
        string $companyName,
        string $baseCurrency,
        string $currencySymbol,
        string $basis,
        string $dateRangeKey,
        bool $showZeroRows = false
    ): array {
        $t = $snapshot['totals'];
        $b = $snapshot['buckets'];

        $appendGroup = function (array &$target, string $heading, array $accounts, float $total) use ($showZeroRows): void {
            $target[] = ['label' => strtoupper($heading), 'amount' => null, 'isHeading' => true];
            ksort($accounts);
            foreach ($accounts as $name => $amt) {
                $val = round((float) $amt, 2);
                if (!$showZeroRows && $val == 0.0) {
                    continue;
                }
                $target[] = ['label' => $name, 'amount' => $val];
            }
            $target[] = ['label' => 'TOTAL ' . strtoupper($heading), 'amount' => round($total, 2), 'isSubtotal' => true];
        };

        $leftRows = [];
        $appendGroup($leftRows, 'Current Liabilities', array_merge($b['accounts_payable'], $b['other_current_liability']), $t['current_liabilities']);
        $appendGroup($leftRows, 'Non Current Liabilities', $b['non_current_liability'], $t['non_current_liabilities']);
        $appendGroup($leftRows, 'Other Liabilities', $b['other_liability'], $t['other_liabilities']);
        $leftRows[] = ['label' => 'TOTAL LIABILITIES', 'amount' => $t['total_liabilities'], 'isSubtotal' => true];
        $appendGroup($leftRows, 'Equities', $b['equity'], $t['equities']);
        $leftRows[] = ['label' => 'TOTAL LIABILITIES & EQUITIES', 'amount' => $t['total_liabilities_and_equities'], 'isTotal' => true];

        $rightRows = [];
        $appendGroup($rightRows, 'Cash and Cash Equivalents', array_merge($b['cash'], $b['bank']), $t['cash_and_equivalents']);
        $appendGroup($rightRows, 'Accounts Receivable', $b['accounts_receivable'], $t['accounts_receivable']);
        $appendGroup($rightRows, 'Other Current Assets', array_merge($b['inventory'], $b['other_current_asset']), $t['other_current_assets']);
        $rightRows[] = ['label' => 'TOTAL CURRENT ASSETS', 'amount' => $t['current_assets'], 'isSubtotal' => true];
        $appendGroup($rightRows, 'Fixed Assets', $b['fixed_asset'], $t['fixed_assets']);
        $appendGroup($rightRows, 'Non Current Assets', $b['non_current_asset'], $t['non_current_assets']);
        $appendGroup($rightRows, 'Other Assets', $b['other_asset'], $t['other_assets']);
        $rightRows[] = ['label' => 'TOTAL ASSETS', 'amount' => $t['total_assets'], 'isTotal' => true];

        return [
            'id'              => 'r6',
            'type'            => 'horizontal_t',
            'report_name'     => 'Horizontal Balance Sheet',
            'title'           => 'Horizontal Balance Sheet',
            'module'          => 'BUSINESS OVERVIEW',
            'company_name'    => $companyName,
            'basis'           => $basis,
            'date_range'      => $dateRangeKey,
            'as_of_date'      => $asOfDate->format('Y-m-d'),
            'display_period'  => 'As of ' . $asOfDate->format('d/m/Y'),
            'periodLabel'     => 'As of ' . $asOfDate->format('d/m/Y'),
            'base_currency'   => $baseCurrency,
            'currency_symbol' => $currencySymbol,
            'leftHeader'      => 'Liabilities & Equities',
            'rightHeader'     => 'Assets',
            'leftRows'        => $leftRows,
            'rightRows'       => $rightRows,
            'leftTotal'       => $t['total_liabilities_and_equities'],
            'rightTotal'      => $t['total_assets'],
            'summary'         => $t,
            'chart'           => [
                ['label' => 'Assets', 'value' => $t['total_assets']],
                ['label' => 'Liabilities & Equities', 'value' => $t['total_liabilities_and_equities']],
            ],
            'footer_note'     => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    /**
     * Build Balance Sheet (Schedule III) (`r7`).
     */
    public function buildBalanceSheetScheduleIii(
        array $currentSnapshot,
        ?array $previousSnapshot,
        Carbon $asOfDate,
        ?Carbon $prevAsOfDate,
        string $companyName,
        string $baseCurrency,
        string $currencySymbol,
        string $basis,
        string $dateRangeKey,
        string $compareWith
    ): array {
        $curr = $this->mapSnapshotToScheduleIii($currentSnapshot);
        $prev = $previousSnapshot ? $this->mapSnapshotToScheduleIii($previousSnapshot) : null;

        $currCol = $asOfDate->format('d/m/Y');
        $prevCol = $prevAsOfDate ? $prevAsOfDate->format('d/m/Y') : 'PREVIOUS';

        $makeRow = function (string $label, ?string $key, array $flags = [], string $note = '') use ($curr, $prev): array {
            return array_merge([
                'label'    => $label,
                'note'     => $note,
                'current'  => $key !== null ? round((float) ($curr[$key] ?? 0.0), 2) : null,
                'previous' => $key !== null ? round((float) ($prev[$key] ?? 0.0), 2) : null,
            ], $flags);
        };

        $rows = [
            $makeRow('EQUITY AND LIABILITIES', null, ['isHeading' => true]),
            $makeRow("1. Shareholders' funds", null, ['isHeading' => true]),
            $makeRow('a. Share Capital', 'share_capital', ['indent' => 1]),
            $makeRow('b. Reserves and Surplus', 'reserves_surplus', ['indent' => 1]),
            $makeRow('c. Money received against share warrants', 'share_warrants', ['indent' => 1]),
            $makeRow('2. Share application money pending allotment', 'share_application'),
            $makeRow('3. Non-current liabilities', null, ['isHeading' => true]),
            $makeRow('a. Long Term Borrowings', 'long_term_borrowings', ['indent' => 1]),
            $makeRow('b. Deferred Tax Liabilities (Net)', 'deferred_tax_liabilities', ['indent' => 1]),
            $makeRow('c. Other long term liabilities', 'other_long_term_liabilities', ['indent' => 1]),
            $makeRow('d. Long Term Provisions', 'long_term_provisions', ['indent' => 1]),
            $makeRow('4. Current Liabilities', null, ['isHeading' => true]),
            $makeRow('a. Short-term borrowings', 'short_term_borrowings', ['indent' => 1]),
            $makeRow('b. Trade Payables', 'trade_payables', ['indent' => 1]),
            $makeRow('c. Other Current Liabilities', 'other_current_liabilities', ['indent' => 1]),
            $makeRow('d. Short Term Provisions', 'short_term_provisions', ['indent' => 1]),
            $makeRow('TOTAL EQUITY AND LIABILITIES', 'total_equity_and_liabilities', ['isGrandTotal' => true]),

            $makeRow('ASSETS', null, ['isHeading' => true]),
            $makeRow('1. Non-current assets', null, ['isHeading' => true]),
            $makeRow('a. Fixed Assets', null, ['indent' => 1, 'isHeading' => true]),
            $makeRow('i. Tangible Assets', 'tangible_assets', ['indent' => 2]),
            $makeRow('ii. InTangible Assets', 'intangible_assets', ['indent' => 2]),
            $makeRow('iii. Capital Work-in-progress', 'cwip', ['indent' => 2]),
            $makeRow('iv. InTangible assets under development', 'intangible_under_dev', ['indent' => 2]),
            $makeRow('b. Non-current investments', 'non_current_investments', ['indent' => 1]),
            $makeRow('c. Deferred Tax Assets (Net)', 'deferred_tax_assets', ['indent' => 1]),
            $makeRow('d. Long term loans and advances', 'long_term_loans_advances', ['indent' => 1]),
            $makeRow('e. Other non-current assets', 'other_non_current_assets', ['indent' => 1]),
            $makeRow('2. Current Assets', null, ['isHeading' => true]),
            $makeRow('a. Current Investments', 'current_investments', ['indent' => 1]),
            $makeRow('b. Inventories', 'inventories', ['indent' => 1]),
            $makeRow('c. Trade Receivables', 'trade_receivables', ['indent' => 1]),
            $makeRow('d. Cash and cash equivalents', 'cash_and_equivalents', ['indent' => 1]),
            $makeRow('e. Short term loans and advances', 'short_term_loans_advances', ['indent' => 1]),
            $makeRow('f. Other current assets', 'other_current_assets', ['indent' => 1]),
            $makeRow('TOTAL ASSETS', 'total_assets', ['isGrandTotal' => true]),
        ];

        return [
            'id'                => 'r7',
            'type'              => 'schedule_iii',
            'report_name'       => 'Balance Sheet (Schedule III)',
            'title'             => 'Balance Sheet (Schedule III)',
            'module'            => 'BUSINESS OVERVIEW',
            'company_name'      => $companyName,
            'basis'             => $basis,
            'date_range'        => $dateRangeKey,
            'as_of_date'        => $asOfDate->format('Y-m-d'),
            'display_period'    => 'As at ' . $currCol,
            'periodLabel'       => 'As at ' . $currCol,
            'compare_with'      => $compareWith,
            'comparison_period' => $prevAsOfDate ? ('As at ' . $prevCol) : null,
            'base_currency'     => $baseCurrency,
            'currency_symbol'   => $currencySymbol,
            'columns'           => ['PARTICULARS', 'NOTE NO.', $currCol, $prevCol],
            'rows'              => $rows,
            'summary'           => $curr,
            'previous_summary'  => $prev,
            'chart'             => [],
            'footer_note'       => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    private function mapSnapshotToScheduleIii(array $snapshot): array
    {
        $b = $snapshot['buckets'];
        $t = $snapshot['totals'];

        $shareCapital = 0.0;
        $reserves = 0.0;
        foreach (($b['equity'] ?? []) as $name => $amt) {
            $norm = strtolower((string) $name);
            if (str_contains($norm, 'capital') || str_contains($norm, "owner's equity")) {
                $shareCapital += (float) $amt;
            } else {
                $reserves += (float) $amt;
            }
        }

        $tangible = 0.0;
        $intangible = 0.0;
        foreach (($b['fixed_asset'] ?? []) as $name => $amt) {
            $norm = strtolower((string) $name);
            if (str_contains($norm, 'intangible') || str_contains($norm, 'software') || str_contains($norm, 'patent') || str_contains($norm, 'goodwill')) {
                $intangible += (float) $amt;
            } else {
                $tangible += (float) $amt;
            }
        }

        $shortTermLoans = 0.0;
        $otherCurrAssets = 0.0;
        foreach (($b['other_current_asset'] ?? []) as $name => $amt) {
            $norm = strtolower((string) $name);
            if (str_contains($norm, 'advance') || str_contains($norm, 'loan')) {
                $shortTermLoans += (float) $amt;
            } else {
                $otherCurrAssets += (float) $amt;
            }
        }

        return [
            'share_capital'                => $shareCapital,
            'reserves_surplus'             => $reserves,
            'share_warrants'               => 0.0,
            'share_application'            => 0.0,
            'long_term_borrowings'         => (float) $t['non_current_liabilities'],
            'deferred_tax_liabilities'     => 0.0,
            'other_long_term_liabilities'  => (float) $t['other_liabilities'],
            'long_term_provisions'         => 0.0,
            'short_term_borrowings'        => 0.0,
            'trade_payables'               => (float) $t['accounts_payable'],
            'other_current_liabilities'    => (float) $t['other_current_liabilities'],
            'short_term_provisions'        => 0.0,
            'total_equity_and_liabilities' => (float) $t['total_liabilities_and_equities'],
            'tangible_assets'              => $tangible,
            'intangible_assets'            => $intangible,
            'cwip'                         => 0.0,
            'intangible_under_dev'         => 0.0,
            'non_current_investments'      => 0.0,
            'deferred_tax_assets'          => 0.0,
            'long_term_loans_advances'     => (float) $t['non_current_assets'],
            'other_non_current_assets'     => (float) $t['other_assets'],
            'current_investments'          => 0.0,
            'inventories'                  => (float) $t['inventory'],
            'trade_receivables'            => (float) $t['accounts_receivable'],
            'cash_and_equivalents'         => (float) $t['cash_and_equivalents'],
            'short_term_loans_advances'    => $shortTermLoans,
            'other_current_assets'         => $otherCurrAssets,
            'total_assets'                 => (float) $t['total_assets'],
        ];
    }

    private function mapAccountTypeToBucket(string $accountType): ?string
    {
        return match (strtolower(trim($accountType))) {
            'cash' => 'cash',
            'bank' => 'bank',
            'accounts receivable' => 'accounts_receivable',
            'stock' => 'inventory',
            'other current asset', 'payment clearing' => 'other_current_asset',
            'fixed asset' => 'fixed_asset',
            'non current asset' => 'non_current_asset',
            'other asset' => 'other_asset',
            'accounts payable' => 'accounts_payable',
            'other current liability', 'credit card', 'overseas tax payable' => 'other_current_liability',
            'long term liability', 'non current liability' => 'non_current_liability',
            'other liability' => 'other_liability',
            'equity' => 'equity',
            default => null,
        };
    }

    private function addBucket(array &$buckets, string $bucketKey, string $name, float $amount): void
    {
        if (!isset($buckets[$bucketKey][$name])) {
            $buckets[$bucketKey][$name] = 0.0;
        }
        $buckets[$bucketKey][$name] += $amount;
    }
}

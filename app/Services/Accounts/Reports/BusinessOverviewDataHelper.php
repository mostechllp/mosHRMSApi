<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsBankAccount;
use App\Models\AccountsBankTransaction;
use App\Models\AccountsBill;
use App\Models\AccountsBillPayment;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsCreditNote;
use App\Models\AccountsCurrencyAdjustment;
use App\Models\AccountsExpense;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoicePayment;
use App\Models\AccountsManualJournalLine;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsVendorCredit;
use App\Models\PaymentReceipt;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared bulk-prefetching and point-in-time accounting engine for Business Overview reports
 * (Horizontal P&L, Business Performance Ratios, and Movement of Equity).
 *
 * Avoids N+1/per-month query loops and prevents double-counting published manual journals
 * whose balances are already mutated on accounts_chart_of_accounts.balance.
 */
class BusinessOverviewDataHelper
{
    public const COGS_ACCOUNTS = [
        'cost of goods sold',
        'inventory',
        'job costing',
        'purchases',
        'materials',
        'subcontractor',
    ];

    public const PURCHASE_ACCOUNTS = [
        'purchases',
        'inventory asset',
        'inventory',
        'stock',
        'merchandise purchases',
        'purchases of stock in trade',
    ];

    public const NON_OPERATING_INCOME_ACCOUNTS = [
        'interest income',
        'late fee income',
        'dividend income',
        'exchange gain',
        'foreign exchange gain',
    ];

    public const NON_OPERATING_EXPENSE_ACCOUNTS = [
        'bank fees and charges',
        'bank charges',
        'bad debt',
        'interest expense',
        'exchange loss',
        'foreign exchange loss',
    ];

    /**
     * Resolve fiscal year start date for a given date (defaults to April 1 for India FY).
     */
    public function fiscalYearStartFor(Carbon $date, int $fyStartMonth = 4): Carbon
    {
        $month = max(1, min(12, $fyStartMonth));
        $year = $date->month < $month ? $date->year - 1 : $date->year;

        return Carbon::create($year, $month, 1)->startOfDay();
    }

    /**
     * Resolve fiscal year end date for a given date.
     */
    public function fiscalYearEndFor(Carbon $date, int $fyStartMonth = 4): Carbon
    {
        return $this->fiscalYearStartFor($date, $fyStartMonth)->addYear()->subDay()->endOfDay();
    }

    /**
     * Resolve date range key using fiscal year for this_year / last_year when requested.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function resolveFiscalDateRange(
        string $key,
        ?string $customStart,
        ?string $customEnd,
        int $fyStartMonth = 4
    ): array {
        $parsedStart = $this->parseDate($customStart);
        $parsedEnd = $this->parseDate($customEnd);

        if ($key === 'custom' && $parsedStart && $parsedEnd) {
            return [$parsedStart, $parsedEnd];
        }

        $now = Carbon::today();
        $thisFyStart = $this->fiscalYearStartFor($now, $fyStartMonth);
        $thisFyEnd = $this->fiscalYearEndFor($now, $fyStartMonth)->startOfDay();

        return match ($key) {
            'today'          => [$now->copy(), $now->copy()],
            'yesterday'      => [$now->copy()->subDay(), $now->copy()->subDay()],
            'this_week'      => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'last_week'      => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'this_month'     => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'last_month'     => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_quarter'   => [$now->copy()->startOfQuarter(), $now->copy()->endOfQuarter()],
            'last_quarter'   => [$now->copy()->subQuarterNoOverflow()->startOfQuarter(), $now->copy()->subQuarterNoOverflow()->endOfQuarter()],
            'this_year'      => [$thisFyStart, $thisFyEnd],
            'last_year',
            'previous_year'  => [$thisFyStart->copy()->subYear(), $thisFyStart->copy()->subDay()],
            'last_12_months' => [$now->copy()->subMonthsNoOverflow(11)->startOfMonth(), $now->copy()->endOfMonth()],
            'last_6_months'  => [$now->copy()->subMonthsNoOverflow(5)->startOfMonth(), $now->copy()->endOfMonth()],
            default          => $parsedStart && $parsedEnd
                ? [$parsedStart, $parsedEnd]
                : [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
        };
    }

    public function parseDate(?string $value): ?Carbon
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

    /**
     * Prefetch all Balance Sheet / Equity / Stock data once up to $maxDate.
     */
    public function loadSnapshotDataset(?int $companyId, Carbon $maxDate, string $basis): array
    {
        $maxStr = $maxDate->format('Y-m-d');
        $allowedMethods = $this->allowedJournalMethods($basis);

        // 1. Chart of Accounts + reconstruct pre-journal opening balance
        $coaRecords = [];
        $coaById = [];
        $coaByName = [];
        if (Schema::hasTable('accounts_chart_of_accounts')) {
            $accounts = $this->scopeCompany(AccountsChartOfAccount::query(), $companyId)
                ->where(fn ($q) => $q->whereNull('status')->orWhereRaw('LOWER(status) != ?', ['inactive']))
                ->get();

            foreach ($accounts as $acc) {
                $rec = [
                    'id'               => (int) $acc->id,
                    'account_name'     => (string) $acc->account_name,
                    'account_type'     => (string) $acc->account_type,
                    'account_category' => strtolower((string) $acc->account_category),
                    'description'      => (string) ($acc->description ?? ''),
                    'current_balance'  => (float) $acc->balance,
                    'base_balance'     => (float) $acc->balance,
                    'bucket'           => $this->mapAccountTypeToBucket((string) $acc->account_type),
                ];
                $coaRecords[$acc->id] = $rec;
                $coaById[$acc->id] = $rec;
                $coaByName[strtolower(trim($rec['account_name']))] = (int) $acc->id;
            }
        }

        // Subtract all published manual journal impacts from current_balance so we never double-count
        // or leak post-asOfDate journals into historical snapshots.
        $journalLines = [];
        if (Schema::hasTable('accounts_manual_journal_lines') && Schema::hasTable('accounts_manual_journals')) {
            $allLines = AccountsManualJournalLine::with(['journal', 'account'])
                ->whereHas('journal', function ($q) use ($companyId) {
                    $this->scopeCompany($q, $companyId)
                        ->whereNotNull('status')
                        ->whereRaw('LOWER(status) = ?', ['published']);
                })
                ->get();

            foreach ($allLines as $line) {
                $journal = $line->journal;
                if (!$journal) {
                    continue;
                }
                $accId = $line->account_id ?: ($coaByName[strtolower(trim((string) $line->account_name))] ?? null);
                $accMeta = $accId && isset($coaRecords[$accId]) ? $coaRecords[$accId] : null;
                $accCategory = $accMeta
                    ? $accMeta['account_category']
                    : strtolower((string) ($line->account?->account_category ?? ''));

                $debit = (float) ($line->base_debit ?: $line->debit);
                $credit = (float) ($line->base_credit ?: $line->credit);
                $isDebitNormal = in_array($accCategory, ['asset', 'expense'], true);
                $impact = $isDebitNormal ? ($debit - $credit) : ($credit - $debit);

                // Undo impact from COA current_balance if line had account_id (applied by ManualJournalApiController)
                if ($line->account_id && isset($coaRecords[$line->account_id])) {
                    $coaRecords[$line->account_id]['base_balance'] -= $impact;
                }

                $jDate = Carbon::parse($journal->journal_date)->format('Y-m-d');
                if ($jDate <= $maxStr && in_array((string) $journal->reporting_method, $allowedMethods, true)) {
                    $bucket = $accMeta['bucket'] ?? $this->mapAccountTypeToBucket((string) ($line->account?->account_type ?? ''));
                    $journalLines[] = [
                        'date'         => $jDate,
                        'account_id'   => $accId,
                        'account_name' => $accMeta['account_name'] ?? (string) $line->account_name,
                        'description'  => $accMeta['description'] ?? (string) ($line->description ?? ''),
                        'bucket'       => $bucket,
                        'delta'        => $impact,
                    ];
                }
            }
        }

        // 2. Bank Accounts & Bank Transactions up to $maxDate
        $bankTxns = [];
        if (Schema::hasTable('accounts_bank_accounts') && Schema::hasTable('accounts_bank_transactions')) {
            $banks = $this->scopeCompany(AccountsBankAccount::query(), $companyId)
                ->where('is_active', true)
                ->get()
                ->keyBy('id');

            if ($banks->isNotEmpty()) {
                $txns = AccountsBankTransaction::query()
                    ->whereIn('bank_account_id', $banks->keys()->all())
                    ->whereDate('transaction_date', '<=', $maxStr)
                    ->where(fn ($q) => $q->whereNull('status')->orWhereRaw('LOWER(status) != ?', ['void']))
                    ->get();

                foreach ($txns as $txn) {
                    $bank = $banks->get($txn->bank_account_id);
                    if (!$bank) {
                        continue;
                    }
                    $tType = strtolower((string) $txn->transaction_type);
                    $amt = (float) $txn->amount;
                    $signed = in_array($tType, ['credit', 'deposit', 'inflow', 'receipt'], true) ? $amt : -$amt;

                    $bankTxns[] = [
                        'date'   => Carbon::parse($txn->transaction_date)->format('Y-m-d'),
                        'name'   => (string) ($bank->account_name ?: $bank->bank_name ?: 'Bank Account'),
                        'bucket' => strtolower((string) $bank->account_type) === 'cash' ? 'cash' : 'bank',
                        'amount' => $signed,
                    ];
                }
            }
        }

        // 3. Open AR / AP items (Accrual) up to $maxDate
        $invoices = [];
        $bills = [];
        if ($basis === 'Accrual') {
            if (Schema::hasTable('accounts_invoices')) {
                $invRows = $this->scopeCompany(AccountsInvoice::query(), $companyId)
                    ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled', 'paid']))
                    ->whereDate('invoice_date', '<=', $maxStr)
                    ->select(['invoice_date', 'balance_due'])
                    ->get();

                foreach ($invRows as $r) {
                    $invoices[] = [
                        'date'        => Carbon::parse($r->invoice_date)->format('Y-m-d'),
                        'balance_due' => (float) $r->balance_due,
                    ];
                }
            }

            if (Schema::hasTable('accounts_bills')) {
                $billRows = $this->scopeCompany(AccountsBill::query(), $companyId)
                    ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled', 'paid']))
                    ->whereDate('bill_date', '<=', $maxStr)
                    ->select(['bill_date', 'balance_due'])
                    ->get();

                foreach ($billRows as $r) {
                    $bills[] = [
                        'date'        => Carbon::parse($r->bill_date)->format('Y-m-d'),
                        'balance_due' => (float) $r->balance_due,
                    ];
                }
            }
        }

        return [
            'coa'           => $coaRecords,
            'journal_lines' => $journalLines,
            'bank_txns'     => $bankTxns,
            'invoices'      => $invoices,
            'bills'         => $bills,
        ];
    }

    /**
     * Compute Balance Sheet snapshot as of $asOfDate from prefetched dataset.
     */
    public function computeSnapshotAt(array $dataset, Carbon $asOfDate, float $currentYearEarnings = 0.0): array
    {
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

        foreach ($dataset['coa'] as $acc) {
            if ($acc['bucket'] && round($acc['base_balance'], 2) != 0.0) {
                $this->addBucket($buckets, $acc['bucket'], $acc['account_name'], $acc['base_balance']);
            }
        }

        foreach ($dataset['journal_lines'] as $jl) {
            if ($jl['date'] <= $asOfStr && $jl['bucket'] && $jl['delta'] != 0.0) {
                $this->addBucket($buckets, $jl['bucket'], $jl['account_name'], $jl['delta']);
            }
        }

        foreach ($dataset['bank_txns'] as $bt) {
            if ($bt['date'] <= $asOfStr && $bt['amount'] != 0.0) {
                $this->addBucket($buckets, $bt['bucket'], $bt['name'], $bt['amount']);
            }
        }

        $arSum = 0.0;
        foreach ($dataset['invoices'] as $inv) {
            if ($inv['date'] <= $asOfStr) {
                $arSum += $inv['balance_due'];
            }
        }
        if ($arSum != 0.0) {
            $this->addBucket($buckets, 'accounts_receivable', 'Accounts Receivable', $arSum);
        }

        $apSum = 0.0;
        foreach ($dataset['bills'] as $bill) {
            if ($bill['date'] <= $asOfStr) {
                $apSum += $bill['balance_due'];
            }
        }
        if ($apSum != 0.0) {
            $this->addBucket($buckets, 'accounts_payable', 'Accounts Payable', $apSum);
        }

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

        return [
            'buckets' => $buckets,
            'totals'  => [
                'cash'                           => $cashTotal,
                'bank'                           => $bankTotal,
                'cash_and_equivalents'           => $cashAndEqTotal,
                'accounts_receivable'            => $arTotal,
                'inventory'                      => $invTotal,
                'other_current_assets'           => $otherCurrAssetTotal,
                'current_assets'                 => $currentAssetsTotal,
                'non_current_assets'             => $nonCurrAssetTotal,
                'fixed_assets'                   => $fixedAssetTotal,
                'other_assets'                   => $otherAssetTotal,
                'total_assets'                   => $totalAssets,
                'accounts_payable'               => $apTotal,
                'other_current_liabilities'      => $otherCurrLiabTotal,
                'current_liabilities'            => $currentLiabTotal,
                'non_current_liabilities'        => $nonCurrLiabTotal,
                'other_liabilities'              => $otherLiabTotal,
                'total_liabilities'              => $totalLiabilities,
                'equities'                       => $totalEquities,
                'total_liabilities_and_equities' => round($totalLiabilities + $totalEquities, 2),
            ],
        ];
    }

    /**
     * Get Stock-type balance as of $asOfDate from prefetched snapshot dataset.
     */
    public function getStockBalanceAt(array $dataset, Carbon $asOfDate): float
    {
        $asOfStr = $asOfDate->format('Y-m-d');
        $total = 0.0;

        foreach ($dataset['coa'] as $acc) {
            if ($acc['bucket'] === 'inventory') {
                $total += $acc['base_balance'];
            }
        }
        foreach ($dataset['journal_lines'] as $jl) {
            if ($jl['date'] <= $asOfStr && $jl['bucket'] === 'inventory') {
                $total += $jl['delta'];
            }
        }

        return round($total, 2);
    }

    /**
     * Prefetch all P&L events once across [$minDate, $maxDate] for fast in-memory slicing.
     */
    public function loadPnlDataset(
        ?int $companyId,
        Carbon $minDate,
        Carbon $maxDate,
        string $basis,
        array $filters = []
    ): array {
        $minStr = $minDate->format('Y-m-d');
        $maxStr = $maxDate->format('Y-m-d');
        $customerId = $filters['customer_id'] ?? null;
        $vendorId = $filters['vendor_id'] ?? null;
        $project = $filters['project'] ?? null;

        // Build COA lookup for classifying Stock/Purchase/Manual Journal accounts
        $coaById = [];
        $coaByName = [];
        if (Schema::hasTable('accounts_chart_of_accounts')) {
            $accounts = $this->scopeCompany(AccountsChartOfAccount::query(), $companyId)->get();
            foreach ($accounts as $acc) {
                $coaById[$acc->id] = $acc;
                $coaByName[strtolower(trim((string) $acc->account_name))] = $acc;
            }
        }

        $events = [];

        if ($basis === 'Accrual') {
            // 1. Invoices
            if (Schema::hasTable('accounts_invoices')) {
                $invoices = $this->scopeCompany(AccountsInvoice::with(['items.item']), $companyId)
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled']))
                    ->whereDate('invoice_date', '>=', $minStr)
                    ->whereDate('invoice_date', '<=', $maxStr)
                    ->get();

                foreach ($invoices as $inv) {
                    $date = Carbon::parse($inv->invoice_date)->format('Y-m-d');
                    if ($inv->items->isEmpty()) {
                        $net = (float) ($inv->subtotal ?: ((float) $inv->total - (float) ($inv->tax_total ?? 0))) - (float) ($inv->discount_amount ?? 0);
                        $events[] = ['date' => $date, 'bucket' => 'operating_income', 'account' => 'Sales', 'amount' => $net, 'kind' => 'income'];
                    } else {
                        foreach ($inv->items as $item) {
                            $accName = $item->item?->sales_account ?: 'Sales';
                            $events[] = ['date' => $date, 'bucket' => $this->classifyIncomeAccount($accName), 'account' => $accName, 'amount' => (float) $item->amount, 'kind' => 'income'];
                        }
                        if ((float) ($inv->discount_amount ?? 0) > 0) {
                            $events[] = ['date' => $date, 'bucket' => 'operating_income', 'account' => 'Discount', 'amount' => -1 * (float) $inv->discount_amount, 'kind' => 'income'];
                        }
                        if ((float) ($inv->adjustment ?? 0) != 0.0) {
                            $events[] = ['date' => $date, 'bucket' => 'operating_income', 'account' => 'Other Charges', 'amount' => (float) $inv->adjustment, 'kind' => 'income'];
                        }
                    }
                }
            }

            // 2. Credit Notes
            if (!$vendorId && Schema::hasTable('accounts_credit_notes')) {
                $creditNotes = $this->scopeCompany(AccountsCreditNote::with(['items.item']), $companyId)
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled']))
                    ->whereDate('credit_note_date', '>=', $minStr)
                    ->whereDate('credit_note_date', '<=', $maxStr)
                    ->get();

                foreach ($creditNotes as $cn) {
                    $date = Carbon::parse($cn->credit_note_date)->format('Y-m-d');
                    if ($cn->items->isEmpty()) {
                        $net = (float) ($cn->subtotal ?: ((float) $cn->total - (float) ($cn->gst_total ?? 0))) - (float) ($cn->discount_amount ?? 0);
                        $events[] = ['date' => $date, 'bucket' => 'operating_income', 'account' => 'Sales', 'amount' => -$net, 'kind' => 'income'];
                    } else {
                        foreach ($cn->items as $cnItem) {
                            $accName = $cnItem->account ?: ($cnItem->item?->sales_account ?: 'Sales');
                            $events[] = ['date' => $date, 'bucket' => $this->classifyIncomeAccount($accName), 'account' => $accName, 'amount' => -1 * (float) $cnItem->amount, 'kind' => 'income'];
                        }
                        if ((float) ($cn->discount_amount ?? 0) > 0) {
                            $events[] = ['date' => $date, 'bucket' => 'operating_income', 'account' => 'Discount', 'amount' => (float) $cn->discount_amount, 'kind' => 'income'];
                        }
                    }
                }
            }

            // 3. Bills
            if (!$customerId && Schema::hasTable('accounts_bills')) {
                $bills = $this->scopeCompany(AccountsBill::with(['items.item']), $companyId)
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled']))
                    ->whereDate('bill_date', '>=', $minStr)
                    ->whereDate('bill_date', '<=', $maxStr)
                    ->get();

                foreach ($bills as $bill) {
                    $date = Carbon::parse($bill->bill_date)->format('Y-m-d');
                    if ($bill->items->isEmpty()) {
                        $net = (float) ($bill->subtotal ?: ((float) $bill->total - (float) ($bill->tax_total ?? 0))) - (float) ($bill->discount_amount ?? 0);
                        $events[] = ['date' => $date, 'bucket' => 'cost_of_goods_sold', 'account' => 'Cost of Goods Sold', 'amount' => $net, 'kind' => 'bill'];
                    } else {
                        $billSubtotal = (float) $bill->items->sum('amount');
                        $billDiscount = (float) ($bill->discount_amount ?? 0);
                        foreach ($bill->items as $bItem) {
                            $accName = $bItem->account ?: ($bItem->item?->purchase_account ?: 'Cost of Goods Sold');
                            $amt = (float) $bItem->amount;
                            if ($billDiscount > 0 && $billSubtotal > 0) {
                                $amt -= $billDiscount * ($amt / $billSubtotal);
                            }
                            $kind = $this->isPurchaseAccount($accName, $coaByName) ? 'purchase' : 'bill';
                            $events[] = ['date' => $date, 'bucket' => $this->classifyExpenseAccount($accName), 'account' => $accName, 'amount' => $amt, 'kind' => $kind];
                        }
                    }
                }
            }

            // 4. Vendor Credits
            if (!$customerId && Schema::hasTable('accounts_vendor_credits')) {
                $vcs = $this->scopeCompany(AccountsVendorCredit::with(['items.item']), $companyId)
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled']))
                    ->whereDate('vendor_credit_date', '>=', $minStr)
                    ->whereDate('vendor_credit_date', '<=', $maxStr)
                    ->get();

                foreach ($vcs as $vc) {
                    $date = Carbon::parse($vc->vendor_credit_date)->format('Y-m-d');
                    if ($vc->items->isEmpty()) {
                        $net = (float) ($vc->subtotal ?: ((float) $vc->total - (float) ($vc->tax_amount ?? 0))) - (float) ($vc->discount_amount ?? 0);
                        $events[] = ['date' => $date, 'bucket' => 'cost_of_goods_sold', 'account' => 'Cost of Goods Sold', 'amount' => -$net, 'kind' => 'vendor_credit'];
                    } else {
                        $vcSub = (float) $vc->items->sum('amount');
                        $vcDiscount = (float) ($vc->discount_amount ?? 0);
                        foreach ($vc->items as $vcItem) {
                            $accName = $vcItem->account ?: ($vcItem->item?->purchase_account ?: 'Cost of Goods Sold');
                            $amt = (float) $vcItem->amount;
                            if ($vcDiscount > 0 && $vcSub > 0) {
                                $amt -= $vcDiscount * ($amt / $vcSub);
                            }
                            $kind = $this->isPurchaseAccount($accName, $coaByName) ? 'vendor_credit_purchase' : 'vendor_credit';
                            $events[] = ['date' => $date, 'bucket' => $this->classifyExpenseAccount($accName), 'account' => $accName, 'amount' => -$amt, 'kind' => $kind];
                        }
                    }
                }
            }

            // 5. Expenses
            if (Schema::hasTable('accounts_expenses')) {
                $expenses = $this->scopeCompany(AccountsExpense::with('items'), $companyId)
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->when($project, fn ($q) => $q->where('project', $project))
                    ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled']))
                    ->whereDate('expense_date', '>=', $minStr)
                    ->whereDate('expense_date', '<=', $maxStr)
                    ->get();

                foreach ($expenses as $exp) {
                    $date = Carbon::parse($exp->expense_date)->format('Y-m-d');
                    if ($exp->items->isEmpty()) {
                        $accName = $exp->expense_account ?: 'Other Expenses';
                        $events[] = ['date' => $date, 'bucket' => $this->classifyExpenseAccount($accName), 'account' => $accName, 'amount' => (float) $exp->amount, 'kind' => 'expense'];
                    } else {
                        foreach ($exp->items as $eItem) {
                            $accName = $eItem->expense_account ?: ($exp->expense_account ?: 'Other Expenses');
                            $events[] = ['date' => $date, 'bucket' => $this->classifyExpenseAccount($accName), 'account' => $accName, 'amount' => (float) $eItem->amount, 'kind' => 'expense'];
                        }
                    }
                }
            }
        } else {
            // CASH BASIS
            $seenPayNums = [];
            if (!$vendorId && Schema::hasTable('accounts_invoice_payments')) {
                $invPays = $this->scopeCompany(AccountsInvoicePayment::with('invoice.items.item'), $companyId)
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->whereDate('payment_date', '>=', $minStr)
                    ->whereDate('payment_date', '<=', $maxStr)
                    ->get();

                foreach ($invPays as $pay) {
                    if ($pay->payment_number) {
                        $seenPayNums[] = $pay->payment_number;
                    }
                    $date = Carbon::parse($pay->payment_date)->format('Y-m-d');
                    $inv = $pay->invoice;
                    $payAmt = (float) $pay->amount;

                    if (!$inv || $inv->items->isEmpty() || (float) $inv->total <= 0) {
                        $events[] = ['date' => $date, 'bucket' => 'operating_income', 'account' => 'Sales', 'amount' => $payAmt, 'kind' => 'income'];
                    } else {
                        $invSum = (float) $inv->items->sum('amount');
                        if ($invSum <= 0) {
                            $events[] = ['date' => $date, 'bucket' => 'operating_income', 'account' => 'Sales', 'amount' => $payAmt, 'kind' => 'income'];
                        } else {
                            $nonTaxRatio = min(1.0, max(0.0, ((float) $inv->total - (float) ($inv->tax_total ?? 0)) / (float) $inv->total));
                            $netCash = $payAmt * $nonTaxRatio;
                            foreach ($inv->items as $item) {
                                $share = $netCash * ((float) $item->amount / $invSum);
                                $accName = $item->item?->sales_account ?: 'Sales';
                                $events[] = ['date' => $date, 'bucket' => $this->classifyIncomeAccount($accName), 'account' => $accName, 'amount' => $share, 'kind' => 'income'];
                            }
                        }
                    }
                }
            }

            if (!$vendorId && Schema::hasTable('payment_receipts')) {
                $receipts = $this->scopeCompany(PaymentReceipt::query(), $companyId)
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled']))
                    ->whereDate('payment_date', '>=', $minStr)
                    ->whereDate('payment_date', '<=', $maxStr)
                    ->get();

                foreach ($receipts as $rc) {
                    if ($rc->payment_number && in_array($rc->payment_number, $seenPayNums, true)) {
                        continue;
                    }
                    $netReceived = max(0.0, (float) $rc->amount_received - (float) ($rc->refunded_amount ?? 0));
                    if ($netReceived > 0) {
                        $events[] = ['date' => Carbon::parse($rc->payment_date)->format('Y-m-d'), 'bucket' => 'operating_income', 'account' => 'Sales', 'amount' => $netReceived, 'kind' => 'income'];
                    }
                }
            }

            $seenBillPayNums = [];
            if (!$customerId && Schema::hasTable('accounts_bill_payments')) {
                $billPays = $this->scopeCompany(AccountsBillPayment::with('bill.items.item'), $companyId)
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->whereDate('payment_date', '>=', $minStr)
                    ->whereDate('payment_date', '<=', $maxStr)
                    ->get();

                foreach ($billPays as $bp) {
                    if ($bp->payment_number) {
                        $seenBillPayNums[] = $bp->payment_number;
                    }
                    $date = Carbon::parse($bp->payment_date)->format('Y-m-d');
                    $bill = $bp->bill;
                    $payAmt = (float) $bp->amount;

                    if (!$bill || $bill->items->isEmpty() || (float) $bill->items->sum('amount') <= 0) {
                        $events[] = ['date' => $date, 'bucket' => 'cost_of_goods_sold', 'account' => 'Cost of Goods Sold', 'amount' => $payAmt, 'kind' => 'bill'];
                    } else {
                        $itemsSum = (float) $bill->items->sum('amount');
                        $nonTaxRatio = (float) $bill->total > 0 ? min(1.0, max(0.0, ((float) $bill->total - (float) ($bill->tax_total ?? 0)) / (float) $bill->total)) : 1.0;
                        $netPaid = $payAmt * $nonTaxRatio;
                        foreach ($bill->items as $bItem) {
                            $share = $netPaid * ((float) $bItem->amount / $itemsSum);
                            $accName = $bItem->account ?: ($bItem->item?->purchase_account ?: 'Cost of Goods Sold');
                            $kind = $this->isPurchaseAccount($accName, $coaByName) ? 'purchase' : 'bill';
                            $events[] = ['date' => $date, 'bucket' => $this->classifyExpenseAccount($accName), 'account' => $accName, 'amount' => $share, 'kind' => $kind];
                        }
                    }
                }
            }

            if (!$customerId && Schema::hasTable('accounts_payments_made')) {
                $pms = $this->scopeCompany(AccountsPaymentMade::query(), $companyId)
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled']))
                    ->whereDate('payment_date', '>=', $minStr)
                    ->whereDate('payment_date', '<=', $maxStr)
                    ->get();

                foreach ($pms as $pm) {
                    if ($pm->payment_number && in_array($pm->payment_number, $seenBillPayNums, true)) {
                        continue;
                    }
                    $netPaid = max(0.0, (float) $pm->amount_paid - (float) ($pm->refunded_amount ?? 0));
                    if ($netPaid > 0) {
                        $events[] = ['date' => Carbon::parse($pm->payment_date)->format('Y-m-d'), 'bucket' => 'cost_of_goods_sold', 'account' => 'Cost of Goods Sold', 'amount' => $netPaid, 'kind' => 'bill'];
                    }
                }
            }

            if (Schema::hasTable('accounts_expenses')) {
                $paidExp = $this->scopeCompany(AccountsExpense::with('items'), $companyId)
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->when($project, fn ($q) => $q->where('project', $project))
                    ->whereNotNull('status')
                    ->whereRaw('LOWER(status) = ?', ['paid'])
                    ->whereDate('expense_date', '>=', $minStr)
                    ->whereDate('expense_date', '<=', $maxStr)
                    ->get();

                foreach ($paidExp as $exp) {
                    $date = Carbon::parse($exp->expense_date)->format('Y-m-d');
                    if ($exp->items->isEmpty()) {
                        $accName = $exp->expense_account ?: 'Other Expenses';
                        $events[] = ['date' => $date, 'bucket' => $this->classifyExpenseAccount($accName), 'account' => $accName, 'amount' => (float) $exp->amount, 'kind' => 'expense'];
                    } else {
                        foreach ($exp->items as $eItem) {
                            $accName = $eItem->expense_account ?: ($exp->expense_account ?: 'Other Expenses');
                            $events[] = ['date' => $date, 'bucket' => $this->classifyExpenseAccount($accName), 'account' => $accName, 'amount' => (float) $eItem->amount, 'kind' => 'expense'];
                        }
                    }
                }
            }
        }

        // Bank charges from Payment Receipts
        if (!$vendorId && Schema::hasTable('payment_receipts')) {
            $chargeRows = $this->scopeCompany(PaymentReceipt::query(), $companyId)
                ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled']))
                ->whereDate('payment_date', '>=', $minStr)
                ->whereDate('payment_date', '<=', $maxStr)
                ->where('bank_charges', '>', 0)
                ->select(['payment_date', 'bank_charges'])
                ->get();

            foreach ($chargeRows as $cr) {
                $events[] = [
                    'date'    => Carbon::parse($cr->payment_date)->format('Y-m-d'),
                    'bucket'  => 'non_operating_expense',
                    'account' => 'Bank Fees and Charges',
                    'amount'  => (float) $cr->bank_charges,
                    'kind'    => 'expense',
                ];
            }
        }

        // Currency Adjustments
        if (!$customerId && !$vendorId && Schema::hasTable('accounts_currency_adjustments')) {
            $adjustments = $this->scopeCompany(AccountsCurrencyAdjustment::query(), $companyId)
                ->whereDate('adjustment_date', '>=', $minStr)
                ->whereDate('adjustment_date', '<=', $maxStr)
                ->get();

            foreach ($adjustments as $adj) {
                $date = Carbon::parse($adj->adjustment_date)->format('Y-m-d');
                $gl = (float) ($adj->gain_loss ?? 0);
                if ($gl > 0) {
                    $events[] = ['date' => $date, 'bucket' => 'non_operating_income', 'account' => 'Exchange Gain', 'amount' => $gl, 'kind' => 'income'];
                } elseif ($gl < 0) {
                    $events[] = ['date' => $date, 'bucket' => 'non_operating_expense', 'account' => 'Exchange Loss', 'amount' => abs($gl), 'kind' => 'expense'];
                }
            }
        }

        // Published Manual Journal Lines on Income / Expense / Stock accounts
        if (!$customerId && !$vendorId && !$project && Schema::hasTable('accounts_manual_journal_lines') && Schema::hasTable('accounts_manual_journals')) {
            $allowedMethods = $this->allowedJournalMethods($basis);
            $jLines = AccountsManualJournalLine::with(['journal', 'account'])
                ->whereHas('journal', function ($q) use ($companyId, $minStr, $maxStr, $allowedMethods) {
                    $this->scopeCompany($q, $companyId)
                        ->whereNotNull('status')
                        ->whereRaw('LOWER(status) = ?', ['published'])
                        ->whereIn('reporting_method', $allowedMethods)
                        ->whereDate('journal_date', '>=', $minStr)
                        ->whereDate('journal_date', '<=', $maxStr);
                })
                ->get();

            foreach ($jLines as $line) {
                $journal = $line->journal;
                if (!$journal) {
                    continue;
                }
                $acc = $line->account ?: ($line->account_id ? ($coaById[$line->account_id] ?? null) : ($coaByName[strtolower(trim((string) $line->account_name))] ?? null));
                $accName = (string) ($acc?->account_name ?: $line->account_name);
                $accType = strtolower(trim((string) ($acc?->account_type ?? '')));
                $accCat = strtolower(trim((string) ($acc?->account_category ?? '')));

                $debit = (float) ($line->base_debit ?: $line->debit);
                $credit = (float) ($line->base_credit ?: $line->credit);
                $date = Carbon::parse($journal->journal_date)->format('Y-m-d');

                if ($accCat === 'income' || in_array($accType, ['income', 'other income'], true)) {
                    $amt = $credit - $debit;
                    if ($amt != 0.0) {
                        $bucket = $accType === 'other income' ? 'non_operating_income' : $this->classifyIncomeAccount($accName);
                        $events[] = ['date' => $date, 'bucket' => $bucket, 'account' => $accName, 'amount' => $amt, 'kind' => 'income'];
                    }
                } elseif ($accCat === 'expense' || in_array($accType, ['expense', 'cost of goods sold', 'other expense'], true)) {
                    $amt = $debit - $credit;
                    if ($amt != 0.0) {
                        $bucket = match ($accType) {
                            'cost of goods sold' => 'cost_of_goods_sold',
                            'other expense'      => 'non_operating_expense',
                            default              => $this->classifyExpenseAccount($accName),
                        };
                        $events[] = ['date' => $date, 'bucket' => $bucket, 'account' => $accName, 'amount' => $amt, 'kind' => 'journal_expense'];
                    }
                } elseif (str_contains(strtolower($accName), 'inventory adjustment') || str_contains(strtolower($accName), 'stock adjustment')) {
                    $amt = $debit - $credit;
                    if ($amt != 0.0) {
                        $events[] = ['date' => $date, 'bucket' => 'cost_of_goods_sold', 'account' => $accName, 'amount' => $amt, 'kind' => 'inventory_adjustment'];
                    }
                }
            }
        }

        return ['events' => $events];
    }

    /**
     * Slice prefetched P&L events for [$startDate, $endDate].
     */
    public function slicePnlBreakdown(array $dataset, Carbon $startDate, Carbon $endDate): array
    {
        $startStr = $startDate->format('Y-m-d');
        $endStr = $endDate->format('Y-m-d');

        $buckets = [
            'operating_income'           => [],
            'cost_of_goods_sold'         => [],
            'operating_expense'          => [],
            'non_operating_income'       => [],
            'non_operating_expense'      => [],
            'other_comprehensive_income' => [],
        ];

        $purchases = 0.0;
        $vendorCredits = 0.0;
        $inventoryAdjustment = 0.0;

        foreach ($dataset['events'] as $ev) {
            if ($ev['date'] < $startStr || $ev['date'] > $endStr) {
                continue;
            }
            $amt = (float) $ev['amount'];
            $kind = $ev['kind'] ?? '';

            if ($kind === 'purchase') {
                $purchases += $amt;
                continue;
            }
            if ($kind === 'vendor_credit_purchase') {
                $vendorCredits += $amt;
                continue;
            }
            if ($kind === 'inventory_adjustment') {
                $inventoryAdjustment += $amt;
                continue;
            }

            $this->addBucket($buckets, $ev['bucket'], $ev['account'], $amt);
        }

        $opIncome = round(array_sum($buckets['operating_income']), 2);
        $cogs = round(array_sum($buckets['cost_of_goods_sold']), 2);
        $grossProfit = round($opIncome - $cogs - $purchases - $vendorCredits - $inventoryAdjustment, 2);
        $opExpense = round(array_sum($buckets['operating_expense']), 2);
        $opProfit = round($grossProfit - $opExpense, 2);
        $nonOpIncome = round(array_sum($buckets['non_operating_income']), 2);
        $nonOpExpense = round(array_sum($buckets['non_operating_expense']), 2);
        $netProfitLoss = round($opProfit + $nonOpIncome - $nonOpExpense, 2);

        return [
            'buckets' => $buckets,
            'totals'  => [
                'operating_income'           => $opIncome,
                'purchases'                  => round($purchases, 2),
                'vendor_credits'             => round($vendorCredits, 2),
                'inventory_adjustment'       => round($inventoryAdjustment, 2),
                'cost_of_goods_sold'         => $cogs,
                'gross_profit'               => $grossProfit,
                'operating_expense'          => $opExpense,
                'operating_profit'           => $opProfit,
                'non_operating_income'       => $nonOpIncome,
                'non_operating_expense'      => $nonOpExpense,
                'net_profit_loss'            => $netProfitLoss,
                'other_comprehensive_income' => 0.0,
            ],
        ];
    }

    public function scopeCompany($query, ?int $companyId)
    {
        if ($companyId !== null) {
            return $query->where('company_id', $companyId);
        }

        return $query->whereNull('company_id');
    }

    private function allowedJournalMethods(string $basis): array
    {
        return $basis === 'Cash'
            ? ['Accrual and Cash', 'Cash Only']
            : ['Accrual and Cash', 'Accrual Only'];
    }

    private function isPurchaseAccount(string $accountName, array $coaByName): bool
    {
        $norm = strtolower(trim($accountName));
        if (in_array($norm, self::PURCHASE_ACCOUNTS, true)) {
            return true;
        }
        if (isset($coaByName[$norm]) && strtolower((string) $coaByName[$norm]->account_type) === 'stock') {
            return true;
        }

        return false;
    }

    private function classifyIncomeAccount(string $accountName): string
    {
        $norm = strtolower(trim($accountName));

        return in_array($norm, self::NON_OPERATING_INCOME_ACCOUNTS, true)
            ? 'non_operating_income'
            : 'operating_income';
    }

    private function classifyExpenseAccount(string $accountName): string
    {
        $norm = strtolower(trim($accountName));
        if (in_array($norm, self::COGS_ACCOUNTS, true)) {
            return 'cost_of_goods_sold';
        }
        if (in_array($norm, self::NON_OPERATING_EXPENSE_ACCOUNTS, true)) {
            return 'non_operating_expense';
        }

        return 'operating_expense';
    }

    private function mapAccountTypeToBucket(string $accountType): ?string
    {
        return match (strtolower(trim($accountType))) {
            'cash'                                                      => 'cash',
            'bank'                                                      => 'bank',
            'accounts receivable'                                       => 'accounts_receivable',
            'stock'                                                     => 'inventory',
            'other current asset', 'payment clearing'                   => 'other_current_asset',
            'fixed asset'                                               => 'fixed_asset',
            'non current asset'                                         => 'non_current_asset',
            'other asset'                                               => 'other_asset',
            'accounts payable'                                          => 'accounts_payable',
            'other current liability', 'credit card', 'overseas tax payable' => 'other_current_liability',
            'long term liability', 'non current liability'              => 'non_current_liability',
            'other liability'                                           => 'other_liability',
            'equity'                                                    => 'equity',
            default                                                     => null,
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

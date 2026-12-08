<?php

namespace App\Services\Accounts;

use App\Models\AccountsBankTransaction;
use App\Models\AccountsBill;
use App\Models\AccountsBillPayment;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsCreditNote;
use App\Models\AccountsCurrencyAdjustment;
use App\Models\AccountsExpense;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoicePayment;
use App\Models\AccountsManualJournal;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsVendorCredit;
use App\Models\PaymentReceipt;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Normalizes accounting transactions across modules into double-entry posting lines
 * for Accountant reports (Account Type Summary, General Ledger, Detailed General Ledger, Trial Balance).
 */
class LedgerPostingService
{
    public const ACCOUNT_TYPE_MAP = [
        // Assets
        'Other Asset'              => 'asset',
        'Other Current Asset'      => 'asset',
        'Cash'                     => 'asset',
        'Bank'                     => 'asset',
        'Fixed Asset'              => 'asset',
        'Stock'                    => 'asset',
        'Accounts Receivable'      => 'asset',
        'Payment Clearing'         => 'asset',

        // Liabilities
        'Other Current Liability'  => 'liability',
        'Credit Card'              => 'liability',
        'Long Term Liability'      => 'liability',
        'Non Current Liability'    => 'liability',
        'Other Liability'          => 'liability',
        'Accounts Payable'         => 'liability',
        'Overseas Tax Payable'     => 'liability',

        // Equity
        'Equity'                   => 'equity',

        // Income
        'Income'                   => 'income',
        'Other Income'             => 'income',

        // Expenses
        'Expense'                  => 'expense',
        'Cost Of Goods Sold'       => 'expense',
        'Other Expense'            => 'expense',
    ];

    /**
     * Fallback account type inference when an account name is not found in accounts_chart_of_accounts.
     */
    private const DEFAULT_ACCOUNT_TYPES = [
        'accounts receivable'         => 'Accounts Receivable',
        'accounts payable'            => 'Accounts Payable',
        'petty cash'                  => 'Cash',
        'undeposited funds'           => 'Cash',
        'sales'                       => 'Income',
        'general income'              => 'Income',
        'interest income'             => 'Income',
        'late fee income'             => 'Income',
        'discount'                    => 'Income',
        'shipping charge'             => 'Income',
        'other charges'               => 'Income',
        'cost of goods sold'          => 'Cost Of Goods Sold',
        'job costing'                 => 'Cost Of Goods Sold',
        'materials'                   => 'Cost Of Goods Sold',
        'subcontractor'               => 'Cost Of Goods Sold',
        'tax payable'                 => 'Other Current Liability',
        'tds payable'                 => 'Other Current Liability',
        'tds receivable'              => 'Other Current Asset',
        'bank fees and charges'       => 'Expense',
        'other expenses'              => 'Expense',
        'exchange gain or loss'       => 'Other Expense',
        'exchange gain'               => 'Other Income',
        'exchange loss'               => 'Other Expense',
        'opening balance adjustments' => 'Other Current Liability',
        'opening balance offset'      => 'Equity',
    ];

    /**
     * Load active chart of accounts for a company, indexed by id and lowercased account_name.
     */
    public function loadChartOfAccounts(?int $companyId): array
    {
        if (!Schema::hasTable('accounts_chart_of_accounts')) {
            return ['list' => collect(), 'by_id' => [], 'by_name' => []];
        }

        $accounts = AccountsChartOfAccount::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->orderBy('account_name')
            ->get();

        $byId = [];
        $byName = [];
        foreach ($accounts as $acc) {
            $byId[$acc->id] = $acc;
            $byName[strtolower(trim((string) $acc->account_name))] = $acc;
        }

        return [
            'list'    => $accounts,
            'by_id'   => $byId,
            'by_name' => $byName,
        ];
    }

    /**
     * Determine whether an account category has a natural debit balance.
     */
    public function isDebitNormal(string $category): bool
    {
        return in_array(strtolower($category), ['asset', 'expense'], true);
    }

    /**
     * Collect all normalized double-entry posting lines for the given date window and basis.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function collectPostings(
        ?int $companyId,
        ?Carbon $startDate,
        Carbon $endDate,
        string $basis = 'Accrual',
        array $chartIndex = []
    ): Collection {
        if (empty($chartIndex)) {
            $chartIndex = $this->loadChartOfAccounts($companyId);
        }

        $postings = [];
        $startStr = $startDate?->format('Y-m-d');
        $endStr = $endDate->format('Y-m-d');

        $this->appendManualJournals($postings, $companyId, $startStr, $endStr, $basis, $chartIndex);

        if ($basis === 'Accrual') {
            $this->appendInvoices($postings, $companyId, $startStr, $endStr, $chartIndex);
            $this->appendCreditNotes($postings, $companyId, $startStr, $endStr, $chartIndex);
            $this->appendBills($postings, $companyId, $startStr, $endStr, $chartIndex);
            $this->appendVendorCredits($postings, $companyId, $startStr, $endStr, $chartIndex);
        }

        $this->appendExpenses($postings, $companyId, $startStr, $endStr, $basis, $chartIndex);
        $this->appendCustomerPayments($postings, $companyId, $startStr, $endStr, $basis, $chartIndex);
        $this->appendVendorPayments($postings, $companyId, $startStr, $endStr, $basis, $chartIndex);
        $this->appendBankTransactions($postings, $companyId, $startStr, $endStr, $chartIndex);
        $this->appendCurrencyAdjustments($postings, $companyId, $startStr, $endStr, $chartIndex);

        usort($postings, function (array $a, array $b) {
            $dateCmp = strcmp((string) $a['date'], (string) $b['date']);
            if ($dateCmp !== 0) {
                return $dateCmp;
            }
            $seqCmp = ($a['_sort_seq'] ?? 0) <=> ($b['_sort_seq'] ?? 0);
            if ($seqCmp !== 0) {
                return $seqCmp;
            }
            return ($a['_line_order'] ?? 0) <=> ($b['_line_order'] ?? 0);
        });

        return collect($postings);
    }

    private function applyDateWindow($query, string $column, ?string $startStr, string $endStr)
    {
        if ($startStr !== null) {
            $query->whereDate($column, '>=', $startStr);
        }
        return $query->whereDate($column, '<=', $endStr);
    }

    private function scopeCompany($query, ?int $companyId)
    {
        return $query->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')));
    }

    private function resolveAccount(?int $accountId, ?string $accountName, array $chartIndex): array
    {
        $acc = null;
        if ($accountId && isset($chartIndex['by_id'][$accountId])) {
            $acc = $chartIndex['by_id'][$accountId];
        } elseif ($accountName) {
            $key = strtolower(trim($accountName));
            if (isset($chartIndex['by_name'][$key])) {
                $acc = $chartIndex['by_name'][$key];
            }
        }

        if ($acc) {
            return [
                'account_id'       => (int) $acc->id,
                'account_name'     => (string) $acc->account_name,
                'account_code'     => $acc->account_code,
                'account_type'     => (string) $acc->account_type,
                'account_category' => strtolower((string) $acc->account_category),
            ];
        }

        $cleanName = trim((string) ($accountName ?: 'Uncategorized'));
        $lowerName = strtolower($cleanName);
        $inferredType = self::DEFAULT_ACCOUNT_TYPES[$lowerName] ?? 'Expense';
        if (str_contains($lowerName, 'bank')) {
            $inferredType = 'Bank';
        } elseif (str_contains($lowerName, 'cash')) {
            $inferredType = 'Cash';
        } elseif (str_contains($lowerName, 'income') || str_contains($lowerName, 'sales') || str_contains($lowerName, 'revenue')) {
            $inferredType = 'Income';
        } elseif (str_contains($lowerName, 'receivable')) {
            $inferredType = 'Accounts Receivable';
        } elseif (str_contains($lowerName, 'payable')) {
            $inferredType = 'Accounts Payable';
        }

        $inferredCategory = self::ACCOUNT_TYPE_MAP[$inferredType] ?? 'expense';

        return [
            'account_id'       => $accountId,
            'account_name'     => $cleanName,
            'account_code'     => null,
            'account_type'     => $inferredType,
            'account_category' => $inferredCategory,
        ];
    }

    private function addPosting(
        array &$postings,
        array $chartIndex,
        string $date,
        ?int $accountId,
        ?string $accountName,
        string $transactionDetails,
        string $transactionType,
        string $transactionNo,
        ?string $referenceNo,
        float $debit,
        float $credit,
        ?int $entityId = null,
        int $lineOrder = 0
    ): void {
        $debit = round($debit, 2);
        $credit = round($credit, 2);
        if ($debit == 0.0 && $credit == 0.0) {
            return;
        }

        $meta = $this->resolveAccount($accountId, $accountName, $chartIndex);

        $postings[] = [
            'date'               => $date,
            'account_id'         => $meta['account_id'],
            'account'            => $meta['account_name'],
            'account_code'       => $meta['account_code'],
            'account_type'       => $meta['account_type'],
            'account_category'   => $meta['account_category'],
            'transactionDetails' => $transactionDetails,
            'transactionType'    => $transactionType,
            'transactionNo'      => $transactionNo,
            'referenceNo'        => $referenceNo ?? '',
            'entity_id'          => $entityId,
            'debit'              => $debit,
            'credit'             => $credit,
            '_sort_seq'          => count($postings),
            '_line_order'        => $lineOrder,
        ];
    }

    private function appendManualJournals(array &$postings, ?int $companyId, ?string $startStr, string $endStr, string $basis, array $chartIndex): void
    {
        if (!Schema::hasTable('accounts_manual_journals') || !Schema::hasTable('accounts_manual_journal_lines')) {
            return;
        }

        $allowedMethods = $basis === 'Cash'
            ? ['Accrual and Cash', 'Cash Only']
            : ['Accrual and Cash', 'Accrual Only'];

        $journals = $this->scopeCompany(AccountsManualJournal::with('lines'), $companyId)
            ->whereRaw('LOWER(status) = ?', ['published'])
            ->whereIn('reporting_method', $allowedMethods);
        $journals = $this->applyDateWindow($journals, 'journal_date', $startStr, $endStr)->get();

        foreach ($journals as $journal) {
            $date = Carbon::parse($journal->journal_date)->format('Y-m-d');
            foreach ($journal->lines as $idx => $line) {
                $debit = (float) ($line->base_debit > 0 ? $line->base_debit : $line->debit);
                $credit = (float) ($line->base_credit > 0 ? $line->base_credit : $line->credit);
                $details = $line->contact_name ?: ($line->description ?: ($journal->notes ?: 'Manual Journal'));

                $this->addPosting(
                    $postings,
                    $chartIndex,
                    $date,
                    $line->account_id ? (int) $line->account_id : null,
                    $line->account_name,
                    $details,
                    'Manual Journal',
                    (string) $journal->journal_number,
                    $journal->reference_number,
                    $debit,
                    $credit,
                    (int) $journal->id,
                    $idx
                );
            }
        }
    }

    private function appendInvoices(array &$postings, ?int $companyId, ?string $startStr, string $endStr, array $chartIndex): void
    {
        if (!Schema::hasTable('accounts_invoices')) {
            return;
        }

        $invoices = $this->scopeCompany(AccountsInvoice::with(['items.item']), $companyId)
            ->whereRaw('LOWER(status) != ?', ['draft']);
        $invoices = $this->applyDateWindow($invoices, 'invoice_date', $startStr, $endStr)->get();

        foreach ($invoices as $inv) {
            $date = Carbon::parse($inv->invoice_date)->format('Y-m-d');
            $details = (string) ($inv->customer_name ?: 'Customer Invoice');
            $arAccount = $inv->accounts_receivable ?: 'Accounts Receivable';
            $total = round((float) $inv->total, 2);

            if ($total <= 0 && $inv->items->isEmpty()) {
                continue;
            }

            $this->addPosting($postings, $chartIndex, $date, null, $arAccount, $details, 'Invoice', (string) $inv->invoice_number, $inv->order_number, $total, 0.0, (int) $inv->id, 0);

            $credited = 0.0;
            if ($inv->items->isEmpty()) {
                $tax = round((float) ($inv->tax_total ?? 0), 2);
                $net = round($total - $tax, 2);
                $this->addPosting($postings, $chartIndex, $date, null, 'Sales', $details, 'Invoice', (string) $inv->invoice_number, $inv->order_number, 0.0, max(0.0, $net), (int) $inv->id, 1);
                if ($tax > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Tax Payable', $details, 'Invoice', (string) $inv->invoice_number, $inv->order_number, 0.0, $tax, (int) $inv->id, 2);
                }
            } else {
                $lineOrder = 1;
                foreach ($inv->items as $item) {
                    $amt = round((float) $item->amount, 2);
                    $accName = $item->item?->sales_account ?: 'Sales';
                    $this->addPosting($postings, $chartIndex, $date, null, $accName, $details, 'Invoice', (string) $inv->invoice_number, $inv->order_number, 0.0, $amt, (int) $inv->id, $lineOrder++);
                    $credited += $amt;
                }

                $discount = round((float) ($inv->discount_amount ?? 0), 2);
                if ($discount > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Discount', $details, 'Invoice', (string) $inv->invoice_number, $inv->order_number, $discount, 0.0, (int) $inv->id, $lineOrder++);
                    $credited -= $discount;
                }

                $tax = round((float) ($inv->tax_total ?? 0), 2);
                if ($tax > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Tax Payable', $details, 'Invoice', (string) $inv->invoice_number, $inv->order_number, 0.0, $tax, (int) $inv->id, $lineOrder++);
                    $credited += $tax;
                }

                $adj = round((float) ($inv->adjustment ?? 0), 2);
                if ($adj > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Other Charges', $details, 'Invoice', (string) $inv->invoice_number, $inv->order_number, 0.0, $adj, (int) $inv->id, $lineOrder++);
                    $credited += $adj;
                } elseif ($adj < 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Other Charges', $details, 'Invoice', (string) $inv->invoice_number, $inv->order_number, abs($adj), 0.0, (int) $inv->id, $lineOrder++);
                    $credited += $adj;
                }

                $diff = round($total - $credited, 2);
                if (abs($diff) >= 0.01) {
                    $this->addPosting(
                        $postings,
                        $chartIndex,
                        $date,
                        null,
                        'Sales',
                        $details,
                        'Invoice',
                        (string) $inv->invoice_number,
                        $inv->order_number,
                        $diff < 0 ? abs($diff) : 0.0,
                        $diff > 0 ? $diff : 0.0,
                        (int) $inv->id,
                        $lineOrder
                    );
                }
            }
        }
    }

    private function appendCreditNotes(array &$postings, ?int $companyId, ?string $startStr, string $endStr, array $chartIndex): void
    {
        if (!Schema::hasTable('accounts_credit_notes')) {
            return;
        }

        $creditNotes = $this->scopeCompany(AccountsCreditNote::with(['items.item']), $companyId)
            ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void']);
        $creditNotes = $this->applyDateWindow($creditNotes, 'credit_note_date', $startStr, $endStr)->get();

        foreach ($creditNotes as $cn) {
            $date = Carbon::parse($cn->credit_note_date)->format('Y-m-d');
            $details = (string) ($cn->customer_name ?: 'Customer Credit Note');
            $arAccount = $cn->accounts_receivable ?: 'Accounts Receivable';
            $total = round((float) $cn->total, 2);

            if ($total <= 0 && $cn->items->isEmpty()) {
                continue;
            }

            $this->addPosting($postings, $chartIndex, $date, null, $arAccount, $details, 'Credit Note', (string) $cn->credit_note_number, $cn->reference_number, 0.0, $total, (int) $cn->id, 0);

            $debited = 0.0;
            if ($cn->items->isEmpty()) {
                $tax = round((float) ($cn->gst_total ?? 0), 2);
                $net = round($total - $tax, 2);
                $this->addPosting($postings, $chartIndex, $date, null, 'Sales', $details, 'Credit Note', (string) $cn->credit_note_number, $cn->reference_number, max(0.0, $net), 0.0, (int) $cn->id, 1);
                if ($tax > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Tax Payable', $details, 'Credit Note', (string) $cn->credit_note_number, $cn->reference_number, $tax, 0.0, (int) $cn->id, 2);
                }
            } else {
                $lineOrder = 1;
                foreach ($cn->items as $item) {
                    $amt = round((float) $item->amount, 2);
                    $accName = $item->account ?: ($item->item?->sales_account ?: 'Sales');
                    $this->addPosting($postings, $chartIndex, $date, null, $accName, $details, 'Credit Note', (string) $cn->credit_note_number, $cn->reference_number, $amt, 0.0, (int) $cn->id, $lineOrder++);
                    $debited += $amt;
                }

                $discount = round((float) ($cn->discount_amount ?? 0), 2);
                if ($discount > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Discount', $details, 'Credit Note', (string) $cn->credit_note_number, $cn->reference_number, 0.0, $discount, (int) $cn->id, $lineOrder++);
                    $debited -= $discount;
                }

                $tax = round((float) ($cn->gst_total ?? 0), 2);
                if ($tax > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Tax Payable', $details, 'Credit Note', (string) $cn->credit_note_number, $cn->reference_number, $tax, 0.0, (int) $cn->id, $lineOrder++);
                    $debited += $tax;
                }

                $diff = round($total - $debited, 2);
                if (abs($diff) >= 0.01) {
                    $this->addPosting(
                        $postings,
                        $chartIndex,
                        $date,
                        null,
                        'Sales',
                        $details,
                        'Credit Note',
                        (string) $cn->credit_note_number,
                        $cn->reference_number,
                        $diff > 0 ? $diff : 0.0,
                        $diff < 0 ? abs($diff) : 0.0,
                        (int) $cn->id,
                        $lineOrder
                    );
                }
            }
        }
    }

    private function appendBills(array &$postings, ?int $companyId, ?string $startStr, string $endStr, array $chartIndex): void
    {
        if (!Schema::hasTable('accounts_bills')) {
            return;
        }

        $bills = $this->scopeCompany(AccountsBill::with(['items.item']), $companyId)
            ->whereRaw('LOWER(status) != ?', ['draft']);
        $bills = $this->applyDateWindow($bills, 'bill_date', $startStr, $endStr)->get();

        foreach ($bills as $bill) {
            $date = Carbon::parse($bill->bill_date)->format('Y-m-d');
            $details = (string) ($bill->vendor_name ?: 'Vendor Bill');
            $apAccount = $bill->accounts_payable ?: 'Accounts Payable';
            $total = round((float) $bill->total, 2);

            if ($total <= 0 && $bill->items->isEmpty()) {
                continue;
            }

            $this->addPosting($postings, $chartIndex, $date, null, $apAccount, $details, 'Bill', (string) $bill->bill_number, $bill->order_number, 0.0, $total, (int) $bill->id, 0);

            $debited = 0.0;
            if ($bill->items->isEmpty()) {
                $tax = round((float) ($bill->tax_total ?? 0), 2);
                $net = round($total - $tax, 2);
                $this->addPosting($postings, $chartIndex, $date, null, 'Cost of Goods Sold', $details, 'Bill', (string) $bill->bill_number, $bill->order_number, max(0.0, $net), 0.0, (int) $bill->id, 1);
                if ($tax > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Tax Payable', $details, 'Bill', (string) $bill->bill_number, $bill->order_number, $tax, 0.0, (int) $bill->id, 2);
                }
            } else {
                $lineOrder = 1;
                foreach ($bill->items as $item) {
                    $amt = round((float) $item->amount, 2);
                    $accName = $item->account ?: ($item->item?->purchase_account ?: 'Cost of Goods Sold');
                    $this->addPosting($postings, $chartIndex, $date, null, $accName, $details, 'Bill', (string) $bill->bill_number, $bill->order_number, $amt, 0.0, (int) $bill->id, $lineOrder++);
                    $debited += $amt;
                }

                $discount = round((float) ($bill->discount_amount ?? 0), 2);
                if ($discount > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Purchase Discounts', $details, 'Bill', (string) $bill->bill_number, $bill->order_number, 0.0, $discount, (int) $bill->id, $lineOrder++);
                    $debited -= $discount;
                }

                $tax = round((float) ($bill->tax_total ?? 0), 2);
                if ($tax > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Tax Payable', $details, 'Bill', (string) $bill->bill_number, $bill->order_number, $tax, 0.0, (int) $bill->id, $lineOrder++);
                    $debited += $tax;
                }

                $diff = round($total - $debited, 2);
                if (abs($diff) >= 0.01) {
                    $this->addPosting(
                        $postings,
                        $chartIndex,
                        $date,
                        null,
                        'Cost of Goods Sold',
                        $details,
                        'Bill',
                        (string) $bill->bill_number,
                        $bill->order_number,
                        $diff > 0 ? $diff : 0.0,
                        $diff < 0 ? abs($diff) : 0.0,
                        (int) $bill->id,
                        $lineOrder
                    );
                }
            }
        }
    }

    private function appendVendorCredits(array &$postings, ?int $companyId, ?string $startStr, string $endStr, array $chartIndex): void
    {
        if (!Schema::hasTable('accounts_vendor_credits')) {
            return;
        }

        $vendorCredits = $this->scopeCompany(AccountsVendorCredit::with(['items.item']), $companyId)
            ->whereRaw('LOWER(status) != ?', ['draft']);
        $vendorCredits = $this->applyDateWindow($vendorCredits, 'vendor_credit_date', $startStr, $endStr)->get();

        foreach ($vendorCredits as $vc) {
            $date = Carbon::parse($vc->vendor_credit_date)->format('Y-m-d');
            $details = (string) ($vc->vendor_name ?: 'Vendor Credit');
            $apAccount = $vc->accounts_payable ?: 'Accounts Payable';
            $total = round((float) $vc->total, 2);

            if ($total <= 0 && $vc->items->isEmpty()) {
                continue;
            }

            $this->addPosting($postings, $chartIndex, $date, null, $apAccount, $details, 'Vendor Credit', (string) $vc->credit_note_number, $vc->order_number, $total, 0.0, (int) $vc->id, 0);

            $credited = 0.0;
            if ($vc->items->isEmpty()) {
                $tax = round((float) ($vc->tax_amount ?? 0), 2);
                $net = round($total - $tax, 2);
                $this->addPosting($postings, $chartIndex, $date, null, 'Cost of Goods Sold', $details, 'Vendor Credit', (string) $vc->credit_note_number, $vc->order_number, 0.0, max(0.0, $net), (int) $vc->id, 1);
                if ($tax > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Tax Payable', $details, 'Vendor Credit', (string) $vc->credit_note_number, $vc->order_number, 0.0, $tax, (int) $vc->id, 2);
                }
            } else {
                $lineOrder = 1;
                foreach ($vc->items as $item) {
                    $amt = round((float) $item->amount, 2);
                    $accName = $item->account ?: ($item->item?->purchase_account ?: 'Cost of Goods Sold');
                    $this->addPosting($postings, $chartIndex, $date, null, $accName, $details, 'Vendor Credit', (string) $vc->credit_note_number, $vc->order_number, 0.0, $amt, (int) $vc->id, $lineOrder++);
                    $credited += $amt;
                }

                $tax = round((float) ($vc->tax_amount ?? 0), 2);
                if ($tax > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Tax Payable', $details, 'Vendor Credit', (string) $vc->credit_note_number, $vc->order_number, 0.0, $tax, (int) $vc->id, $lineOrder++);
                    $credited += $tax;
                }

                $diff = round($total - $credited, 2);
                if (abs($diff) >= 0.01) {
                    $this->addPosting(
                        $postings,
                        $chartIndex,
                        $date,
                        null,
                        'Cost of Goods Sold',
                        $details,
                        'Vendor Credit',
                        (string) $vc->credit_note_number,
                        $vc->order_number,
                        $diff < 0 ? abs($diff) : 0.0,
                        $diff > 0 ? $diff : 0.0,
                        (int) $vc->id,
                        $lineOrder
                    );
                }
            }
        }
    }

    private function appendExpenses(array &$postings, ?int $companyId, ?string $startStr, string $endStr, string $basis, array $chartIndex): void
    {
        if (!Schema::hasTable('accounts_expenses')) {
            return;
        }

        $query = $this->scopeCompany(AccountsExpense::with('items'), $companyId);
        if ($basis === 'Cash') {
            $query->whereRaw('LOWER(status) = ?', ['paid']);
        } else {
            $query->whereRaw('LOWER(status) != ?', ['draft']);
        }
        $expenses = $this->applyDateWindow($query, 'expense_date', $startStr, $endStr)->get();

        foreach ($expenses as $exp) {
            $date = Carbon::parse($exp->expense_date)->format('Y-m-d');
            $details = (string) ($exp->vendor_name ?: ($exp->customer_name ?: ($exp->employee_name ?: 'Expense')));
            $paidThrough = $exp->paid_through ?: 'Petty Cash';
            $txnNo = (string) ($exp->invoice_number ?: ('EXP-' . $exp->id));

            if ($exp->items->isEmpty()) {
                $amt = round((float) $exp->amount, 2);
                if ($amt <= 0) {
                    continue;
                }
                $expAcc = $exp->expense_account ?: 'Other Expenses';
                $this->addPosting($postings, $chartIndex, $date, null, $expAcc, $details, 'Expense', $txnNo, $exp->invoice_number, $amt, 0.0, (int) $exp->id, 0);
                $this->addPosting($postings, $chartIndex, $date, null, $paidThrough, $details, 'Expense', $txnNo, $exp->invoice_number, 0.0, $amt, (int) $exp->id, 1);
            } else {
                $total = 0.0;
                $lineOrder = 0;
                foreach ($exp->items as $item) {
                    $amt = round((float) $item->amount, 2);
                    if ($amt <= 0) {
                        continue;
                    }
                    $expAcc = $item->expense_account ?: ($exp->expense_account ?: 'Other Expenses');
                    $this->addPosting($postings, $chartIndex, $date, null, $expAcc, $details, 'Expense', $txnNo, $exp->invoice_number, $amt, 0.0, (int) $exp->id, $lineOrder++);
                    $total += $amt;
                }
                if ($total > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, $paidThrough, $details, 'Expense', $txnNo, $exp->invoice_number, 0.0, $total, (int) $exp->id, $lineOrder);
                }
            }
        }
    }

    private function appendCustomerPayments(array &$postings, ?int $companyId, ?string $startStr, string $endStr, string $basis, array $chartIndex): void
    {
        $seenPaymentNumbers = [];

        if (Schema::hasTable('accounts_invoice_payments')) {
            $payments = $this->scopeCompany(AccountsInvoicePayment::with('invoice.items.item'), $companyId);
            $payments = $this->applyDateWindow($payments, 'payment_date', $startStr, $endStr)->get();

            foreach ($payments as $pay) {
                if ($pay->payment_number) {
                    $seenPaymentNumbers[] = $pay->payment_number;
                }
                $amt = round((float) $pay->amount, 2);
                if ($amt <= 0) {
                    continue;
                }

                $date = Carbon::parse($pay->payment_date)->format('Y-m-d');
                $inv = $pay->invoice;
                $details = (string) ($inv?->customer_name ?: 'Customer Payment');
                $depositTo = $pay->deposit_to ?: 'Undeposited Funds';
                $txnNo = (string) ($pay->payment_number ?: ('PAY-' . $pay->id));

                $this->addPosting($postings, $chartIndex, $date, null, $depositTo, $details, 'Customer Payment', $txnNo, $pay->reference_number, $amt, 0.0, (int) $pay->id, 0);

                if ($basis === 'Accrual') {
                    $arAccount = $inv?->accounts_receivable ?: 'Accounts Receivable';
                    $this->addPosting($postings, $chartIndex, $date, null, $arAccount, $details, 'Customer Payment', $txnNo, $pay->reference_number, 0.0, $amt, (int) $pay->id, 1);
                } else {
                    if (!$inv || $inv->items->isEmpty() || (float) $inv->items->sum('amount') <= 0) {
                        $this->addPosting($postings, $chartIndex, $date, null, 'Sales', $details, 'Customer Payment', $txnNo, $pay->reference_number, 0.0, $amt, (int) $pay->id, 1);
                    } else {
                        $itemsSum = (float) $inv->items->sum('amount');
                        $allocated = 0.0;
                        $lineOrder = 1;
                        foreach ($inv->items as $item) {
                            $share = round($amt * ((float) $item->amount / $itemsSum), 2);
                            $accName = $item->item?->sales_account ?: 'Sales';
                            $this->addPosting($postings, $chartIndex, $date, null, $accName, $details, 'Customer Payment', $txnNo, $pay->reference_number, 0.0, $share, (int) $pay->id, $lineOrder++);
                            $allocated += $share;
                        }
                        $diff = round($amt - $allocated, 2);
                        if (abs($diff) >= 0.01) {
                            $this->addPosting($postings, $chartIndex, $date, null, 'Sales', $details, 'Customer Payment', $txnNo, $pay->reference_number, $diff < 0 ? abs($diff) : 0.0, $diff > 0 ? $diff : 0.0, (int) $pay->id, $lineOrder);
                        }
                    }
                }
            }
        }

        if (Schema::hasTable('payment_receipts')) {
            $receipts = $this->scopeCompany(PaymentReceipt::query(), $companyId)
                ->whereRaw('LOWER(status) != ?', ['void']);
            $receipts = $this->applyDateWindow($receipts, 'payment_date', $startStr, $endStr)->get();

            foreach ($receipts as $rc) {
                $date = Carbon::parse($rc->payment_date)->format('Y-m-d');
                $details = (string) ($rc->customer_name ?: 'Customer Payment');
                $txnNo = (string) ($rc->payment_number ?: ('PR-' . $rc->id));
                $bankCharges = round((float) ($rc->bank_charges ?? 0), 2);
                $depositTo = $rc->deposit_to ?: 'Undeposited Funds';

                if ($bankCharges > 0) {
                    $this->addPosting($postings, $chartIndex, $date, null, 'Bank Fees and Charges', $details, 'Payment Receipt', $txnNo, $rc->reference_number, $bankCharges, 0.0, (int) $rc->id, 0);
                    $this->addPosting($postings, $chartIndex, $date, null, $depositTo, $details, 'Payment Receipt', $txnNo, $rc->reference_number, 0.0, $bankCharges, (int) $rc->id, 1);
                }

                if ($rc->payment_number && in_array($rc->payment_number, $seenPaymentNumbers, true)) {
                    continue;
                }

                $netReceived = round(max(0, (float) $rc->amount_received - (float) ($rc->refunded_amount ?? 0)), 2);
                if ($netReceived <= 0) {
                    continue;
                }

                $creditAcc = $basis === 'Accrual' ? 'Accounts Receivable' : 'Sales';
                $this->addPosting($postings, $chartIndex, $date, null, $depositTo, $details, 'Payment Receipt', $txnNo, $rc->reference_number, $netReceived, 0.0, (int) $rc->id, 2);
                $this->addPosting($postings, $chartIndex, $date, null, $creditAcc, $details, 'Payment Receipt', $txnNo, $rc->reference_number, 0.0, $netReceived, (int) $rc->id, 3);
            }
        }
    }

    private function appendVendorPayments(array &$postings, ?int $companyId, ?string $startStr, string $endStr, string $basis, array $chartIndex): void
    {
        $seenBillPaymentNumbers = [];

        if (Schema::hasTable('accounts_bill_payments')) {
            $billPayments = $this->scopeCompany(AccountsBillPayment::with('bill.items.item'), $companyId);
            $billPayments = $this->applyDateWindow($billPayments, 'payment_date', $startStr, $endStr)->get();

            foreach ($billPayments as $bp) {
                if ($bp->payment_number) {
                    $seenBillPaymentNumbers[] = $bp->payment_number;
                }
                $amt = round((float) $bp->amount, 2);
                if ($amt <= 0) {
                    continue;
                }

                $date = Carbon::parse($bp->payment_date)->format('Y-m-d');
                $bill = $bp->bill;
                $details = (string) ($bill?->vendor_name ?: 'Vendor Payment');
                $paidThrough = $bp->paid_through ?: 'Petty Cash';
                $txnNo = (string) ($bp->payment_number ?: ('BPAY-' . $bp->id));

                if ($basis === 'Accrual') {
                    $apAccount = $bill?->accounts_payable ?: 'Accounts Payable';
                    $this->addPosting($postings, $chartIndex, $date, null, $apAccount, $details, 'Vendor Payment', $txnNo, $bp->reference_number, $amt, 0.0, (int) $bp->id, 0);
                } else {
                    if (!$bill || $bill->items->isEmpty() || (float) $bill->items->sum('amount') <= 0) {
                        $this->addPosting($postings, $chartIndex, $date, null, 'Cost of Goods Sold', $details, 'Vendor Payment', $txnNo, $bp->reference_number, $amt, 0.0, (int) $bp->id, 0);
                    } else {
                        $itemsSum = (float) $bill->items->sum('amount');
                        $allocated = 0.0;
                        $lineOrder = 0;
                        foreach ($bill->items as $bItem) {
                            $share = round($amt * ((float) $bItem->amount / $itemsSum), 2);
                            $accName = $bItem->account ?: ($bItem->item?->purchase_account ?: 'Cost of Goods Sold');
                            $this->addPosting($postings, $chartIndex, $date, null, $accName, $details, 'Vendor Payment', $txnNo, $bp->reference_number, $share, 0.0, (int) $bp->id, $lineOrder++);
                            $allocated += $share;
                        }
                        $diff = round($amt - $allocated, 2);
                        if (abs($diff) >= 0.01) {
                            $this->addPosting($postings, $chartIndex, $date, null, 'Cost of Goods Sold', $details, 'Vendor Payment', $txnNo, $bp->reference_number, $diff > 0 ? $diff : 0.0, $diff < 0 ? abs($diff) : 0.0, (int) $bp->id, $lineOrder);
                        }
                    }
                }

                $this->addPosting($postings, $chartIndex, $date, null, $paidThrough, $details, 'Vendor Payment', $txnNo, $bp->reference_number, 0.0, $amt, (int) $bp->id, 99);
            }
        }

        if (Schema::hasTable('accounts_payments_made')) {
            $paymentsMade = $this->scopeCompany(AccountsPaymentMade::query(), $companyId)
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void']);
            $paymentsMade = $this->applyDateWindow($paymentsMade, 'payment_date', $startStr, $endStr)->get();

            foreach ($paymentsMade as $pm) {
                if ($pm->payment_number && in_array($pm->payment_number, $seenBillPaymentNumbers, true)) {
                    continue;
                }
                $netPaid = round(max(0, (float) $pm->amount_paid - (float) ($pm->refunded_amount ?? 0)), 2);
                if ($netPaid <= 0) {
                    continue;
                }

                $date = Carbon::parse($pm->payment_date)->format('Y-m-d');
                $details = (string) ($pm->vendor_name ?: 'Vendor Payment');
                $paidThrough = $pm->paid_through ?: 'Petty Cash';
                $debitAcc = $basis === 'Accrual' ? 'Accounts Payable' : 'Cost of Goods Sold';
                $txnNo = (string) ($pm->payment_number ?: ('PM-' . $pm->id));

                $this->addPosting($postings, $chartIndex, $date, null, $debitAcc, $details, 'Payment Made', $txnNo, $pm->reference_number, $netPaid, 0.0, (int) $pm->id, 0);
                $this->addPosting($postings, $chartIndex, $date, null, $paidThrough, $details, 'Payment Made', $txnNo, $pm->reference_number, 0.0, $netPaid, (int) $pm->id, 1);
            }
        }
    }

    private function appendBankTransactions(array &$postings, ?int $companyId, ?string $startStr, string $endStr, array $chartIndex): void
    {
        if (!Schema::hasTable('accounts_bank_transactions') || !Schema::hasTable('accounts_bank_accounts')) {
            return;
        }

        $txns = $this->scopeCompany(AccountsBankTransaction::with('bankAccount'), $companyId)
            ->whereRaw('LOWER(status) = ?', ['categorized'])
            ->whereNull('matched_id');
        $txns = $this->applyDateWindow($txns, 'transaction_date', $startStr, $endStr)->get();

        foreach ($txns as $txn) {
            $amt = round((float) $txn->amount, 2);
            if ($amt <= 0) {
                continue;
            }

            $date = Carbon::parse($txn->transaction_date)->format('Y-m-d');
            $bankAccName = $txn->bankAccount?->account_name ?: 'Bank';
            $details = (string) ($txn->description ?: 'Bank Transaction');
            $txnNo = 'BNK-' . $txn->id;

            if (strtolower((string) $txn->transaction_type) === 'credit') {
                $this->addPosting($postings, $chartIndex, $date, null, $bankAccName, $details, 'Bank Transaction', $txnNo, $txn->reference_number, $amt, 0.0, (int) $txn->id, 0);
                $this->addPosting($postings, $chartIndex, $date, null, 'General Income', $details, 'Bank Transaction', $txnNo, $txn->reference_number, 0.0, $amt, (int) $txn->id, 1);
            } else {
                $this->addPosting($postings, $chartIndex, $date, null, 'Other Expenses', $details, 'Bank Transaction', $txnNo, $txn->reference_number, $amt, 0.0, (int) $txn->id, 0);
                $this->addPosting($postings, $chartIndex, $date, null, $bankAccName, $details, 'Bank Transaction', $txnNo, $txn->reference_number, 0.0, $amt, (int) $txn->id, 1);
            }
        }
    }

    private function appendCurrencyAdjustments(array &$postings, ?int $companyId, ?string $startStr, string $endStr, array $chartIndex): void
    {
        if (!Schema::hasTable('accounts_currency_adjustments')) {
            return;
        }

        $adjustments = $this->scopeCompany(AccountsCurrencyAdjustment::query(), $companyId);
        $adjustments = $this->applyDateWindow($adjustments, 'adjustment_date', $startStr, $endStr)->get();

        foreach ($adjustments as $adj) {
            $gainLoss = round((float) ($adj->gain_loss ?? 0), 2);
            if ($gainLoss == 0.0) {
                continue;
            }

            $date = Carbon::parse($adj->adjustment_date)->format('Y-m-d');
            $details = (string) ($adj->notes ?: ('Currency Adjustment (' . $adj->currency_code . ')'));
            $txnNo = 'CUR-' . $adj->id;

            if ($gainLoss > 0) {
                $this->addPosting($postings, $chartIndex, $date, null, 'Accounts Receivable', $details, 'Currency Adjustment', $txnNo, null, $gainLoss, 0.0, (int) $adj->id, 0);
                $this->addPosting($postings, $chartIndex, $date, null, 'Exchange Gain or Loss', $details, 'Currency Adjustment', $txnNo, null, 0.0, $gainLoss, (int) $adj->id, 1);
            } else {
                $loss = abs($gainLoss);
                $this->addPosting($postings, $chartIndex, $date, null, 'Exchange Gain or Loss', $details, 'Currency Adjustment', $txnNo, null, $loss, 0.0, (int) $adj->id, 0);
                $this->addPosting($postings, $chartIndex, $date, null, 'Accounts Receivable', $details, 'Currency Adjustment', $txnNo, null, 0.0, $loss, (int) $adj->id, 1);
            }
        }
    }
}

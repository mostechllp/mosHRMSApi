<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\ProfitAndLossExport;
use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBankAccount;
use App\Models\AccountsBankTransaction;
use App\Models\AccountsBill;
use App\Models\AccountsBillPayment;
use App\Models\AccountsCreditNote;
use App\Models\AccountsExpense;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoicePayment;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsVendorCredit;
use App\Models\Company;
use App\Models\PaymentReceipt;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;

class AccountsDashboardApiController extends ApiController
{
    /**
     * Return all Accounts Dashboard KPIs, aging buckets, and chart series.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->success($this->buildDashboardData($request));
    }

    /**
     * Export Accounts Dashboard summary to PDF, XLSX, or CSV.
     */
    public function export(Request $request)
    {
        $this->authenticateFromToken($request);

        $data = $this->buildDashboardData($request);
        $format = strtolower((string) $request->input('format', 'pdf'));

        if ($format === 'pdf') {
            if (!app()->runningUnitTests()) {
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
            }
            $filename = 'accounts_dashboard_' . now()->format('YmdHis') . '.pdf';
            $pdf = Pdf::loadView('pdf.accounts_dashboard', ['dashboard' => $data])->setPaper('a4', 'portrait');

            return $request->boolean('preview') ? $pdf->stream($filename) : $pdf->download($filename);
        }

        $rows = [
            ['KPI - Total Receivables', number_format($data['kpis']['total_receivables'], 2, '.', '')],
            ['KPI - Overdue Receivable', number_format($data['kpis']['overdue_receivable'], 2, '.', '')],
            ['KPI - Total Payables', number_format($data['kpis']['total_payables'], 2, '.', '')],
            ['KPI - Overdue Payable', number_format($data['kpis']['overdue_payable'], 2, '.', '')],
            ['KPI - Cash Position', number_format($data['kpis']['cash_position'], 2, '.', '')],
            ['KPI - Net Revenue', number_format($data['kpis']['net_revenue'], 2, '.', '')],
            ['Invoices - Paid', number_format($data['invoices']['paid'], 2, '.', '')],
            ['Invoices - Outstanding', number_format($data['invoices']['outstanding'], 2, '.', '')],
            ['Invoices - Due Soon', number_format($data['invoices']['due_soon'], 2, '.', '')],
            ['Invoices - Overdue', number_format($data['invoices']['overdue'], 2, '.', '')],
            ['Bills - Paid', number_format($data['bills']['paid'], 2, '.', '')],
            ['Bills - Outstanding', number_format($data['bills']['outstanding'], 2, '.', '')],
            ['Bills - Due Soon', number_format($data['bills']['due_soon'], 2, '.', '')],
            ['Bills - Overdue', number_format($data['bills']['overdue'], 2, '.', '')],
            ['Net Cashflow Total', number_format($data['net_cashflow']['total'], 2, '.', '')],
            ['Profit & Loss Total', number_format($data['profit_and_loss']['total'], 2, '.', '')],
        ];

        $filename = 'accounts_dashboard_' . now()->format('YmdHis');
        if ($format === 'csv') {
            return Excel::download(new ProfitAndLossExport($rows, ['METRIC', 'AMOUNT'], 'Accounts Dashboard'), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new ProfitAndLossExport($rows, ['METRIC', 'AMOUNT'], 'Accounts Dashboard'), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    private function buildDashboardData(Request $request): array
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $companyName = $companyId ? (Company::find($companyId)?->company_name ?? Company::find($companyId)?->name ?? config('app.name', 'Company')) : config('app.name', 'Company');
        $baseCurrency = strtoupper((string) ($request->input('currency') ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)));

        $dateRangeKey = strtolower(str_replace(' ', '_', (string) $request->input('date_range', 'this_fiscal_year')));
        [$startDate, $endDate] = $this->resolveFiscalRange(
            $dateRangeKey,
            $request->input('start_date'),
            $request->input('end_date')
        );

        $days = max(1, $startDate->diffInDays($endDate) + 1);
        $prevEnd = $startDate->copy()->subDay();
        $prevStart = $prevEnd->copy()->subDays($days - 1);

        $kpis = $this->computeKpis($companyId, $startDate, $endDate, $prevStart, $prevEnd);

        $invoicesPeriod = strtolower(str_replace(' ', '_', (string) $request->input('invoices_period', 'this_year')));
        $billsPeriod = strtolower(str_replace(' ', '_', (string) $request->input('bills_period', 'this_year')));
        $cashflowPeriod = strtolower(str_replace(' ', '_', (string) $request->input('cashflow_period', 'last_6_months')));
        $pnlPeriod = strtolower(str_replace(' ', '_', (string) $request->input('pnl_period', 'last_6_months')));

        return [
            'company_name'      => $companyName,
            'base_currency'     => $baseCurrency,
            'date_range'        => $dateRangeKey,
            'start_date'        => $startDate->format('Y-m-d'),
            'end_date'          => $endDate->format('Y-m-d'),
            'kpis'              => $kpis,
            'invoices'          => $this->computeInvoicesSummary($companyId, $invoicesPeriod),
            'receivables_aging' => $this->computeReceivablesAging($companyId),
            'bills'             => $this->computeBillsSummary($companyId, $billsPeriod),
            'bank_accounts'     => $this->computeBankAccountsWidget($companyId, $request->input('bank_account_id')),
            'net_cashflow'      => $this->computeNetCashflowSeries($companyId, $cashflowPeriod),
            'profit_and_loss'   => $this->computeProfitAndLossSeries($companyId, $pnlPeriod),
        ];
    }

    private function computeKpis(?int $companyId, Carbon $startDate, Carbon $endDate, Carbon $prevStart, Carbon $prevEnd): array
    {
        $today = Carbon::today()->format('Y-m-d');
        $totalReceivables = 0.0;
        $overdueReceivable = 0.0;

        if (Schema::hasTable('accounts_invoices')) {
            $openInvoices = AccountsInvoice::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'paid'])
                ->where('balance_due', '>', 0)
                ->get(['balance_due', 'due_date']);

            foreach ($openInvoices as $inv) {
                $bal = (float) $inv->balance_due;
                $totalReceivables += $bal;
                if ($inv->due_date && Carbon::parse($inv->due_date)->format('Y-m-d') < $today) {
                    $overdueReceivable += $bal;
                }
            }
        }

        $totalPayables = 0.0;
        $overduePayable = 0.0;

        if (Schema::hasTable('accounts_bills')) {
            $openBills = AccountsBill::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'paid'])
                ->where('balance_due', '>', 0)
                ->get(['balance_due', 'due_date']);

            foreach ($openBills as $bill) {
                $bal = (float) $bill->balance_due;
                $totalPayables += $bal;
                if ($bill->due_date && Carbon::parse($bill->due_date)->format('Y-m-d') < $today) {
                    $overduePayable += $bal;
                }
            }
        }

        $currFlow = $this->computeInflowOutflow($companyId, $startDate, $endDate);
        $prevFlow = $this->computeInflowOutflow($companyId, $prevStart, $prevEnd);
        $cashPosition = round($currFlow['inflow'] - $currFlow['outflow'], 2);
        $prevCashPosition = round($prevFlow['inflow'] - $prevFlow['outflow'], 2);

        $currPnl = $this->computeAccrualIncomeExpense($companyId, $startDate, $endDate);
        $prevPnl = $this->computeAccrualIncomeExpense($companyId, $prevStart, $prevEnd);
        $netRevenue = round($currPnl['income'] - $currPnl['expense'], 2);
        $prevNetRevenue = round($prevPnl['income'] - $prevPnl['expense'], 2);

        return [
            'total_receivables'  => round($totalReceivables, 2),
            'current_receivable' => round($totalReceivables - $overdueReceivable, 2),
            'overdue_receivable' => round($overdueReceivable, 2),
            'receivables_trend'  => $this->calcTrend($currPnl['income'], $prevPnl['income']),
            'total_payables'     => round($totalPayables, 2),
            'current_payable'    => round($totalPayables - $overduePayable, 2),
            'overdue_payable'    => round($overduePayable, 2),
            'payables_trend'     => $this->calcTrend($currPnl['expense'], $prevPnl['expense']),
            'cash_position'      => $cashPosition,
            'cash_trend'         => $this->calcTrend($cashPosition, $prevCashPosition),
            'net_revenue'        => $netRevenue,
            'revenue_trend'      => $this->calcTrend($netRevenue, $prevNetRevenue),
        ];
    }

    private function computeInvoicesSummary(?int $companyId, string $periodKey): array
    {
        [$start, $end] = $this->resolveYearRange($periodKey);
        $today = Carbon::today();
        $soonEnd = $today->copy()->addDays(7);

        $paid = 0.0;
        $outstanding = 0.0;
        $dueSoon = 0.0;
        $overdue = 0.0;

        if (Schema::hasTable('accounts_invoices')) {
            $rows = AccountsInvoice::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void'])
                ->whereDate('invoice_date', '>=', $start->format('Y-m-d'))
                ->whereDate('invoice_date', '<=', $end->format('Y-m-d'))
                ->get(['total', 'amount_paid', 'balance_due', 'due_date']);

            foreach ($rows as $r) {
                $paid += (float) ($r->amount_paid ?? 0);
                $bal = (float) ($r->balance_due ?? 0);
                if ($bal > 0) {
                    if ($r->due_date) {
                        $due = Carbon::parse($r->due_date)->startOfDay();
                        if ($due->lt($today)) {
                            $overdue += $bal;
                        } elseif ($due->lte($soonEnd)) {
                            $dueSoon += $bal;
                        } else {
                            $outstanding += $bal;
                        }
                    } else {
                        $outstanding += $bal;
                    }
                }
            }
        }

        $total = round($paid + $outstanding + $dueSoon + $overdue, 2);

        return [
            'period'      => $periodKey,
            'paid'        => round($paid, 2),
            'outstanding' => round($outstanding, 2),
            'due_soon'    => round($dueSoon, 2),
            'overdue'     => round($overdue, 2),
            'total'       => $total,
        ];
    }

    private function computeReceivablesAging(?int $companyId): array
    {
        $today = Carbon::today();
        $buckets = [
            'Over 90 days'  => ['label' => 'Over 90 days', 'value' => 0.0, 'color' => '#f59e0b'],
            '60 to 90 days' => ['label' => '60 to 90 days', 'value' => 0.0, 'color' => '#f97316'],
            '30 to 60 days' => ['label' => '30 to 60 days', 'value' => 0.0, 'color' => '#ef4444'],
            '1 to 30 days'  => ['label' => '1 to 30 days', 'value' => 0.0, 'color' => '#e11d48'],
            'Due today'     => ['label' => 'Due today', 'value' => 0.0, 'color' => '#9f1239'],
        ];

        if (Schema::hasTable('accounts_invoices')) {
            $openInvoices = AccountsInvoice::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'paid'])
                ->where('balance_due', '>', 0)
                ->get(['balance_due', 'due_date', 'invoice_date']);

            foreach ($openInvoices as $inv) {
                $bal = (float) $inv->balance_due;
                $due = Carbon::parse($inv->due_date ?: $inv->invoice_date)->startOfDay();
                $daysOverdue = $due->lt($today) ? $due->diffInDays($today) : 0;

                if ($daysOverdue > 90) {
                    $buckets['Over 90 days']['value'] += $bal;
                } elseif ($daysOverdue > 60) {
                    $buckets['60 to 90 days']['value'] += $bal;
                } elseif ($daysOverdue > 30) {
                    $buckets['30 to 60 days']['value'] += $bal;
                } elseif ($daysOverdue >= 1) {
                    $buckets['1 to 30 days']['value'] += $bal;
                } else {
                    $buckets['Due today']['value'] += $bal;
                }
            }
        }

        $total = 0.0;
        foreach ($buckets as $k => $b) {
            $buckets[$k]['value'] = round($b['value'], 2);
            $total += $buckets[$k]['value'];
        }

        return [
            'total'   => round($total, 2),
            'buckets' => array_values($buckets),
        ];
    }

    private function computeBillsSummary(?int $companyId, string $periodKey): array
    {
        [$start, $end] = $this->resolveYearRange($periodKey);
        $today = Carbon::today();
        $soonEnd = $today->copy()->addDays(7);

        $paid = 0.0;
        $outstanding = 0.0;
        $dueSoon = 0.0;
        $overdue = 0.0;

        if (Schema::hasTable('accounts_bills')) {
            $rows = AccountsBill::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void'])
                ->whereDate('bill_date', '>=', $start->format('Y-m-d'))
                ->whereDate('bill_date', '<=', $end->format('Y-m-d'))
                ->get(['total', 'amount_paid', 'balance_due', 'due_date']);

            foreach ($rows as $r) {
                $paid += (float) ($r->amount_paid ?? 0);
                $bal = (float) ($r->balance_due ?? 0);
                if ($bal > 0) {
                    if ($r->due_date) {
                        $due = Carbon::parse($r->due_date)->startOfDay();
                        if ($due->lt($today)) {
                            $overdue += $bal;
                        } elseif ($due->lte($soonEnd)) {
                            $dueSoon += $bal;
                        } else {
                            $outstanding += $bal;
                        }
                    } else {
                        $outstanding += $bal;
                    }
                }
            }
        }

        return [
            'period'      => $periodKey,
            'paid'        => round($paid, 2),
            'outstanding' => round($outstanding, 2),
            'due_soon'    => round($dueSoon, 2),
            'overdue'     => round($overdue, 2),
            'total'       => round($paid + $outstanding + $dueSoon + $overdue, 2),
        ];
    }

    private function computeBankAccountsWidget(?int $companyId, mixed $requestedBankId): array
    {
        $accounts = [];
        $selectedId = $requestedBankId ? (int) $requestedBankId : null;

        if (Schema::hasTable('accounts_bank_accounts')) {
            $bankList = AccountsBankAccount::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where('is_active', true)
                ->orderByDesc('is_primary')
                ->orderBy('account_name')
                ->get(['id', 'account_name', 'bank_name', 'currency', 'is_primary']);

            foreach ($bankList as $b) {
                $bal = $this->computeBankBalance($b->id, Carbon::today()->endOfDay());
                $accounts[] = [
                    'id'                => $b->id,
                    'account_name'      => $b->account_name,
                    'bank_name'         => $b->bank_name,
                    'currency'          => $b->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                    'statement_balance' => $bal,
                ];
            }

            if (!$selectedId && !empty($accounts)) {
                $selectedId = $accounts[0]['id'];
            }
        }

        $labels = [];
        $values = [];
        $statementBalance = 0.0;

        for ($i = 5; $i >= 0; $i--) {
            $monthEnd = Carbon::today()->subMonthsNoOverflow($i)->endOfMonth();
            if ($i === 0) {
                $monthEnd = Carbon::today()->endOfDay();
            }
            $labels[] = $monthEnd->format('M');
            $values[] = $selectedId ? $this->computeBankBalance($selectedId, $monthEnd) : 0.0;
        }

        if ($selectedId) {
            foreach ($accounts as $a) {
                if ($a['id'] === $selectedId) {
                    $statementBalance = $a['statement_balance'];
                    break;
                }
            }
        }

        return [
            'accounts'          => $accounts,
            'selected_bank_id'  => $selectedId,
            'statement_balance' => round($statementBalance, 2),
            'labels'            => $labels,
            'values'            => $values,
        ];
    }

    private function computeBankBalance(int $bankId, Carbon $asOf): float
    {
        if (!Schema::hasTable('accounts_bank_transactions')) {
            return 0.0;
        }

        $txns = AccountsBankTransaction::query()
            ->where('bank_account_id', $bankId)
            ->whereDate('transaction_date', '<=', $asOf->format('Y-m-d'))
            ->where(fn ($q) => $q->whereNull('status')->orWhereRaw('LOWER(status) != ?', ['void']))
            ->get(['transaction_type', 'amount']);

        $bal = 0.0;
        foreach ($txns as $txn) {
            $tType = strtolower((string) $txn->transaction_type);
            $amt = (float) $txn->amount;
            if (in_array($tType, ['credit', 'deposit', 'inflow', 'receipt'], true)) {
                $bal += $amt;
            } else {
                $bal -= $amt;
            }
        }

        return round($bal, 2);
    }

    private function computeNetCashflowSeries(?int $companyId, string $periodKey): array
    {
        $months = $this->resolveSeriesMonths($periodKey);
        $labels = [];
        $inflows = [];
        $outflows = [];

        foreach ($months as [$start, $end, $label]) {
            $res = $this->computeInflowOutflow($companyId, $start, $end);
            $labels[] = $label;
            $inflows[] = $res['inflow'];
            $outflows[] = $res['outflow'];
        }

        $total = round(array_sum($inflows) - array_sum($outflows), 2);

        return [
            'period'  => $periodKey,
            'total'   => $total,
            'labels'  => $labels,
            'inflow'  => $inflows,
            'outflow' => $outflows,
        ];
    }

    private function computeProfitAndLossSeries(?int $companyId, string $periodKey): array
    {
        $months = $this->resolveSeriesMonths($periodKey);
        $labels = [];
        $inflows = [];
        $expenses = [];

        foreach ($months as [$start, $end, $label]) {
            $res = $this->computeAccrualIncomeExpense($companyId, $start, $end);
            $labels[] = $label;
            $inflows[] = $res['income'];
            $expenses[] = $res['expense'];
        }

        $total = round(array_sum($inflows) - array_sum($expenses), 2);

        return [
            'period'  => $periodKey,
            'total'   => $total,
            'labels'  => $labels,
            'inflow'  => $inflows,
            'expense' => $expenses,
        ];
    }

    private function computeInflowOutflow(?int $companyId, Carbon $start, Carbon $end): array
    {
        $s = $start->format('Y-m-d');
        $e = $end->format('Y-m-d');
        $inflow = 0.0;
        $outflow = 0.0;
        $seenInvPay = [];

        if (Schema::hasTable('accounts_invoice_payments')) {
            $invPay = AccountsInvoicePayment::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereDate('payment_date', '>=', $s)
                ->whereDate('payment_date', '<=', $e)
                ->get(['payment_number', 'amount']);

            foreach ($invPay as $p) {
                if ($p->payment_number) {
                    $seenInvPay[] = $p->payment_number;
                }
                $inflow += (float) $p->amount;
            }
        }

        if (Schema::hasTable('payment_receipts')) {
            $receipts = PaymentReceipt::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereRaw('LOWER(status) != ?', ['void'])
                ->whereDate('payment_date', '>=', $s)
                ->whereDate('payment_date', '<=', $e)
                ->get(['payment_number', 'amount_received', 'refunded_amount']);

            foreach ($receipts as $rc) {
                if ($rc->payment_number && in_array($rc->payment_number, $seenInvPay, true)) {
                    continue;
                }
                $inflow += max(0.0, (float) $rc->amount_received - (float) ($rc->refunded_amount ?? 0));
            }
        }

        $seenBillPay = [];
        if (Schema::hasTable('accounts_bill_payments')) {
            $bp = AccountsBillPayment::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereDate('payment_date', '>=', $s)
                ->whereDate('payment_date', '<=', $e)
                ->get(['payment_number', 'amount']);

            foreach ($bp as $p) {
                if ($p->payment_number) {
                    $seenBillPay[] = $p->payment_number;
                }
                $outflow += (float) $p->amount;
            }
        }

        if (Schema::hasTable('accounts_payments_made')) {
            $pm = AccountsPaymentMade::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void'])
                ->whereDate('payment_date', '>=', $s)
                ->whereDate('payment_date', '<=', $e)
                ->get(['payment_number', 'amount_paid', 'refunded_amount']);

            foreach ($pm as $p) {
                if ($p->payment_number && in_array($p->payment_number, $seenBillPay, true)) {
                    continue;
                }
                $outflow += max(0.0, (float) $p->amount_paid - (float) ($p->refunded_amount ?? 0));
            }
        }

        if (Schema::hasTable('accounts_expenses')) {
            $outflow += (float) AccountsExpense::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereRaw('LOWER(status) = ?', ['paid'])
                ->whereDate('expense_date', '>=', $s)
                ->whereDate('expense_date', '<=', $e)
                ->sum('amount');
        }

        return ['inflow' => round($inflow, 2), 'outflow' => round($outflow, 2)];
    }

    private function computeAccrualIncomeExpense(?int $companyId, Carbon $start, Carbon $end): array
    {
        $s = $start->format('Y-m-d');
        $e = $end->format('Y-m-d');
        $income = 0.0;
        $expense = 0.0;

        if (Schema::hasTable('accounts_invoices')) {
            $income += (float) AccountsInvoice::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void'])
                ->whereDate('invoice_date', '>=', $s)
                ->whereDate('invoice_date', '<=', $e)
                ->sum(DB::raw('COALESCE(subtotal, total - COALESCE(tax_total, 0)) - COALESCE(discount_amount, 0)'));
        }

        if (Schema::hasTable('accounts_credit_notes')) {
            $income -= (float) AccountsCreditNote::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void'])
                ->whereDate('credit_note_date', '>=', $s)
                ->whereDate('credit_note_date', '<=', $e)
                ->sum(DB::raw('COALESCE(subtotal, total) - COALESCE(discount_amount, 0)'));
        }

        if (Schema::hasTable('accounts_bills')) {
            $expense += (float) AccountsBill::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void'])
                ->whereDate('bill_date', '>=', $s)
                ->whereDate('bill_date', '<=', $e)
                ->sum(DB::raw('COALESCE(subtotal, total - COALESCE(tax_total, 0)) - COALESCE(discount_amount, 0)'));
        }

        if (Schema::hasTable('accounts_vendor_credits')) {
            $expense -= (float) AccountsVendorCredit::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void'])
                ->whereDate('vendor_credit_date', '>=', $s)
                ->whereDate('vendor_credit_date', '<=', $e)
                ->sum(DB::raw('COALESCE(subtotal, total) - COALESCE(discount_amount, 0)'));
        }

        if (Schema::hasTable('accounts_expenses')) {
            $expense += (float) AccountsExpense::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void'])
                ->whereDate('expense_date', '>=', $s)
                ->whereDate('expense_date', '<=', $e)
                ->sum('amount');
        }

        return ['income' => round($income, 2), 'expense' => round($expense, 2)];
    }

    private function resolveFiscalRange(string $key, ?string $customStart, ?string $customEnd): array
    {
        $now = Carbon::today();
        if ($key === 'custom' && $customStart && $customEnd) {
            return [Carbon::parse($customStart)->startOfDay(), Carbon::parse($customEnd)->startOfDay()];
        }

        if ($key === 'last_fiscal_year') {
            return [$now->copy()->subYear()->startOfYear(), $now->copy()->subYear()->endOfYear()];
        }

        return [$now->copy()->startOfYear(), $now->copy()->endOfYear()];
    }

    private function resolveYearRange(string $key): array
    {
        $now = Carbon::today();
        if ($key === 'last_year') {
            return [$now->copy()->subYear()->startOfYear(), $now->copy()->subYear()->endOfYear()];
        }
        return [$now->copy()->startOfYear(), $now->copy()->endOfYear()];
    }

    private function resolveSeriesMonths(string $periodKey): array
    {
        $now = Carbon::today();
        $slices = [];

        if ($periodKey === 'this_year') {
            $cursor = $now->copy()->startOfYear();
            $end = $now->copy()->endOfYear();
            while ($cursor->lte($end)) {
                $slices[] = [$cursor->copy()->startOfMonth(), $cursor->copy()->endOfMonth(), $cursor->format('M')];
                $cursor->addMonthNoOverflow();
            }
            return $slices;
        }

        for ($i = 5; $i >= 0; $i--) {
            $m = $now->copy()->subMonthsNoOverflow($i);
            $slices[] = [$m->copy()->startOfMonth(), $m->copy()->endOfMonth(), $m->format('M')];
        }

        return $slices;
    }

    private function calcTrend(float $current, float $previous): float
    {
        if ($previous == 0.0) {
            return $current > 0 ? 100.0 : ($current < 0 ? -100.0 : 0.0);
        }
        return round((($current - $previous) / abs($previous)) * 100, 1);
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

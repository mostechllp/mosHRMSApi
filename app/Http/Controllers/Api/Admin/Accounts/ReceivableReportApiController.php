<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsCreditNote;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoiceItem;
use App\Models\AccountsQuote;
use App\Models\AccountsQuoteItem;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReceivableReportApiController extends ApiController
{
    private const DATE_RANGES = [
        ['key' => 'today',          'label' => 'Today'],
        ['key' => 'this_week',      'label' => 'This Week'],
        ['key' => 'this_month',     'label' => 'This Month'],
        ['key' => 'previous_month', 'label' => 'Previous Month'],
        ['key' => 'this_quarter',   'label' => 'This Quarter'],
        ['key' => 'this_year',      'label' => 'This Year'],
        ['key' => 'previous_year',  'label' => 'Previous Year'],
        ['key' => 'all',            'label' => 'All Time'],
        ['key' => 'custom',         'label' => 'Custom'],
    ];

    /**
     * Dropdown filter options shared across Receivables reports.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $customers = AccountsCustomer::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->orderBy('display_name')
            ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name'])
            ->map(function (AccountsCustomer $c) {
                $name = $c->display_name
                    ?: ($c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')));
                return [
                    'id'   => $c->id,
                    'name' => $name,
                ];
            })
            ->filter(fn ($c) => $c['name'] !== '')
            ->values();

        return $this->success([
            'date_ranges' => self::DATE_RANGES,
            'customers'   => $customers,
            'statuses'    => [
                'invoice'          => ['all', 'draft', 'sent', 'overdue', 'partially_paid', 'paid', 'void'],
                'sales_order'      => ['all', 'draft', 'confirmed', 'invoiced'],
                'delivery_challan' => ['all', 'draft', 'open', 'delivered', 'returned'],
                'quote'            => ['all', 'draft', 'sent', 'accepted', 'declined', 'expired'],
            ],
            'aging_buckets' => [
                ['key' => 'all',      'label' => 'All Buckets'],
                ['key' => 'current',  'label' => 'Current'],
                ['key' => '1_15',     'label' => '1 - 15 Days'],
                ['key' => '16_30',    'label' => '16 - 30 Days'],
                ['key' => '31_45',    'label' => '31 - 45 Days'],
                ['key' => 'above_45', 'label' => 'Above 45 Days'],
            ],
        ]);
    }


    /* =====================================================================
     * 6. Quote Details (r21)
     * ===================================================================== */

    public function quoteDetails(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:quote_date,expiry_date,quote_number,customer_name,total',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $sortBy = $request->input('sort_by', 'quote_date');
        $sortDir = $request->input('sort_dir', 'desc');

        $rows = $this->buildQuoteDetailsQuery($request, $dateFrom, $dateTo)
            ->orderBy($sortBy, $sortDir)
            ->orderByDesc('id')
            ->get();

        $totalAmount = round((float) $rows->sum('total'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalAmount,
            function (string $from, string $to) use ($request) {
                $r = $this->buildQuoteDetailsQuery($request, $from, $to)->get();
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('total'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r21',
                'name'            => 'Quote Details',
                'category'        => 'Receivables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_quotes'   => $rows->count(),
                'total_amount'   => $totalAmount,
                'accepted_count' => $rows->where('status', 'accepted')->count(),
            ],
            'comparison' => $comparison,
            'rows'       => $rows->map(fn (AccountsQuote $q) => [
                'id'               => $q->id,
                'status'           => ucwords(str_replace('_', ' ', (string) ($q->status ?: 'draft'))),
                'quote_date'       => $q->quote_date?->toDateString(),
                'expiry_date'      => $q->expiry_date?->toDateString(),
                'quote_number'     => $q->quote_number,
                'reference_number' => $q->reference_number ?? '',
                'customer_id'      => $q->customer_id,
                'customer_name'    => $q->customer_name ?? '—',
                'currency'         => $q->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($q->company_id),
                'subtotal'         => round((float) $q->subtotal, 2),
                'discount_amount'  => round((float) $q->discount_amount, 2),
                'gst_total'        => round((float) $q->gst_total, 2),
                'total'            => round((float) $q->total, 2),
            ])->values(),
        ]);
    }

    public function exportQuoteDetails(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->buildQuoteDetailsQuery($request, $dateFrom, $dateTo)
            ->orderByDesc('quote_date')
            ->orderByDesc('id')
            ->get();

        $columnDefs = [
            'status'           => ['Status', fn ($q) => ucwords(str_replace('_', ' ', (string) ($q->status ?: 'draft')))],
            'quote_date'       => ['Quote Date', fn ($q) => $q->quote_date?->toDateString()],
            'expiry_date'      => ['Expiry Date', fn ($q) => $q->expiry_date?->toDateString()],
            'quote_number'     => ['Quote #', fn ($q) => $q->quote_number],
            'reference_number' => ['Reference #', fn ($q) => $q->reference_number ?? ''],
            'customer_name'    => ['Customer Name', fn ($q) => $q->customer_name ?? ''],
            'total'            => ['Amount', fn ($q) => number_format((float) $q->total, 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'quote_details_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function buildQuoteDetailsQuery(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $query = AccountsQuote::query();

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        } else {
            $query->whereNull('company_id');
        }
        if ($dateFrom) {
            $query->whereDate('quote_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('quote_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', (int) $request->customer_id);
        }
        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $query->where('status', strtolower((string) $request->status));
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('quote_number', 'like', "%{$s}%")
                    ->orWhere('customer_name', 'like', "%{$s}%")
                    ->orWhere('reference_number', 'like', "%{$s}%");
            });
        }

        return $query;
    }

    /* =====================================================================
     * 7. Quote Item Details (r22)
     * ===================================================================== */

    public function quoteItemDetails(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:quote_date,quote_number,customer_name,item_name,quantity,amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');

        $sortMap = [
            'quote_date'    => 'q.quote_date',
            'quote_number'  => 'q.quote_number',
            'customer_name' => 'q.customer_name',
            'item_name'     => 'accounts_quote_items.item_name',
            'quantity'      => 'accounts_quote_items.quantity',
            'amount'        => 'accounts_quote_items.amount',
        ];
        $sortCol = $sortMap[$request->input('sort_by', 'quote_date')] ?? 'q.quote_date';
        $sortDir = $request->input('sort_dir', 'desc');

        $rows = $this->buildQuoteItemDetailsQuery($request, $dateFrom, $dateTo)
            ->orderBy($sortCol, $sortDir)
            ->orderByDesc('accounts_quote_items.id')
            ->get();

        $totalAmount = round((float) $rows->sum('amount'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalAmount,
            function (string $from, string $to) use ($request) {
                $r = $this->buildQuoteItemDetailsQuery($request, $from, $to)->get();
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('amount'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r22',
                'name'            => 'Quote Item Details',
                'category'        => 'Receivables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_items'    => $rows->count(),
                'total_quantity' => round((float) $rows->sum('quantity'), 2),
                'total_amount'   => $totalAmount,
            ],
            'comparison' => $comparison,
            'rows'       => $rows->map(fn ($r) => [
                'id'            => $r->id,
                'quote_id'      => $r->quote_id,
                'quote_date'    => is_string($r->quote_date) ? substr($r->quote_date, 0, 10) : $r->quote_date?->toDateString(),
                'quote_number'  => $r->quote_number,
                'customer_id'   => $r->customer_id,
                'customer_name' => $r->customer_name ?? '—',
                'status'        => ucwords(str_replace('_', ' ', (string) ($r->status ?: 'draft'))),
                'item_id'       => $r->item_id,
                'item_name'     => $r->item_name ?? '—',
                'description'   => $r->description ?? '',
                'quantity'      => round((float) $r->quantity, 2),
                'rate'          => round((float) $r->rate, 2),
                'gst_percent'   => round((float) $r->gst_percent, 2),
                'gst_amount'    => round((float) $r->gst_amount, 2),
                'amount'        => round((float) $r->amount, 2),
                'currency'      => $r->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
            ])->values(),
        ]);
    }

    public function exportQuoteItemDetails(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->buildQuoteItemDetailsQuery($request, $dateFrom, $dateTo)
            ->orderByDesc('q.quote_date')
            ->orderByDesc('accounts_quote_items.id')
            ->get();

        $columnDefs = [
            'quote_date'    => ['Quote Date', fn ($r) => is_string($r->quote_date) ? substr($r->quote_date, 0, 10) : $r->quote_date?->toDateString()],
            'quote_number'  => ['Quote #', fn ($r) => $r->quote_number],
            'customer_name' => ['Customer Name', fn ($r) => $r->customer_name ?? ''],
            'status'        => ['Status', fn ($r) => ucwords(str_replace('_', ' ', (string) ($r->status ?: 'draft')))],
            'item_name'     => ['Item Name', fn ($r) => $r->item_name ?? ''],
            'quantity'      => ['Quantity', fn ($r) => number_format((float) $r->quantity, 2, '.', '')],
            'rate'          => ['Rate', fn ($r) => number_format((float) $r->rate, 2, '.', '')],
            'gst_amount'    => ['Tax Amount', fn ($r) => number_format((float) $r->gst_amount, 2, '.', '')],
            'amount'        => ['Amount', fn ($r) => number_format((float) $r->amount, 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'quote_item_details_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function buildQuoteItemDetailsQuery(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;

        $query = AccountsQuoteItem::query()
            ->join('accounts_quotes as q', 'q.id', '=', 'accounts_quote_items.quote_id')
            ->whereNull('q.deleted_at');

        if ($companyId) {
            $query->where(fn ($q) => $q->where('q.company_id', $companyId)->orWhereNull('q.company_id'));
        }
        if ($dateFrom) {
            $query->whereDate('q.quote_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('q.quote_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $query->where('q.customer_id', (int) $request->customer_id);
        }
        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $query->where('q.status', strtolower((string) $request->status));
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('q.quote_number', 'like', "%{$s}%")
                    ->orWhere('q.customer_name', 'like', "%{$s}%")
                    ->orWhere('accounts_quote_items.item_name', 'like', "%{$s}%");
            });
        }

        return $query->select([
            'accounts_quote_items.id',
            'accounts_quote_items.quote_id',
            'accounts_quote_items.item_id',
            'accounts_quote_items.item_name',
            'accounts_quote_items.description',
            'accounts_quote_items.quantity',
            'accounts_quote_items.rate',
            'accounts_quote_items.gst_percent',
            'accounts_quote_items.gst_amount',
            'accounts_quote_items.amount',
            'accounts_quote_items.currency',
            'q.quote_number',
            'q.quote_date',
            'q.customer_id',
            'q.customer_name',
            'q.status',
        ]);
    }

    /* =====================================================================
     * 8. Customer Balance Summary (r23)
     * ===================================================================== */

    public function customerBalanceSummary(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:customer_name,invoiced_amount,received_amount,unused_credits,closing_balance',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectCustomerBalances($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'closing_balance');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalClosing = round((float) $rows->sum('closing_balance'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalClosing,
            function (string $from, string $to) use ($request) {
                $r = $this->collectCustomerBalances($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('closing_balance'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r23',
                'name'            => 'Customer Balance Summary',
                'category'        => 'Receivables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_customers'       => $rows->count(),
                'total_invoiced'        => round((float) $rows->sum('invoiced_amount'), 2),
                'total_received'        => round((float) $rows->sum('received_amount'), 2),
                'total_unused_credits'  => round((float) $rows->sum('unused_credits'), 2),
                'total_closing_balance' => $totalClosing,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportCustomerBalanceSummary(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectCustomerBalances($request, $dateFrom, $dateTo)
            ->sortByDesc('closing_balance')
            ->values();

        $columnDefs = [
            'customer_name'   => ['Customer Name', fn ($r) => $r['customer_name']],
            'opening_balance' => ['Opening Balance', fn ($r) => number_format((float) $r['opening_balance'], 2, '.', '')],
            'invoiced_amount' => ['Invoiced Amount', fn ($r) => number_format((float) $r['invoiced_amount'], 2, '.', '')],
            'received_amount' => ['Amount Received', fn ($r) => number_format((float) $r['received_amount'], 2, '.', '')],
            'unused_credits'  => ['Unused Credits', fn ($r) => number_format((float) $r['unused_credits'], 2, '.', '')],
            'closing_balance' => ['Closing Balance', fn ($r) => number_format((float) $r['closing_balance'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'customer_balance_summary_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectCustomerBalances(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $search = $request->filled('search') ? strtolower(trim((string) $request->search)) : '';

        $customers = AccountsCustomer::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('id', (int) $request->customer_id))
            ->get();

        $invQuery = AccountsInvoice::query()
            ->whereNotIn('status', ['void', 'draft']);
        if ($companyId !== null) {
            $invQuery->where('company_id', $companyId);
        } else {
            $invQuery->whereNull('company_id');
        }
        if ($dateFrom) {
            $invQuery->whereDate('invoice_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $invQuery->whereDate('invoice_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $invQuery->where('customer_id', (int) $request->customer_id);
        }
        $invoicesByCustomer = $invQuery->get()->groupBy('customer_id');

        $cnQuery = AccountsCreditNote::query()
            ->whereNotIn('status', ['void', 'draft']);
        if ($companyId !== null) {
            $cnQuery->where('company_id', $companyId);
        } else {
            $cnQuery->whereNull('company_id');
        }
        if ($dateFrom) {
            $cnQuery->whereDate('credit_note_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $cnQuery->whereDate('credit_note_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $cnQuery->where('customer_id', (int) $request->customer_id);
        }
        $creditsByCustomer = $cnQuery->get()->groupBy('customer_id');

        $rows = $customers->map(function (AccountsCustomer $c) use ($invoicesByCustomer, $creditsByCustomer) {
            $name = $c->display_name
                ?: ($c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')));
            $invs = $invoicesByCustomer->get($c->id, collect());
            $cns = $creditsByCustomer->get($c->id, collect());

            $opening = round((float) $c->opening_balance, 2);
            $invoiced = round((float) $invs->sum('total'), 2);
            $received = round((float) $invs->sum('amount_paid'), 2);
            $openInvoiceBal = round((float) $invs->sum('balance_due'), 2);
            $unusedCredits = round((float) max((float) $c->unused_credits, (float) $cns->sum('credits_remaining')), 2);
            $closing = round($opening + $openInvoiceBal - $unusedCredits, 2);

            return [
                'customer_id'     => $c->id,
                'customer_name'   => $name ?: ('Customer #' . $c->id),
                'email'           => $c->email ?? '',
                'currency'        => $c->base_currency ?? \App\Models\RegionalSetting::getDefaultCurrency($c->company_id),
                'opening_balance' => $opening,
                'invoiced_amount' => $invoiced,
                'received_amount' => $received,
                'unused_credits'  => $unusedCredits,
                'closing_balance' => $closing,
            ];
        })->filter(function (array $row) use ($search, $request) {
            if ($search !== '' && !str_contains(strtolower($row['customer_name']), $search)) {
                return false;
            }
            if ($request->boolean('non_zero_only', false)) {
                return abs($row['closing_balance']) > 0.001 || $row['invoiced_amount'] > 0;
            }
            return $row['opening_balance'] != 0.0 || $row['invoiced_amount'] > 0 || $row['unused_credits'] > 0;
        })->values();

        return $rows;
    }

    /* =====================================================================
     * 9. Receivable Summary (r24)
     * ===================================================================== */

    public function receivableSummary(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:transaction_date,transaction_number,customer_name,total,balance',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectReceivableSummaryRows($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'transaction_date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalReceivable = round((float) $rows->sum('total'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalReceivable,
            function (string $from, string $to) use ($request) {
                $r = $this->collectReceivableSummaryRows($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('total'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r24',
                'name'            => 'Receivable Summary',
                'category'        => 'Receivables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_transactions' => $rows->count(),
                'total_amount'       => $totalReceivable,
                'total_balance'      => round((float) $rows->sum('balance'), 2),
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportReceivableSummary(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectReceivableSummaryRows($request, $dateFrom, $dateTo)
            ->sortByDesc('transaction_date')
            ->values();

        $columnDefs = [
            'customer_name'      => ['Customer Name', fn ($r) => $r['customer_name']],
            'transaction_date'   => ['Date', fn ($r) => $r['transaction_date']],
            'transaction_number' => ['Transaction #', fn ($r) => $r['transaction_number']],
            'reference_number'   => ['Reference #', fn ($r) => $r['reference_number']],
            'status'             => ['Status', fn ($r) => $r['status']],
            'transaction_type'   => ['Transaction Type', fn ($r) => $r['transaction_type']],
            'total'              => ['Total', fn ($r) => number_format((float) $r['total'], 2, '.', '')],
            'balance'            => ['Balance', fn ($r) => number_format((float) $r['balance'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'receivable_summary_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectReceivableSummaryRows(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $statusFilter = $request->filled('status') ? strtolower(trim((string) $request->status)) : 'all';
        $search = $request->filled('search') ? trim((string) $request->search) : '';
        $rows = collect();

        // Invoices (+)
        $invQuery = AccountsInvoice::query();
        if ($companyId !== null) {
            $invQuery->where('company_id', $companyId);
        } else {
            $invQuery->whereNull('company_id');
        }
        if ($dateFrom) {
            $invQuery->whereDate('invoice_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $invQuery->whereDate('invoice_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $invQuery->where('customer_id', (int) $request->customer_id);
        }
        if ($statusFilter !== 'all') {
            $invQuery->where('status', $statusFilter);
        } else {
            $invQuery->where('status', '!=', 'void');
        }
        if ($search !== '') {
            $invQuery->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%");
            });
        }

        foreach ($invQuery->get() as $inv) {
            $rows->push([
                'id'                 => 'inv_' . $inv->id,
                'customer_id'        => $inv->customer_id,
                'customer_name'      => $inv->customer_name ?? '—',
                'transaction_date'   => $inv->invoice_date?->toDateString(),
                'transaction_number' => $inv->invoice_number,
                'reference_number'   => $inv->order_number ?? '',
                'status'             => ucwords(str_replace('_', ' ', (string) ($inv->status ?: 'draft'))),
                'transaction_type'   => 'Invoice',
                'currency'           => $inv->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($inv->company_id),
                'total'              => round((float) $inv->total, 2),
                'balance'            => round((float) $inv->balance_due, 2),
            ]);
        }

        // Credit Notes (-)
        $cnQuery = AccountsCreditNote::query();
        if ($companyId !== null) {
            $cnQuery->where('company_id', $companyId);
        } else {
            $cnQuery->whereNull('company_id');
        }
        if ($dateFrom) {
            $cnQuery->whereDate('credit_note_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $cnQuery->whereDate('credit_note_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $cnQuery->where('customer_id', (int) $request->customer_id);
        }
        if ($statusFilter !== 'all') {
            $cnQuery->where('status', $statusFilter);
        } else {
            $cnQuery->where('status', '!=', 'void');
        }
        if ($search !== '') {
            $cnQuery->where(function ($q) use ($search) {
                $q->where('credit_note_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%");
            });
        }

        foreach ($cnQuery->get() as $cn) {
            $rows->push([
                'id'                 => 'cn_' . $cn->id,
                'customer_id'        => $cn->customer_id,
                'customer_name'      => $cn->customer_name ?? '—',
                'transaction_date'   => $cn->credit_note_date?->toDateString(),
                'transaction_number' => $cn->credit_note_number,
                'reference_number'   => $cn->reference_number ?? '',
                'status'             => ucwords(str_replace('_', ' ', (string) ($cn->status ?: 'draft'))),
                'transaction_type'   => 'Credit Note',
                'currency'           => $cn->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($cn->company_id),
                'total'              => round(-1 * (float) $cn->total, 2),
                'balance'            => round(-1 * (float) $cn->credits_remaining, 2),
            ]);
        }

        return $rows->values();
    }

    /* =====================================================================
     * 10. Receivable Details (r25)
     * ===================================================================== */

    public function receivableDetails(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:transaction_date,transaction_number,customer_name,item_name,quantity,total',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectReceivableDetailRows($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'transaction_date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalAmount = round((float) $rows->sum('total'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalAmount,
            function (string $from, string $to) use ($request) {
                $r = $this->collectReceivableDetailRows($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('total'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r25',
                'name'            => 'Receivable Details',
                'category'        => 'Receivables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_lines'    => $rows->count(),
                'total_quantity' => round((float) $rows->sum('quantity'), 2),
                'total_amount'   => $totalAmount,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportReceivableDetails(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectReceivableDetailRows($request, $dateFrom, $dateTo)
            ->sortByDesc('transaction_date')
            ->values();

        $columnDefs = [
            'customer_name'      => ['Customer Name', fn ($r) => $r['customer_name']],
            'transaction_date'   => ['Date', fn ($r) => $r['transaction_date']],
            'transaction_number' => ['Transaction #', fn ($r) => $r['transaction_number']],
            'reference_number'   => ['Reference #', fn ($r) => $r['reference_number']],
            'status'             => ['Status', fn ($r) => $r['status']],
            'transaction_type'   => ['Transaction Type', fn ($r) => $r['transaction_type']],
            'item_name'          => ['Item Name', fn ($r) => $r['item_name']],
            'quantity'           => ['Quantity', fn ($r) => number_format((float) $r['quantity'], 2, '.', '')],
            'rate'               => ['Item Price', fn ($r) => number_format((float) $r['rate'], 2, '.', '')],
            'total'              => ['Total', fn ($r) => number_format((float) $r['total'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'receivable_details_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectReceivableDetailRows(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $statusFilter = $request->filled('status') ? strtolower(trim((string) $request->status)) : 'all';
        $search = $request->filled('search') ? trim((string) $request->search) : '';
        $rows = collect();

        // 1. Invoice line items
        $itemQuery = AccountsInvoiceItem::query()
            ->join('accounts_invoices as inv', 'inv.id', '=', 'accounts_invoice_items.invoice_id')
            ->whereNull('inv.deleted_at');

        if ($companyId) {
            $itemQuery->where(fn ($q) => $q->where('inv.company_id', $companyId)->orWhereNull('inv.company_id'));
        }
        if ($dateFrom) {
            $itemQuery->whereDate('inv.invoice_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $itemQuery->whereDate('inv.invoice_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $itemQuery->where('inv.customer_id', (int) $request->customer_id);
        }
        if ($statusFilter !== 'all') {
            $itemQuery->where('inv.status', $statusFilter);
        } else {
            $itemQuery->where('inv.status', '!=', 'void');
        }
        if ($search !== '') {
            $itemQuery->where(function ($q) use ($search) {
                $q->where('inv.invoice_number', 'like', "%{$search}%")
                    ->orWhere('inv.customer_name', 'like', "%{$search}%")
                    ->orWhere('accounts_invoice_items.name', 'like', "%{$search}%");
            });
        }

        $items = $itemQuery->select([
            'accounts_invoice_items.id',
            'accounts_invoice_items.invoice_id',
            'accounts_invoice_items.name as item_name',
            'accounts_invoice_items.qty',
            'accounts_invoice_items.rate',
            'accounts_invoice_items.tax_amount',
            'accounts_invoice_items.amount',
            'accounts_invoice_items.currency',
            'inv.customer_id',
            'inv.customer_name',
            'inv.invoice_date',
            'inv.invoice_number',
            'inv.order_number',
            'inv.status',
        ])->get();

        foreach ($items as $it) {
            $rows->push([
                'id'                 => 'inv_item_' . $it->id,
                'customer_id'        => $it->customer_id,
                'customer_name'      => $it->customer_name ?? '—',
                'transaction_date'   => is_string($it->invoice_date) ? substr($it->invoice_date, 0, 10) : $it->invoice_date?->toDateString(),
                'transaction_number' => $it->invoice_number,
                'reference_number'   => $it->order_number ?? '',
                'status'             => ucwords(str_replace('_', ' ', (string) ($it->status ?: 'draft'))),
                'transaction_type'   => 'Invoice',
                'item_name'          => $it->item_name ?? '—',
                'quantity'           => round((float) $it->qty, 2),
                'rate'               => round((float) $it->rate, 2),
                'currency'           => $it->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'total'              => round((float) $it->amount + (float) $it->tax_amount, 2),
            ]);
        }

        // 2. Credit Note lines (with items loaded)
        $cnQuery = AccountsCreditNote::query()->with('items');
        if ($companyId !== null) {
            $cnQuery->where('company_id', $companyId);
        } else {
            $cnQuery->whereNull('company_id');
        }
        if ($dateFrom) {
            $cnQuery->whereDate('credit_note_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $cnQuery->whereDate('credit_note_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $cnQuery->where('customer_id', (int) $request->customer_id);
        }
        if ($statusFilter !== 'all') {
            $cnQuery->where('status', $statusFilter);
        } else {
            $cnQuery->where('status', '!=', 'void');
        }
        if ($search !== '') {
            $cnQuery->where(function ($q) use ($search) {
                $q->where('credit_note_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%");
            });
        }

        foreach ($cnQuery->get() as $cn) {
            if ($cn->items->isEmpty()) {
                $rows->push([
                    'id'                 => 'cn_' . $cn->id,
                    'customer_id'        => $cn->customer_id,
                    'customer_name'      => $cn->customer_name ?? '—',
                    'transaction_date'   => $cn->credit_note_date?->toDateString(),
                    'transaction_number' => $cn->credit_note_number,
                    'reference_number'   => $cn->reference_number ?? '',
                    'status'             => ucwords(str_replace('_', ' ', (string) ($cn->status ?: 'draft'))),
                    'transaction_type'   => 'Credit Note',
                    'item_name'          => $cn->subject ?: 'Credit Note',
                    'quantity'           => 1.0,
                    'rate'               => round(-1 * (float) $cn->total, 2),
                    'currency'           => $cn->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                    'total'              => round(-1 * (float) $cn->total, 2),
                ]);
            } else {
                foreach ($cn->items as $cnItem) {
                    $rows->push([
                        'id'                 => 'cn_item_' . $cnItem->id,
                        'customer_id'        => $cn->customer_id,
                        'customer_name'      => $cn->customer_name ?? '—',
                        'transaction_date'   => $cn->credit_note_date?->toDateString(),
                        'transaction_number' => $cn->credit_note_number,
                        'reference_number'   => $cn->reference_number ?? '',
                        'status'             => ucwords(str_replace('_', ' ', (string) ($cn->status ?: 'draft'))),
                        'transaction_type'   => 'Credit Note',
                        'item_name'          => $cnItem->item_name ?? '—',
                        'quantity'           => round((float) ($cnItem->quantity ?? 1), 2),
                        'rate'               => round(-1 * (float) ($cnItem->rate ?? 0), 2),
                        'currency'           => $cn->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                        'total'              => round(-1 * ((float) ($cnItem->amount ?? 0) + (float) ($cnItem->gst_amount ?? 0)), 2),
                    ]);
                }
            }
        }

        return $rows->values();
    }

    /* =====================================================================
     * Shared Date Window, Comparison & CSV Export Helpers
     * ===================================================================== */

    private function resolveDateWindow(Request $request, string $defaultRange = 'this_month'): array
    {
        $range = $request->input('date_range', $defaultRange);
        $now = Carbon::now();

        return match ($range) {
            'today'          => [$now->toDateString(), $now->toDateString()],
            'this_week'      => [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()],
            'this_month'     => [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()],
            'previous_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'this_quarter'   => [$now->copy()->startOfQuarter()->toDateString(), $now->copy()->endOfQuarter()->toDateString()],
            'this_year'      => [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString()],
            'previous_year'  => [$now->copy()->subYear()->startOfYear()->toDateString(), $now->copy()->subYear()->endOfYear()->toDateString()],
            'custom'         => [$request->input('date_from'), $request->input('date_to')],
            default          => [null, null],
        };
    }

    private function buildComparison(
        Request $request,
        string $compareWith,
        int $comparePeriods,
        ?string $dateFrom,
        ?string $dateTo,
        int $currentCount,
        float $currentAmount,
        callable $metricsResolver
    ): ?array {
        if ($compareWith === 'none') {
            return null;
        }

        $baseFrom = $dateFrom ? Carbon::parse($dateFrom)->startOfDay() : Carbon::now()->startOfMonth();
        $baseTo = $dateTo ? Carbon::parse($dateTo)->startOfDay() : Carbon::now()->endOfMonth();
        $range = $request->input('date_range', 'this_month');

        $periods = [];
        for ($i = 1; $i <= $comparePeriods; $i++) {
            if ($compareWith === 'previous_year') {
                $pFrom = $baseFrom->copy()->subYearsNoOverflow($i);
                $pTo = $baseTo->copy()->subYearsNoOverflow($i);
            } else {
                if (in_array($range, ['this_month', 'previous_month', 'all'], true)) {
                    $pFrom = $baseFrom->copy()->subMonthsNoOverflow($i)->startOfMonth();
                    $pTo = $pFrom->copy()->endOfMonth();
                } elseif ($range === 'this_quarter') {
                    $pFrom = $baseFrom->copy()->subMonthsNoOverflow($i * 3)->startOfMonth();
                    $pTo = $pFrom->copy()->addMonthsNoOverflow(2)->endOfMonth();
                } elseif (in_array($range, ['this_year', 'previous_year'], true)) {
                    $pFrom = $baseFrom->copy()->subYearsNoOverflow($i)->startOfYear();
                    $pTo = $pFrom->copy()->endOfYear();
                } else {
                    $spanDays = max(1, (int) $baseFrom->diffInDays($baseTo) + 1);
                    $pTo = $baseFrom->copy()->subDays(($i - 1) * $spanDays + 1);
                    $pFrom = $pTo->copy()->subDays($spanDays - 1);
                }
            }

            $metrics = $metricsResolver($pFrom->toDateString(), $pTo->toDateString());
            $prevAmount = round((float) ($metrics['amount'] ?? 0), 2);
            $prevCount = (int) ($metrics['count'] ?? 0);
            $variance = round($currentAmount - $prevAmount, 2);
            $variancePct = $prevAmount != 0.0
                ? round(($variance / abs($prevAmount)) * 100, 1)
                : ($currentAmount != 0.0 ? 100.0 : 0.0);

            $periods[] = [
                'index'           => $i,
                'label'           => $pFrom->toDateString() . ' to ' . $pTo->toDateString(),
                'date_from'       => $pFrom->toDateString(),
                'date_to'         => $pTo->toDateString(),
                'count'           => $prevCount,
                'amount'          => $prevAmount,
                'variance_amount' => $variance,
                'variance_pct'    => $variancePct,
            ];
        }

        return [
            'compare_with'    => $compareWith,
            'compare_periods' => $comparePeriods,
            'current'         => [
                'label'     => $baseFrom->toDateString() . ' to ' . $baseTo->toDateString(),
                'date_from' => $baseFrom->toDateString(),
                'date_to'   => $baseTo->toDateString(),
                'count'     => $currentCount,
                'amount'    => round($currentAmount, 2),
            ],
            'periods'         => $periods,
        ];
    }

    private function buildAsOfComparison(
        string $compareWith,
        int $comparePeriods,
        string $asOf,
        float $currentAmount,
        int $currentCount,
        callable $metricsResolver
    ): ?array {
        if ($compareWith === 'none') {
            return null;
        }

        $baseDate = Carbon::parse($asOf)->startOfDay();
        $periods = [];

        for ($i = 1; $i <= $comparePeriods; $i++) {
            $compareDate = $compareWith === 'previous_year'
                ? $baseDate->copy()->subYearsNoOverflow($i)
                : $baseDate->copy()->subMonthsNoOverflow($i);

            $metrics = $metricsResolver($compareDate->toDateString());
            $prevAmount = round((float) ($metrics['amount'] ?? 0), 2);
            $prevCount = (int) ($metrics['count'] ?? 0);
            $variance = round($currentAmount - $prevAmount, 2);
            $variancePct = $prevAmount != 0.0
                ? round(($variance / abs($prevAmount)) * 100, 1)
                : ($currentAmount != 0.0 ? 100.0 : 0.0);

            $periods[] = [
                'index'           => $i,
                'label'           => 'As of ' . $compareDate->toDateString(),
                'as_of_date'      => $compareDate->toDateString(),
                'count'           => $prevCount,
                'amount'          => $prevAmount,
                'variance_amount' => $variance,
                'variance_pct'    => $variancePct,
            ];
        }

        return [
            'compare_with'    => $compareWith,
            'compare_periods' => $comparePeriods,
            'current'         => [
                'label'      => 'As of ' . $baseDate->toDateString(),
                'as_of_date' => $baseDate->toDateString(),
                'count'      => $currentCount,
                'amount'     => round($currentAmount, 2),
            ],
            'periods'         => $periods,
        ];
    }

    private function streamCustomCsv(iterable $rows, array $columnDefs, ?string $columnsParam, string $fileName): StreamedResponse
    {
        $selectedKeys = array_keys($columnDefs);
        if ($columnsParam !== null && trim($columnsParam) !== '') {
            $requested = array_values(array_filter(
                array_map('trim', explode(',', $columnsParam)),
                fn (string $k) => array_key_exists($k, $columnDefs)
            ));
            if (!empty($requested)) {
                $selectedKeys = $requested;
            }
        }

        return response()->streamDownload(function () use ($rows, $columnDefs, $selectedKeys) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_map(fn (string $k) => $this->sanitizeCsvCell($columnDefs[$k][0]), $selectedKeys));

            foreach ($rows as $row) {
                fputcsv($out, array_map(fn (string $k) => $this->sanitizeCsvCell($columnDefs[$k][1]($row)), $selectedKeys));
            }

            fclose($out);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function sanitizeCsvCell(mixed $value): mixed
    {
        if (!is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }
        if (preg_match('/^[=+\-@]/', $value)) {
            return "'" . $value;
        }

        return $value;
    }
}

<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBill;
use App\Models\AccountsBillItem;
use App\Models\AccountsBillPayment;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsPurchaseOrder;
use App\Models\AccountsPurchaseOrderItem;
use App\Models\AccountsVendor;
use App\Models\AccountsVendorCredit;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayableReportApiController extends ApiController
{
    private const PAYMENT_MODES = [
        'Cash',
        'Bank',
        'Bank Transfer',
        'Cheque',
        'Credit Card',
        'UPI',
        'Net Banking',
        'Online',
    ];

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
     * Dropdown filter options shared across Payables reports.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $vendors = AccountsVendor::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->orderBy('display_name')
            ->get(['id', 'display_name', 'name', 'company_name', 'first_name', 'last_name'])
            ->map(function (AccountsVendor $v) {
                $name = $v->display_name
                    ?: ($v->company_name ?: ($v->name ?: trim(($v->first_name ?? '') . ' ' . ($v->last_name ?? ''))));
                return [
                    'id'   => $v->id,
                    'name' => $name,
                ];
            })
            ->filter(fn ($v) => $v['name'] !== '')
            ->values();

        $paidThroughAccounts = AccountsChartOfAccount::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('status', 'active')
            ->whereIn('account_type', ['Cash', 'Bank', 'Credit Card', 'Payment Clearing'])
            ->orderBy('account_name')
            ->get(['id', 'account_name', 'account_type']);

        return $this->success([
            'date_ranges'           => self::DATE_RANGES,
            'payment_modes'         => self::PAYMENT_MODES,
            'vendors'               => $vendors,
            'paid_through_accounts' => $paidThroughAccounts,
            'statuses'              => [
                'bill'           => ['all', 'draft', 'open', 'overdue', 'partially_paid', 'paid', 'void'],
                'vendor_credit'  => ['all', 'draft', 'open', 'closed'],
                'purchase_order' => ['all', 'draft', 'issued', 'billed', 'closed', 'cancelled'],
                'payment_made'   => ['all', 'paid', 'draft', 'void', 'refunded'],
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
     * 1. Vendor Balance Summary (r32)
     * ===================================================================== */

    public function vendorBalanceSummary(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'vendor_id'       => 'nullable|integer',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:vendor_name,billed_amount,paid_amount,unused_credits,closing_balance',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectVendorBalances($request, $dateFrom, $dateTo);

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
                $r = $this->collectVendorBalances($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('closing_balance'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r32',
                'name'            => 'Vendor Balance Summary',
                'category'        => 'Payables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_vendors'         => $rows->count(),
                'total_billed'          => round((float) $rows->sum('billed_amount'), 2),
                'total_paid'            => round((float) $rows->sum('paid_amount'), 2),
                'total_unused_credits'  => round((float) $rows->sum('unused_credits'), 2),
                'total_closing_balance' => $totalClosing,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportVendorBalanceSummary(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectVendorBalances($request, $dateFrom, $dateTo)
            ->sortByDesc('closing_balance')
            ->values();

        $columnDefs = [
            'vendor_name'     => ['Vendor Name', fn ($r) => $r['vendor_name']],
            'opening_balance' => ['Opening Balance', fn ($r) => number_format((float) $r['opening_balance'], 2, '.', '')],
            'billed_amount'   => ['Billed Amount', fn ($r) => number_format((float) $r['billed_amount'], 2, '.', '')],
            'paid_amount'     => ['Amount Paid', fn ($r) => number_format((float) $r['paid_amount'], 2, '.', '')],
            'unused_credits'  => ['Unused Credits', fn ($r) => number_format((float) $r['unused_credits'], 2, '.', '')],
            'closing_balance' => ['Closing Balance', fn ($r) => number_format((float) $r['closing_balance'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'vendor_balance_summary_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectVendorBalances(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $search = $request->filled('search') ? strtolower(trim((string) $request->search)) : '';

        $vendors = AccountsVendor::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->when($request->filled('vendor_id'), fn ($q) => $q->where('id', (int) $request->vendor_id))
            ->get();

        $billQuery = AccountsBill::query()
            ->whereNotIn('status', ['void', 'draft', 'Void', 'Draft']);
        if ($companyId) {
            $billQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $billQuery->whereDate('bill_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $billQuery->whereDate('bill_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $billQuery->where('vendor_id', (int) $request->vendor_id);
        }
        $billsByVendor = $billQuery->get()->groupBy('vendor_id');

        $vcQuery = AccountsVendorCredit::query()
            ->whereNotIn('status', ['Draft', 'draft', 'Void', 'void']);
        if ($companyId) {
            $vcQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $vcQuery->whereDate('vendor_credit_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $vcQuery->whereDate('vendor_credit_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $vcQuery->where('vendor_id', (int) $request->vendor_id);
        }
        $creditsByVendor = $vcQuery->get()->groupBy('vendor_id');

        return $vendors->map(function (AccountsVendor $v) use ($billsByVendor, $creditsByVendor) {
            $name = $v->display_name
                ?: ($v->company_name ?: ($v->name ?: trim(($v->first_name ?? '') . ' ' . ($v->last_name ?? ''))));
            $bills = $billsByVendor->get($v->id, collect());
            $vcs = $creditsByVendor->get($v->id, collect());

            $opening = round((float) $v->opening_balance, 2);
            $billed = round((float) $bills->sum('total'), 2);
            $paid = round((float) $bills->sum('amount_paid'), 2);
            $openBillBal = round((float) $bills->sum('balance_due'), 2);
            $unusedCredits = round((float) $vcs->sum('credits_remaining'), 2);
            $closing = round($opening + $openBillBal - $unusedCredits, 2);

            return [
                'vendor_id'       => $v->id,
                'vendor_name'     => $name ?: ('Vendor #' . $v->id),
                'email'           => $v->email ?? '',
                'currency'        => $v->currency ?? 'INR',
                'opening_balance' => $opening,
                'billed_amount'   => $billed,
                'paid_amount'     => $paid,
                'unused_credits'  => $unusedCredits,
                'closing_balance' => $closing,
            ];
        })->filter(function (array $row) use ($search, $request) {
            if ($search !== '' && !str_contains(strtolower($row['vendor_name']), $search)) {
                return false;
            }
            if ($request->boolean('non_zero_only', false)) {
                return abs($row['closing_balance']) > 0.001 || $row['billed_amount'] > 0;
            }
            return $row['opening_balance'] != 0.0 || $row['billed_amount'] > 0 || $row['unused_credits'] > 0;
        })->values();
    }

    /* =====================================================================
     * 2. AP Aging Summary (r33)
     * ===================================================================== */

    public function apAgingSummary(Request $request): JsonResponse
    {
        $request->validate([
            'as_of_date'      => 'nullable|date',
            'vendor_id'       => 'nullable|integer',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:vendor_name,current,days_1_15,days_16_30,days_31_45,above_45,total_balance,bill_count',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $asOf = $request->filled('as_of_date')
            ? Carbon::parse($request->input('as_of_date'))->toDateString()
            : Carbon::now()->toDateString();

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        $data = $this->buildApAgingSummaryData($request, $asOf);

        $comparison = $this->buildAsOfComparison(
            $compareWith,
            $comparePeriods,
            $asOf,
            $data['summary']['total_payable'],
            $data['summary']['total_bills'],
            function (string $compareAsOf) use ($request) {
                $d = $this->buildApAgingSummaryData($request, $compareAsOf);
                return [
                    'count'  => $d['summary']['total_bills'],
                    'amount' => $d['summary']['total_payable'],
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r33',
                'name'            => 'AP Aging Summary',
                'category'        => 'Payables',
                'as_of_date'      => $asOf,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary'    => $data['summary'],
            'comparison' => $comparison,
            'rows'       => $data['rows'],
        ]);
    }

    public function exportApAgingSummary(Request $request): StreamedResponse
    {
        $asOf = $request->filled('as_of_date')
            ? Carbon::parse($request->input('as_of_date'))->toDateString()
            : Carbon::now()->toDateString();
        $data = $this->buildApAgingSummaryData($request, $asOf);

        $columnDefs = [
            'vendor_name'   => ['Vendor Name', fn ($r) => $r['vendor_name']],
            'current'       => ['Current', fn ($r) => number_format((float) $r['current'], 2, '.', '')],
            'days_1_15'     => ['1 - 15 Days', fn ($r) => number_format((float) $r['days_1_15'], 2, '.', '')],
            'days_16_30'    => ['16 - 30 Days', fn ($r) => number_format((float) $r['days_16_30'], 2, '.', '')],
            'days_31_45'    => ['31 - 45 Days', fn ($r) => number_format((float) $r['days_31_45'], 2, '.', '')],
            'above_45'      => ['> 45 Days', fn ($r) => number_format((float) $r['above_45'], 2, '.', '')],
            'bill_count'    => ['Open Bills', fn ($r) => $r['bill_count']],
            'total_balance' => ['Total', fn ($r) => number_format((float) $r['total_balance'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $data['rows'],
            $columnDefs,
            $request->input('columns'),
            'ap_aging_summary_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function buildApAgingSummaryData(Request $request, string $asOf): array
    {
        $details = $this->collectOpenAgingBills($request, $asOf);

        $rows = $details->groupBy(fn (array $r) => ($r['vendor_id'] ?? 'name') . '|' . $r['vendor_name'])
            ->map(function ($group) {
                $first = $group->first();
                return [
                    'vendor_id'     => $first['vendor_id'],
                    'vendor_name'   => $first['vendor_name'],
                    'current'       => round((float) $group->where('bucket_key', 'current')->sum('balance_due'), 2),
                    'days_1_15'     => round((float) $group->where('bucket_key', '1_15')->sum('balance_due'), 2),
                    'days_16_30'    => round((float) $group->where('bucket_key', '16_30')->sum('balance_due'), 2),
                    'days_31_45'    => round((float) $group->where('bucket_key', '31_45')->sum('balance_due'), 2),
                    'above_45'      => round((float) $group->where('bucket_key', 'above_45')->sum('balance_due'), 2),
                    'bill_count'    => $group->count(),
                    'total_balance' => round((float) $group->sum('balance_due'), 2),
                ];
            })
            ->values();

        $sortBy = $request->input('sort_by', 'total_balance');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        return [
            'rows'    => $rows,
            'summary' => [
                'total_vendors' => $rows->count(),
                'total_bills'   => $details->count(),
                'current'       => round((float) $rows->sum('current'), 2),
                'days_1_15'     => round((float) $rows->sum('days_1_15'), 2),
                'days_16_30'    => round((float) $rows->sum('days_16_30'), 2),
                'days_31_45'    => round((float) $rows->sum('days_31_45'), 2),
                'above_45'      => round((float) $rows->sum('above_45'), 2),
                'total_payable' => round((float) $rows->sum('total_balance'), 2),
            ],
        ];
    }

    /* =====================================================================
     * 3. AP Aging Details (r34)
     * ===================================================================== */

    public function apAgingDetails(Request $request): JsonResponse
    {
        $request->validate([
            'as_of_date'      => 'nullable|date',
            'vendor_id'       => 'nullable|integer',
            'aging_bucket'    => 'nullable|in:all,current,1_15,16_30,31_45,above_45',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:bill_date,due_date,bill_number,vendor_name,aging_days,total,balance_due',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $asOf = $request->filled('as_of_date')
            ? Carbon::parse($request->input('as_of_date'))->toDateString()
            : Carbon::now()->toDateString();

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        $rows = $this->collectOpenAgingBills($request, $asOf);

        $sortBy = $request->input('sort_by', 'aging_days');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $currentTotal = round((float) $rows->sum('balance_due'), 2);
        $comparison = $this->buildAsOfComparison(
            $compareWith,
            $comparePeriods,
            $asOf,
            $currentTotal,
            $rows->count(),
            function (string $compareAsOf) use ($request) {
                $r = $this->collectOpenAgingBills($request, $compareAsOf);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('balance_due'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r34',
                'name'            => 'AP Aging Details',
                'category'        => 'Payables',
                'as_of_date'      => $asOf,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_bills'      => $rows->count(),
                'total_billed'     => round((float) $rows->sum('total'), 2),
                'total_balance'    => $currentTotal,
                'average_age_days' => $rows->count() > 0 ? round((float) $rows->avg('aging_days'), 1) : 0.0,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportApAgingDetails(Request $request): StreamedResponse
    {
        $asOf = $request->filled('as_of_date')
            ? Carbon::parse($request->input('as_of_date'))->toDateString()
            : Carbon::now()->toDateString();
        $rows = $this->collectOpenAgingBills($request, $asOf)->sortByDesc('aging_days')->values();

        $columnDefs = [
            'bill_date'    => ['Date', fn ($r) => $r['bill_date']],
            'bill_number'  => ['Bill #', fn ($r) => $r['bill_number']],
            'due_date'     => ['Due Date', fn ($r) => $r['due_date']],
            'vendor_name'  => ['Vendor Name', fn ($r) => $r['vendor_name']],
            'status'       => ['Status', fn ($r) => $r['status']],
            'aging_bucket' => ['Interval', fn ($r) => $r['aging_bucket']],
            'aging_days'   => ['Age (Days)', fn ($r) => $r['aging_days']],
            'total'        => ['Amount', fn ($r) => number_format((float) $r['total'], 2, '.', '')],
            'balance_due'  => ['Balance Due', fn ($r) => number_format((float) $r['balance_due'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'ap_aging_details_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectOpenAgingBills(Request $request, string $asOf)
    {
        $companyId = auth('api')->user()?->company_id;
        $asOfCarbon = Carbon::parse($asOf)->startOfDay();
        $bucketFilter = $request->input('aging_bucket', 'all');

        $query = AccountsBill::query()
            ->where('balance_due', '>', 0)
            ->whereNotIn('status', ['void', 'draft', 'Void', 'Draft'])
            ->whereDate('bill_date', '<=', $asOf);

        if ($companyId) {
            $query->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', (int) $request->vendor_id);
        }
        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $query->whereRaw('LOWER(status) = ?', [strtolower((string) $request->status)]);
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('bill_number', 'like', "%{$s}%")
                    ->orWhere('vendor_name', 'like', "%{$s}%")
                    ->orWhere('order_number', 'like', "%{$s}%");
            });
        }

        return $query->get()->map(function (AccountsBill $bill) use ($asOfCarbon) {
            $due = $bill->due_date
                ? Carbon::parse($bill->due_date)->startOfDay()
                : Carbon::parse($bill->bill_date)->startOfDay();

            $ageDays = max(0, (int) $due->diffInDays($asOfCarbon, false));

            if ($ageDays === 0) {
                $bucketKey = 'current';
                $bucketLabel = 'Current';
            } elseif ($ageDays <= 15) {
                $bucketKey = '1_15';
                $bucketLabel = '1 - 15 Days';
            } elseif ($ageDays <= 30) {
                $bucketKey = '16_30';
                $bucketLabel = '16 - 30 Days';
            } elseif ($ageDays <= 45) {
                $bucketKey = '31_45';
                $bucketLabel = '31 - 45 Days';
            } else {
                $bucketKey = 'above_45';
                $bucketLabel = 'Above 45 Days';
            }

            return [
                'id'           => $bill->id,
                'bill_number'  => $bill->bill_number,
                'bill_date'    => $bill->bill_date?->toDateString(),
                'due_date'     => $bill->due_date?->toDateString() ?? $bill->bill_date?->toDateString(),
                'vendor_id'    => $bill->vendor_id,
                'vendor_name'  => $bill->vendor_name ?? '—',
                'status'       => ucwords(str_replace('_', ' ', (string) ($bill->status ?: 'open'))),
                'bucket_key'   => $bucketKey,
                'aging_bucket' => $bucketLabel,
                'aging_days'   => $ageDays,
                'currency'     => $bill->currency ?? 'INR',
                'total'        => round((float) $bill->total, 2),
                'amount_paid'  => round((float) $bill->amount_paid, 2),
                'balance_due'  => round((float) $bill->balance_due, 2),
            ];
        })->when($bucketFilter && $bucketFilter !== 'all', function ($collection) use ($bucketFilter) {
            return $collection->where('bucket_key', $bucketFilter)->values();
        })->values();
    }

    /* =====================================================================
     * 4. Bill Details (r35)
     * ===================================================================== */

    public function billDetails(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'vendor_id'       => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:bill_date,due_date,bill_number,vendor_name,total,balance_due',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $sortBy = $request->input('sort_by', 'bill_date');
        $sortDir = $request->input('sort_dir', 'desc');

        $rows = $this->buildBillDetailsQuery($request, $dateFrom, $dateTo)
            ->orderBy($sortBy, $sortDir)
            ->orderByDesc('id')
            ->get();

        $totalBilled = round((float) $rows->sum('total'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalBilled,
            function (string $from, string $to) use ($request) {
                $r = $this->buildBillDetailsQuery($request, $from, $to)->get();
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('total'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r35',
                'name'            => 'Bill Details',
                'category'        => 'Payables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_bills'       => $rows->count(),
                'total_billed'      => $totalBilled,
                'total_paid'        => round((float) $rows->sum('amount_paid'), 2),
                'total_balance_due' => round((float) $rows->sum('balance_due'), 2),
            ],
            'comparison' => $comparison,
            'rows'       => $rows->map(fn (AccountsBill $b) => [
                'id'           => $b->id,
                'status'       => ucwords(str_replace('_', ' ', (string) ($b->status ?: 'open'))),
                'bill_date'    => $b->bill_date?->toDateString(),
                'due_date'     => $b->due_date?->toDateString(),
                'bill_number'  => $b->bill_number,
                'order_number' => $b->order_number ?? '',
                'vendor_id'    => $b->vendor_id,
                'vendor_name'  => $b->vendor_name ?? '—',
                'currency'     => $b->currency ?? 'INR',
                'subtotal'     => round((float) $b->subtotal, 2),
                'discount'     => round((float) $b->discount_amount, 2),
                'tax_total'    => round((float) $b->tax_total, 2),
                'total'        => round((float) $b->total, 2),
                'amount_paid'  => round((float) $b->amount_paid, 2),
                'balance_due'  => round((float) $b->balance_due, 2),
            ])->values(),
        ]);
    }

    public function exportBillDetails(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->buildBillDetailsQuery($request, $dateFrom, $dateTo)
            ->orderByDesc('bill_date')
            ->orderByDesc('id')
            ->get();

        $columnDefs = [
            'status'       => ['Status', fn ($b) => ucwords(str_replace('_', ' ', (string) ($b->status ?: 'open')))],
            'bill_date'    => ['Bill Date', fn ($b) => $b->bill_date?->toDateString()],
            'due_date'     => ['Due Date', fn ($b) => $b->due_date?->toDateString()],
            'bill_number'  => ['Bill #', fn ($b) => $b->bill_number],
            'order_number' => ['Order Number', fn ($b) => $b->order_number ?? ''],
            'vendor_name'  => ['Vendor Name', fn ($b) => $b->vendor_name ?? ''],
            'total'        => ['Bill Amount', fn ($b) => number_format((float) $b->total, 2, '.', '')],
            'amount_paid'  => ['Amount Paid', fn ($b) => number_format((float) $b->amount_paid, 2, '.', '')],
            'balance_due'  => ['Balance Due', fn ($b) => number_format((float) $b->balance_due, 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'bill_details_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function buildBillDetailsQuery(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $query = AccountsBill::query();

        if ($companyId) {
            $query->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $query->whereDate('bill_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('bill_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', (int) $request->vendor_id);
        }
        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $query->whereRaw('LOWER(status) = ?', [strtolower((string) $request->status)]);
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('bill_number', 'like', "%{$s}%")
                    ->orWhere('vendor_name', 'like', "%{$s}%")
                    ->orWhere('order_number', 'like', "%{$s}%");
            });
        }

        return $query;
    }

    /* =====================================================================
     * 5. Vendor Credit Details (r36)
     * ===================================================================== */

    public function vendorCreditDetails(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'vendor_id'       => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:vendor_credit_date,credit_note_number,vendor_name,total,credits_remaining',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $sortBy = $request->input('sort_by', 'vendor_credit_date');
        $sortDir = $request->input('sort_dir', 'desc');

        $rows = $this->buildVendorCreditQuery($request, $dateFrom, $dateTo)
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
                $r = $this->buildVendorCreditQuery($request, $from, $to)->get();
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('total'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r36',
                'name'            => 'Vendor Credit Details',
                'category'        => 'Payables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_vendor_credits' => $rows->count(),
                'total_amount'         => $totalAmount,
                'total_credits_used'   => round((float) $rows->sum('credits_used'), 2),
                'total_balance'        => round((float) $rows->sum('credits_remaining'), 2),
            ],
            'comparison' => $comparison,
            'rows'       => $rows->map(fn (AccountsVendorCredit $vc) => [
                'id'                 => $vc->id,
                'status'             => ucwords(str_replace('_', ' ', (string) ($vc->status ?: 'open'))),
                'vendor_credit_date' => $vc->vendor_credit_date?->toDateString(),
                'credit_note_number' => $vc->credit_note_number,
                'order_number'       => $vc->order_number ?? '',
                'vendor_id'          => $vc->vendor_id,
                'vendor_name'        => $vc->vendor_name ?? '—',
                'currency'           => $vc->currency ?? 'INR',
                'total'              => round((float) $vc->total, 2),
                'credits_used'       => round((float) $vc->credits_used, 2),
                'balance'            => round((float) $vc->credits_remaining, 2),
            ])->values(),
        ]);
    }

    public function exportVendorCreditDetails(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->buildVendorCreditQuery($request, $dateFrom, $dateTo)
            ->orderByDesc('vendor_credit_date')
            ->orderByDesc('id')
            ->get();

        $columnDefs = [
            'status'             => ['Status', fn ($vc) => ucwords(str_replace('_', ' ', (string) ($vc->status ?: 'open')))],
            'vendor_credit_date' => ['Date', fn ($vc) => $vc->vendor_credit_date?->toDateString()],
            'credit_note_number' => ['Vendor Credit #', fn ($vc) => $vc->credit_note_number],
            'order_number'       => ['Order Number', fn ($vc) => $vc->order_number ?? ''],
            'vendor_name'        => ['Vendor Name', fn ($vc) => $vc->vendor_name ?? ''],
            'total'              => ['Vendor Credit Amount', fn ($vc) => number_format((float) $vc->total, 2, '.', '')],
            'credits_used'       => ['Credits Used', fn ($vc) => number_format((float) $vc->credits_used, 2, '.', '')],
            'balance'            => ['Balance', fn ($vc) => number_format((float) $vc->credits_remaining, 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'vendor_credit_details_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function buildVendorCreditQuery(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $query = AccountsVendorCredit::query();

        if ($companyId) {
            $query->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $query->whereDate('vendor_credit_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('vendor_credit_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', (int) $request->vendor_id);
        }
        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $query->whereRaw('LOWER(status) = ?', [strtolower((string) $request->status)]);
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('credit_note_number', 'like', "%{$s}%")
                    ->orWhere('vendor_name', 'like', "%{$s}%")
                    ->orWhere('order_number', 'like', "%{$s}%");
            });
        }

        return $query;
    }

    /* =====================================================================
     * 6. Payments Made (r37)
     * ===================================================================== */

    public function paymentsMade(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'vendor_id'       => 'nullable|integer',
            'payment_mode'    => 'nullable|string|max:100',
            'paid_through'    => 'nullable|string|max:150',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:payment_date,payment_number,vendor_name,amount_paid,excess_amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectCombinedPaymentsMade($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'payment_date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $byMode = $rows->groupBy(fn (array $r) => $r['payment_mode'] ?: 'Other')
            ->map(fn ($group, $mode) => [
                'payment_mode' => $mode,
                'count'        => $group->count(),
                'amount'       => round((float) $group->sum('amount_paid'), 2),
            ])
            ->values();

        $totalPaid = round((float) $rows->sum('amount_paid'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalPaid,
            function (string $from, string $to) use ($request) {
                $r = $this->collectCombinedPaymentsMade($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('amount_paid'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r37',
                'name'            => 'Payments Made',
                'category'        => 'Payables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_payments'      => $rows->count(),
                'total_amount_paid'   => $totalPaid,
                'total_unused_amount' => round((float) $rows->sum('excess_amount'), 2),
                'total_tds_amount'    => round((float) $rows->sum('tds_amount'), 2),
            ],
            'comparison'      => $comparison,
            'by_payment_mode' => $byMode,
            'rows'            => $rows,
        ]);
    }

    public function exportPaymentsMade(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectCombinedPaymentsMade($request, $dateFrom, $dateTo)
            ->sortByDesc('payment_date')
            ->values();

        $columnDefs = [
            'payment_date'     => ['Date', fn ($r) => $r['payment_date']],
            'payment_number'   => ['Payment #', fn ($r) => $r['payment_number']],
            'reference_number' => ['Reference #', fn ($r) => $r['reference_number']],
            'vendor_name'      => ['Vendor Name', fn ($r) => $r['vendor_name']],
            'bill_number'      => ['Bill #', fn ($r) => $r['bill_number']],
            'payment_mode'     => ['Mode', fn ($r) => $r['payment_mode']],
            'paid_through'     => ['Paid Through', fn ($r) => $r['paid_through']],
            'status'           => ['Status', fn ($r) => $r['status']],
            'excess_amount'    => ['Unused Amount', fn ($r) => number_format((float) $r['excess_amount'], 2, '.', '')],
            'amount_paid'      => ['Amount', fn ($r) => number_format((float) $r['amount_paid'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'payments_made_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectCombinedPaymentsMade(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $statusFilter = $request->filled('status') ? strtolower(trim((string) $request->status)) : 'all';
        $modeFilter = $request->filled('payment_mode') ? trim((string) $request->payment_mode) : 'all';
        $paidThroughFilter = $request->filled('paid_through') ? trim((string) $request->paid_through) : 'all';
        $search = $request->filled('search') ? trim((string) $request->search) : '';

        $combined = collect();

        // 1. Bill Payments (accounts_bill_payments joined with accounts_bills)
        if (in_array($statusFilter, ['all', 'paid'], true)) {
            $bpQuery = AccountsBillPayment::query()
                ->join('accounts_bills as b', 'b.id', '=', 'accounts_bill_payments.bill_id')
                ->whereNull('b.deleted_at');

            if ($companyId) {
                $bpQuery->where(function ($q) use ($companyId) {
                    $q->where('accounts_bill_payments.company_id', $companyId)
                        ->orWhereNull('accounts_bill_payments.company_id');
                });
            }
            if ($dateFrom) {
                $bpQuery->whereDate('accounts_bill_payments.payment_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $bpQuery->whereDate('accounts_bill_payments.payment_date', '<=', $dateTo);
            }
            if ($request->filled('vendor_id')) {
                $bpQuery->where('accounts_bill_payments.vendor_id', (int) $request->vendor_id);
            }
            if (strtolower($modeFilter) !== 'all') {
                $bpQuery->where('accounts_bill_payments.payment_mode', $modeFilter);
            }
            if (strtolower($paidThroughFilter) !== 'all') {
                $bpQuery->where('accounts_bill_payments.paid_through', $paidThroughFilter);
            }
            if ($search !== '') {
                $bpQuery->where(function ($q) use ($search) {
                    $q->where('accounts_bill_payments.payment_number', 'like', "%{$search}%")
                        ->orWhere('accounts_bill_payments.reference_number', 'like', "%{$search}%")
                        ->orWhere('b.vendor_name', 'like', "%{$search}%")
                        ->orWhere('b.bill_number', 'like', "%{$search}%");
                });
            }

            $billPayments = $bpQuery->select([
                'accounts_bill_payments.id',
                'accounts_bill_payments.payment_number',
                'accounts_bill_payments.payment_date',
                'accounts_bill_payments.reference_number',
                'accounts_bill_payments.vendor_id',
                'accounts_bill_payments.amount',
                'accounts_bill_payments.payment_mode',
                'accounts_bill_payments.paid_through',
                'accounts_bill_payments.notes',
                'b.vendor_name',
                'b.bill_number',
                'b.currency',
            ])->get();

            foreach ($billPayments as $p) {
                $amount = round((float) $p->amount, 2);
                $combined->push([
                    'id'               => 'bill_pay_' . $p->id,
                    'source'           => 'bill_payment',
                    'payment_number'   => $p->payment_number,
                    'payment_date'     => is_string($p->payment_date) ? substr($p->payment_date, 0, 10) : $p->payment_date?->toDateString(),
                    'reference_number' => $p->reference_number ?? '',
                    'vendor_id'        => $p->vendor_id,
                    'vendor_name'      => $p->vendor_name ?? '—',
                    'bill_number'      => $p->bill_number ?? '',
                    'payment_mode'     => $p->payment_mode ?: 'Bank Transfer',
                    'paid_through'     => $p->paid_through ?? '',
                    'currency'         => $p->currency ?? 'INR',
                    'amount_paid'      => $amount,
                    'excess_amount'    => 0.0,
                    'tds_amount'       => 0.0,
                    'status'           => 'Paid',
                    'notes'            => $p->notes ?? '',
                ]);
            }
        }

        // 2. Payments Made (accounts_payments_made + accounts_payment_made_bills)
        $pmQuery = AccountsPaymentMade::query()->with('bills');
        if ($companyId) {
            $pmQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $pmQuery->whereDate('payment_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $pmQuery->whereDate('payment_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $pmQuery->where('vendor_id', (int) $request->vendor_id);
        }
        if (strtolower($modeFilter) !== 'all') {
            $pmQuery->where('payment_mode', $modeFilter);
        }
        if (strtolower($paidThroughFilter) !== 'all') {
            $pmQuery->where('paid_through', $paidThroughFilter);
        }
        if ($statusFilter !== 'all') {
            $pmQuery->whereRaw('LOWER(status) = ?', [$statusFilter]);
        }
        if ($search !== '') {
            $pmQuery->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%");
            });
        }

        foreach ($pmQuery->get() as $pm) {
            $billNumbers = $pm->bills->pluck('bill_number')->filter()->implode(', ');
            $combined->push([
                'id'               => 'pm_' . $pm->id,
                'source'           => 'payment_made',
                'payment_number'   => $pm->payment_number,
                'payment_date'     => $pm->payment_date?->toDateString(),
                'reference_number' => $pm->reference_number ?? '',
                'vendor_id'        => $pm->vendor_id,
                'vendor_name'      => $pm->vendor_name ?? '—',
                'bill_number'      => $billNumbers,
                'payment_mode'     => $pm->payment_mode ?: 'Cash',
                'paid_through'     => $pm->paid_through ?? '',
                'currency'         => $pm->currency ?? 'INR',
                'amount_paid'      => round((float) $pm->amount_paid, 2),
                'excess_amount'    => round((float) $pm->excess_amount, 2),
                'tds_amount'       => round((float) $pm->tds_amount, 2),
                'status'           => ucwords(str_replace('_', ' ', (string) ($pm->status ?: 'paid'))),
                'notes'            => $pm->internal_notes ?? '',
            ]);
        }

        return $combined->values();
    }

    /* =====================================================================
     * 7. Refund History - Payables (r38)
     * ===================================================================== */

    public function refundHistory(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'vendor_id'       => 'nullable|integer',
            'payment_mode'    => 'nullable|string|max:100',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:payment_date,payment_number,vendor_name,refunded_amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $sortBy = $request->input('sort_by', 'payment_date');
        $sortDir = $request->input('sort_dir', 'desc');

        $rows = $this->buildPayableRefundHistoryQuery($request, $dateFrom, $dateTo)
            ->orderBy($sortBy, $sortDir)
            ->orderByDesc('id')
            ->get();

        $byMode = $rows->groupBy(fn (AccountsPaymentMade $p) => $p->payment_mode ?: 'Other')
            ->map(fn ($group, $mode) => [
                'payment_mode' => $mode,
                'count'        => $group->count(),
                'amount'       => round((float) $group->sum('refunded_amount'), 2),
            ])
            ->values();

        $currentRefunded = round((float) $rows->sum('refunded_amount'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $currentRefunded,
            function (string $from, string $to) use ($request) {
                $r = $this->buildPayableRefundHistoryQuery($request, $from, $to)->get();
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('refunded_amount'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r38',
                'name'            => 'Refund History',
                'category'        => 'Payables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_refunds'         => $rows->count(),
                'total_refunded_amount' => $currentRefunded,
            ],
            'comparison'      => $comparison,
            'by_payment_mode' => $byMode,
            'rows'            => $rows->map(fn (AccountsPaymentMade $pm) => [
                'id'                 => $pm->id,
                'refund_date'        => $pm->payment_date?->toDateString(),
                'transaction_type'   => 'Vendor Payment Refund',
                'transaction_number' => $pm->payment_number,
                'reference_number'   => $pm->reference_number ?? '',
                'vendor_id'          => $pm->vendor_id,
                'vendor_name'        => $pm->vendor_name ?? '—',
                'payment_mode'       => $pm->payment_mode ?? 'Cash',
                'deposit_to'         => $pm->deposit_to ?? ($pm->paid_through ?? ''),
                'currency'           => $pm->currency ?? 'INR',
                'original_amount'    => round((float) $pm->amount_paid, 2),
                'refunded_amount'    => round((float) $pm->refunded_amount, 2),
                'status'             => ucwords(str_replace('_', ' ', (string) ($pm->status ?: 'refunded'))),
                'notes'              => $pm->internal_notes ?? '',
            ])->values(),
        ]);
    }

    public function exportRefundHistory(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->buildPayableRefundHistoryQuery($request, $dateFrom, $dateTo)
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->get();

        $columnDefs = [
            'refund_date'        => ['Date', fn ($pm) => $pm->payment_date?->toDateString()],
            'transaction_number' => ['Transaction #', fn ($pm) => $pm->payment_number],
            'reference_number'   => ['Reference #', fn ($pm) => $pm->reference_number ?? ''],
            'vendor_name'        => ['Vendor Name', fn ($pm) => $pm->vendor_name ?? ''],
            'payment_mode'       => ['Mode', fn ($pm) => $pm->payment_mode ?? ''],
            'deposit_to'         => ['Deposit To', fn ($pm) => $pm->deposit_to ?? ($pm->paid_through ?? '')],
            'status'             => ['Status', fn ($pm) => ucwords(str_replace('_', ' ', (string) ($pm->status ?: 'refunded')))],
            'refunded_amount'    => ['Amount Refunded', fn ($pm) => number_format((float) $pm->refunded_amount, 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'payable_refund_history_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function buildPayableRefundHistoryQuery(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;

        $query = AccountsPaymentMade::query()
            ->where(function ($q) {
                $q->where('refunded_amount', '>', 0)
                    ->orWhereRaw('LOWER(status) = ?', ['refunded']);
            });

        if ($companyId) {
            $query->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $query->whereDate('payment_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('payment_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', (int) $request->vendor_id);
        }
        if ($request->filled('payment_mode') && strtolower($request->payment_mode) !== 'all') {
            $query->where('payment_mode', $request->payment_mode);
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('payment_number', 'like', "%{$s}%")
                    ->orWhere('vendor_name', 'like', "%{$s}%")
                    ->orWhere('reference_number', 'like', "%{$s}%");
            });
        }

        return $query;
    }

    /* =====================================================================
     * 8. Purchase Order Details (r39)
     * ===================================================================== */

    public function purchaseOrderDetails(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'vendor_id'       => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:po_date,delivery_date,po_number,vendor_name,total',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $sortBy = $request->input('sort_by', 'po_date');
        $sortDir = $request->input('sort_dir', 'desc');

        $rows = $this->buildPurchaseOrderQuery($request, $dateFrom, $dateTo)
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
                $r = $this->buildPurchaseOrderQuery($request, $from, $to)->get();
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('total'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r39',
                'name'            => 'Purchase Order Details',
                'category'        => 'Payables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_purchase_orders' => $rows->count(),
                'total_amount'          => $totalAmount,
                'total_tax'             => round((float) $rows->sum('tax_total'), 2),
            ],
            'comparison' => $comparison,
            'rows'       => $rows->map(fn (AccountsPurchaseOrder $po) => [
                'id'               => $po->id,
                'status'           => ucwords(str_replace('_', ' ', (string) ($po->status ?: 'draft'))),
                'po_date'          => $po->po_date?->toDateString(),
                'delivery_date'    => $po->delivery_date?->toDateString(),
                'po_number'        => $po->po_number,
                'reference_number' => $po->reference_number ?? '',
                'vendor_id'        => $po->vendor_id,
                'vendor_name'      => $po->vendor_name ?? '—',
                'currency'         => $po->currency ?? 'INR',
                'subtotal'         => round((float) $po->subtotal, 2),
                'discount_amount'  => round((float) $po->discount_amount, 2),
                'tax_total'        => round((float) $po->tax_total, 2),
                'total'            => round((float) $po->total, 2),
            ])->values(),
        ]);
    }

    public function exportPurchaseOrderDetails(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->buildPurchaseOrderQuery($request, $dateFrom, $dateTo)
            ->orderByDesc('po_date')
            ->orderByDesc('id')
            ->get();

        $columnDefs = [
            'status'           => ['Status', fn ($po) => ucwords(str_replace('_', ' ', (string) ($po->status ?: 'draft')))],
            'po_date'          => ['Date', fn ($po) => $po->po_date?->toDateString()],
            'delivery_date'    => ['Delivery Date', fn ($po) => $po->delivery_date?->toDateString()],
            'po_number'        => ['Purchase Order #', fn ($po) => $po->po_number],
            'reference_number' => ['Reference #', fn ($po) => $po->reference_number ?? ''],
            'vendor_name'      => ['Vendor Name', fn ($po) => $po->vendor_name ?? ''],
            'total'            => ['Amount', fn ($po) => number_format((float) $po->total, 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'purchase_order_details_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    /* =====================================================================
     * 9. Purchase Orders by Vendor (r40)
     * ===================================================================== */

    public function purchaseOrdersByVendor(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'vendor_id'       => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:vendor_name,order_count,subtotal,tax_total,total_amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectPurchaseOrdersByVendor($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'total_amount');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalAmount = round((float) $rows->sum('total_amount'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            (int) $rows->sum('order_count'),
            $totalAmount,
            function (string $from, string $to) use ($request) {
                $r = $this->collectPurchaseOrdersByVendor($request, $from, $to);
                return [
                    'count'  => (int) $r->sum('order_count'),
                    'amount' => round((float) $r->sum('total_amount'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r40',
                'name'            => 'Purchase Orders by Vendor',
                'category'        => 'Payables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_vendors'         => $rows->count(),
                'total_purchase_orders' => (int) $rows->sum('order_count'),
                'total_amount'          => $totalAmount,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportPurchaseOrdersByVendor(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectPurchaseOrdersByVendor($request, $dateFrom, $dateTo)
            ->sortByDesc('total_amount')
            ->values();

        $columnDefs = [
            'vendor_name'  => ['Vendor Name', fn ($r) => $r['vendor_name']],
            'order_count'  => ['Purchase Order Count', fn ($r) => $r['order_count']],
            'subtotal'     => ['Subtotal', fn ($r) => number_format((float) $r['subtotal'], 2, '.', '')],
            'tax_total'    => ['Tax Amount', fn ($r) => number_format((float) $r['tax_total'], 2, '.', '')],
            'total_amount' => ['Total Amount', fn ($r) => number_format((float) $r['total_amount'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'purchase_orders_by_vendor_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectPurchaseOrdersByVendor(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $orders = $this->buildPurchaseOrderQuery($request, $dateFrom, $dateTo)->get();

        return $orders->groupBy(fn (AccountsPurchaseOrder $po) => ($po->vendor_id ?? 'name') . '|' . ($po->vendor_name ?? '—'))
            ->map(function ($group) {
                $first = $group->first();
                return [
                    'vendor_id'    => $first->vendor_id,
                    'vendor_name'  => $first->vendor_name ?? '—',
                    'order_count'  => $group->count(),
                    'subtotal'     => round((float) $group->sum('subtotal'), 2),
                    'tax_total'    => round((float) $group->sum('tax_total'), 2),
                    'total_amount' => round((float) $group->sum('total'), 2),
                ];
            })
            ->values();
    }

    /* =====================================================================
     * 10. Purchase Order By Item (r41)
     * ===================================================================== */

    public function purchaseOrderByItem(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'vendor_id'       => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:item_name,quantity,average_price,amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectPurchaseOrdersByItem($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'amount');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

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
                $r = $this->collectPurchaseOrdersByItem($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('amount'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r41',
                'name'            => 'Purchase Order By Item',
                'category'        => 'Payables',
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
            'rows'       => $rows,
        ]);
    }

    public function exportPurchaseOrderByItem(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectPurchaseOrdersByItem($request, $dateFrom, $dateTo)
            ->sortByDesc('amount')
            ->values();

        $columnDefs = [
            'item_name'     => ['Item Name', fn ($r) => $r['item_name']],
            'order_count'   => ['Orders', fn ($r) => $r['order_count']],
            'quantity'      => ['Quantity Ordered', fn ($r) => number_format((float) $r['quantity'], 2, '.', '')],
            'average_price' => ['Average Price', fn ($r) => number_format((float) $r['average_price'], 2, '.', '')],
            'tax_amount'    => ['Tax Amount', fn ($r) => number_format((float) $r['tax_amount'], 2, '.', '')],
            'amount'        => ['Amount', fn ($r) => number_format((float) $r['amount'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'purchase_order_by_item_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectPurchaseOrdersByItem(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;

        $query = AccountsPurchaseOrderItem::query()
            ->join('accounts_purchase_orders as po', 'po.id', '=', 'accounts_purchase_order_items.purchase_order_id')
            ->whereNull('po.deleted_at');

        if ($companyId) {
            $query->where(fn ($q) => $q->where('po.company_id', $companyId)->orWhereNull('po.company_id'));
        }
        if ($dateFrom) {
            $query->whereDate('po.po_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('po.po_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $query->where('po.vendor_id', (int) $request->vendor_id);
        }
        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $query->whereRaw('LOWER(po.status) = ?', [strtolower((string) $request->status)]);
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('accounts_purchase_order_items.name', 'like', "%{$s}%")
                    ->orWhere('po.po_number', 'like', "%{$s}%")
                    ->orWhere('po.vendor_name', 'like', "%{$s}%");
            });
        }

        $items = $query->select([
            'accounts_purchase_order_items.item_id',
            'accounts_purchase_order_items.name as item_name',
            'accounts_purchase_order_items.purchase_order_id',
            'accounts_purchase_order_items.qty',
            'accounts_purchase_order_items.tax_amount',
            'accounts_purchase_order_items.amount',
        ])->get();

        return $items->groupBy(fn ($it) => ($it->item_id ?? 'name') . '|' . ($it->item_name ?? '—'))
            ->map(function ($group) {
                $first = $group->first();
                $qty = round((float) $group->sum('qty'), 2);
                $amt = round((float) $group->sum('amount'), 2);
                return [
                    'item_id'       => $first->item_id,
                    'item_name'     => $first->item_name ?? '—',
                    'order_count'   => $group->pluck('purchase_order_id')->unique()->count(),
                    'quantity'      => $qty,
                    'average_price' => $qty > 0 ? round($amt / $qty, 2) : 0.0,
                    'tax_amount'    => round((float) $group->sum('tax_amount'), 2),
                    'amount'        => $amt,
                ];
            })
            ->values();
    }

    private function buildPurchaseOrderQuery(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $query = AccountsPurchaseOrder::query();

        if ($companyId) {
            $query->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $query->whereDate('po_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('po_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', (int) $request->vendor_id);
        }
        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $query->whereRaw('LOWER(status) = ?', [strtolower((string) $request->status)]);
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('po_number', 'like', "%{$s}%")
                    ->orWhere('vendor_name', 'like', "%{$s}%")
                    ->orWhere('reference_number', 'like', "%{$s}%");
            });
        }

        return $query;
    }

    /* =====================================================================
     * 11. Payable Summary (r42)
     * ===================================================================== */

    public function payableSummary(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'vendor_id'       => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:transaction_date,transaction_number,vendor_name,total,balance',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectPayableSummaryRows($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'transaction_date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalPayable = round((float) $rows->sum('total'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalPayable,
            function (string $from, string $to) use ($request) {
                $r = $this->collectPayableSummaryRows($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('total'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r42',
                'name'            => 'Payable Summary',
                'category'        => 'Payables',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_transactions' => $rows->count(),
                'total_amount'       => $totalPayable,
                'total_balance'      => round((float) $rows->sum('balance'), 2),
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportPayableSummary(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectPayableSummaryRows($request, $dateFrom, $dateTo)
            ->sortByDesc('transaction_date')
            ->values();

        $columnDefs = [
            'vendor_name'        => ['Vendor Name', fn ($r) => $r['vendor_name']],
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
            'payable_summary_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectPayableSummaryRows(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $statusFilter = $request->filled('status') ? strtolower(trim((string) $request->status)) : 'all';
        $search = $request->filled('search') ? trim((string) $request->search) : '';
        $rows = collect();

        // Bills (+)
        $billQuery = AccountsBill::query();
        if ($companyId) {
            $billQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $billQuery->whereDate('bill_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $billQuery->whereDate('bill_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $billQuery->where('vendor_id', (int) $request->vendor_id);
        }
        if ($statusFilter !== 'all') {
            $billQuery->whereRaw('LOWER(status) = ?', [$statusFilter]);
        } else {
            $billQuery->whereNotIn('status', ['void', 'Void']);
        }
        if ($search !== '') {
            $billQuery->where(function ($q) use ($search) {
                $q->where('bill_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%");
            });
        }

        foreach ($billQuery->get() as $bill) {
            $rows->push([
                'id'                 => 'bill_' . $bill->id,
                'vendor_id'          => $bill->vendor_id,
                'vendor_name'        => $bill->vendor_name ?? '—',
                'transaction_date'   => $bill->bill_date?->toDateString(),
                'transaction_number' => $bill->bill_number,
                'reference_number'   => $bill->order_number ?? '',
                'status'             => ucwords(str_replace('_', ' ', (string) ($bill->status ?: 'open'))),
                'transaction_type'   => 'Bill',
                'currency'           => $bill->currency ?? 'INR',
                'total'              => round((float) $bill->total, 2),
                'balance'            => round((float) $bill->balance_due, 2),
            ]);
        }

        // Vendor Credits (-)
        $vcQuery = AccountsVendorCredit::query();
        if ($companyId) {
            $vcQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $vcQuery->whereDate('vendor_credit_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $vcQuery->whereDate('vendor_credit_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $vcQuery->where('vendor_id', (int) $request->vendor_id);
        }
        if ($statusFilter !== 'all') {
            $vcQuery->whereRaw('LOWER(status) = ?', [$statusFilter]);
        } else {
            $vcQuery->whereNotIn('status', ['void', 'Void']);
        }
        if ($search !== '') {
            $vcQuery->where(function ($q) use ($search) {
                $q->where('credit_note_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%");
            });
        }

        foreach ($vcQuery->get() as $vc) {
            $rows->push([
                'id'                 => 'vc_' . $vc->id,
                'vendor_id'          => $vc->vendor_id,
                'vendor_name'        => $vc->vendor_name ?? '—',
                'transaction_date'   => $vc->vendor_credit_date?->toDateString(),
                'transaction_number' => $vc->credit_note_number,
                'reference_number'   => $vc->order_number ?? '',
                'status'             => ucwords(str_replace('_', ' ', (string) ($vc->status ?: 'open'))),
                'transaction_type'   => 'Vendor Credit',
                'currency'           => $vc->currency ?? 'INR',
                'total'              => round(-1 * (float) $vc->total, 2),
                'balance'            => round(-1 * (float) $vc->credits_remaining, 2),
            ]);
        }

        return $rows->values();
    }

    /* =====================================================================
     * 12. Payable Details (r43)
     * ===================================================================== */

    public function payableDetails(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'vendor_id'       => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:transaction_date,transaction_number,vendor_name,item_name,quantity,total',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectPayableDetailRows($request, $dateFrom, $dateTo);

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
                $r = $this->collectPayableDetailRows($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('total'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r43',
                'name'            => 'Payable Details',
                'category'        => 'Payables',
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

    public function exportPayableDetails(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectPayableDetailRows($request, $dateFrom, $dateTo)
            ->sortByDesc('transaction_date')
            ->values();

        $columnDefs = [
            'vendor_name'        => ['Vendor Name', fn ($r) => $r['vendor_name']],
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
            'payable_details_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectPayableDetailRows(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $statusFilter = $request->filled('status') ? strtolower(trim((string) $request->status)) : 'all';
        $search = $request->filled('search') ? trim((string) $request->search) : '';
        $rows = collect();

        // 1. Bill line items (+)
        $itemQuery = AccountsBillItem::query()
            ->join('accounts_bills as b', 'b.id', '=', 'accounts_bill_items.bill_id')
            ->whereNull('b.deleted_at');

        if ($companyId) {
            $itemQuery->where(fn ($q) => $q->where('b.company_id', $companyId)->orWhereNull('b.company_id'));
        }
        if ($dateFrom) {
            $itemQuery->whereDate('b.bill_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $itemQuery->whereDate('b.bill_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $itemQuery->where('b.vendor_id', (int) $request->vendor_id);
        }
        if ($statusFilter !== 'all') {
            $itemQuery->whereRaw('LOWER(b.status) = ?', [$statusFilter]);
        } else {
            $itemQuery->whereNotIn('b.status', ['void', 'Void']);
        }
        if ($search !== '') {
            $itemQuery->where(function ($q) use ($search) {
                $q->where('b.bill_number', 'like', "%{$search}%")
                    ->orWhere('b.vendor_name', 'like', "%{$search}%")
                    ->orWhere('accounts_bill_items.name', 'like', "%{$search}%");
            });
        }

        $items = $itemQuery->select([
            'accounts_bill_items.id',
            'accounts_bill_items.bill_id',
            'accounts_bill_items.name as item_name',
            'accounts_bill_items.qty',
            'accounts_bill_items.rate',
            'accounts_bill_items.tax_amount',
            'accounts_bill_items.amount',
            'accounts_bill_items.currency',
            'b.vendor_id',
            'b.vendor_name',
            'b.bill_date',
            'b.bill_number',
            'b.order_number',
            'b.status',
        ])->get();

        foreach ($items as $it) {
            $rows->push([
                'id'                 => 'bill_item_' . $it->id,
                'vendor_id'          => $it->vendor_id,
                'vendor_name'        => $it->vendor_name ?? '—',
                'transaction_date'   => is_string($it->bill_date) ? substr($it->bill_date, 0, 10) : $it->bill_date?->toDateString(),
                'transaction_number' => $it->bill_number,
                'reference_number'   => $it->order_number ?? '',
                'status'             => ucwords(str_replace('_', ' ', (string) ($it->status ?: 'open'))),
                'transaction_type'   => 'Bill',
                'item_name'          => $it->item_name ?? '—',
                'quantity'           => round((float) $it->qty, 2),
                'rate'               => round((float) $it->rate, 2),
                'currency'           => $it->currency ?? 'INR',
                'total'              => round((float) $it->amount + (float) $it->tax_amount, 2),
            ]);
        }

        // 2. Vendor Credit lines (-)
        $vcQuery = AccountsVendorCredit::query()->with('items');
        if ($companyId) {
            $vcQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $vcQuery->whereDate('vendor_credit_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $vcQuery->whereDate('vendor_credit_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $vcQuery->where('vendor_id', (int) $request->vendor_id);
        }
        if ($statusFilter !== 'all') {
            $vcQuery->whereRaw('LOWER(status) = ?', [$statusFilter]);
        } else {
            $vcQuery->whereNotIn('status', ['void', 'Void']);
        }
        if ($search !== '') {
            $vcQuery->where(function ($q) use ($search) {
                $q->where('credit_note_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%");
            });
        }

        foreach ($vcQuery->get() as $vc) {
            if ($vc->items->isEmpty()) {
                $rows->push([
                    'id'                 => 'vc_' . $vc->id,
                    'vendor_id'          => $vc->vendor_id,
                    'vendor_name'        => $vc->vendor_name ?? '—',
                    'transaction_date'   => $vc->vendor_credit_date?->toDateString(),
                    'transaction_number' => $vc->credit_note_number,
                    'reference_number'   => $vc->order_number ?? '',
                    'status'             => ucwords(str_replace('_', ' ', (string) ($vc->status ?: 'open'))),
                    'transaction_type'   => 'Vendor Credit',
                    'item_name'          => $vc->subject ?: 'Vendor Credit',
                    'quantity'           => 1.0,
                    'rate'               => round(-1 * (float) $vc->total, 2),
                    'currency'           => $vc->currency ?? 'INR',
                    'total'              => round(-1 * (float) $vc->total, 2),
                ]);
            } else {
                foreach ($vc->items as $vcItem) {
                    $rows->push([
                        'id'                 => 'vc_item_' . $vcItem->id,
                        'vendor_id'          => $vc->vendor_id,
                        'vendor_name'        => $vc->vendor_name ?? '—',
                        'transaction_date'   => $vc->vendor_credit_date?->toDateString(),
                        'transaction_number' => $vc->credit_note_number,
                        'reference_number'   => $vc->order_number ?? '',
                        'status'             => ucwords(str_replace('_', ' ', (string) ($vc->status ?: 'open'))),
                        'transaction_type'   => 'Vendor Credit',
                        'item_name'          => $vcItem->name ?? '—',
                        'quantity'           => round((float) ($vcItem->qty ?? 1), 2),
                        'rate'               => round(-1 * (float) ($vcItem->rate ?? 0), 2),
                        'currency'           => $vc->currency ?? 'INR',
                        'total'              => round(-1 * (float) ($vcItem->amount ?? 0), 2),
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
            fputcsv($out, array_map(fn (string $k) => $columnDefs[$k][0], $selectedKeys));

            foreach ($rows as $row) {
                fputcsv($out, array_map(fn (string $k) => $columnDefs[$k][1]($row), $selectedKeys));
            }

            fclose($out);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

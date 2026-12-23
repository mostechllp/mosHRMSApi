<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBill;
use App\Models\AccountsBillItem;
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
                'currency'           => $pm->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($pm->company_id),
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
                'currency'         => $po->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($po->company_id),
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
                'currency'           => $bill->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($bill->company_id),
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
                'currency'           => $vc->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($vc->company_id),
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
                'currency'           => $it->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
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
                    'currency'           => $vc->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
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
                        'currency'           => $vc->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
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

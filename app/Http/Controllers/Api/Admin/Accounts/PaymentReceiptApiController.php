<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\PaymentReceiptExport;
use App\Http\Controllers\Api\ApiController;
use App\Imports\PaymentReceiptImport;
use App\Models\AccountsCustomer;
use App\Models\PaymentReceipt;
use App\Models\PaymentReceiptInvoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class PaymentReceiptApiController extends ApiController
{
    /**
     * Display a listing of payment receipts with search and filters.
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);

        $perPage = max(1, (int) $request->input('per_page', 15));
        $receipts = $query->paginate($perPage);

        return $this->success($receipts);
    }

    /**
     * Fetch active customers specifically for Payment Received module.
     */
    public function customers(Request $request): JsonResponse
    {
        $user = auth('api')->user();

        $query = AccountsCustomer::query()->latest();

        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)->orWhereNull('company_id');
            });
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('display_name', 'like', "%{$search}%")
                    ->orWhere('company_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', strtolower($request->status));
        } else {
            $query->where(function ($q) {
                $q->where('status', 'active')->orWhereNull('status');
            });
        }

        if ($request->boolean('all', true)) {
            $customers = $query->select([
                'id',
                'display_name',
                'company_name',
                'email',
                'work_phone',
                'mobile',
                'base_currency',
                'opening_balance',
                'unused_credits',
                'status',
            ])->get();

            return $this->success($customers);
        }

        $perPage = max(1, (int) $request->input('per_page', 15));
        return $this->success($query->paginate($perPage));
    }

    /**
     * Dropdown / form options for Payment Received form.
     */
    public function formOptions(Request $request): JsonResponse
    {
        $user = auth('api')->user();

        // Active customers
        $customers = AccountsCustomer::query()
            ->where(function ($q) use ($user) {
                if ($user && $user->company_id) {
                    $q->where('company_id', $user->company_id)->orWhereNull('company_id');
                }
            })
            ->where(function ($q) {
                $q->where('status', 'active')->orWhereNull('status');
            })
            ->select('id', 'display_name', 'company_name', 'email', 'mobile', 'base_currency')
            ->get();

        // Auto-generate next payment number
        $lastReceipt = PaymentReceipt::where(function ($q) use ($user) {
            if ($user && $user->company_id) {
                $q->where('company_id', $user->company_id)->orWhereNull('company_id');
            }
        })->latest('id')->first();

        $nextNumber = '5140';
        if ($lastReceipt && is_numeric($lastReceipt->payment_number)) {
            $nextNumber = (string) ((int) $lastReceipt->payment_number + 1);
        }

        $paymentModes = [
            'Cash',
            'Cheque',
            'Credit Card',
            'Bank Transfer',
            'Bank Remittance',
            'UPI',
            'Net Banking',
        ];

        $depositAccounts = [
            'Petty cash',
            'Undeposited Funds',
            'Current Account',
            'Savings Account',
        ];

        return $this->success([
            'next_payment_number' => $nextNumber,
            'payment_modes'       => $paymentModes,
            'deposit_accounts'    => $depositAccounts,
            'customers'           => $customers,
            'currencies'          => ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR'],
        ]);
    }

    /**
     * Store a newly created payment receipt.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'customer_id'       => 'required_without:customerId|numeric',
            'customerId'        => 'nullable|numeric',
            'payment_number'    => 'required_without:paymentNumber|string|max:100',
            'paymentNumber'     => 'nullable|string|max:100',
            'payment_date'      => 'required_without:paymentDate|date',
            'paymentDate'       => 'nullable|date',
            'amount_received'   => 'required_without:amountReceived|numeric|min:0',
            'amountReceived'    => 'nullable|numeric|min:0',
            'currency'          => 'nullable|string|max:20',
            'bank_charges'      => 'nullable|numeric|min:0',
            'bankCharges'       => 'nullable|numeric|min:0',
            'payment_mode'      => 'nullable|string|max:100',
            'paymentMode'       => 'nullable|string|max:100',
            'deposit_to'        => 'nullable|string|max:150',
            'depositTo'         => 'nullable|string|max:150',
            'reference_number'  => 'nullable|string|max:150',
            'referenceNumber'   => 'nullable|string|max:150',
            'is_tds_deducted'   => 'nullable|boolean',
            'isTdsDeducted'     => 'nullable|boolean',
            'tds_amount'        => 'nullable|numeric|min:0',
            'tdsAmount'         => 'nullable|numeric|min:0',
            'invoices'          => 'nullable|array',
            'internal_notes'    => 'nullable|string',
            'internalNotes'     => 'nullable|string',
            'attachments'       => 'nullable|array',
        ]);

        $user = auth('api')->user();

        $customerId = $request->input('customerId') ?? $request->input('customer_id');
        $customer = AccountsCustomer::find($customerId);

        $paymentNumber = $request->input('paymentNumber') ?? $request->input('payment_number');
        $paymentDate = $request->input('paymentDate') ?? $request->input('payment_date');
        $amountReceived = (float) ($request->input('amountReceived') ?? $request->input('amount_received', 0));
        $currency = $request->input('currency', $customer?->base_currency ?? 'INR');

        $bankCharges = (float) ($request->input('bankCharges') ?? $request->input('bank_charges', 0));
        $paymentMode = $request->input('paymentMode') ?? $request->input('payment_mode', 'Cash');
        $depositTo = $request->input('depositTo') ?? $request->input('deposit_to', 'Petty cash');
        $refNumber = $request->input('referenceNumber') ?? $request->input('reference_number');

        $isTds = (bool) ($request->input('isTdsDeducted') ?? $request->input('is_tds_deducted', false));
        $tdsAmount = (float) ($request->input('tdsAmount') ?? $request->input('tds_amount', 0));

        $invoices = $request->input('invoices', []);
        $totalApplied = 0.00;

        foreach ($invoices as $inv) {
            $applied = (float) ($inv['appliedAmount'] ?? ($inv['applied_amount'] ?? ($inv['applied'] ?? 0)));
            $totalApplied += $applied;
        }

        $refundedAmount = (float) ($request->input('refundedAmount') ?? $request->input('refunded_amount', 0));
        $excessAmount = max(0.00, $amountReceived - ($totalApplied + $refundedAmount));

        DB::beginTransaction();
        try {
            $receipt = PaymentReceipt::create([
                'company_id'       => $user?->company_id,
                'customer_id'      => $customerId,
                'customer_name'    => $customer?->display_name ?? $request->input('customer_name'),
                'payment_number'   => $paymentNumber,
                'payment_date'     => $paymentDate,
                'amount_received'  => $amountReceived,
                'currency'         => $currency,
                'bank_charges'     => $bankCharges,
                'payment_mode'     => $paymentMode,
                'deposit_to'       => $depositTo,
                'reference_number' => $refNumber,
                'is_tds_deducted'  => $isTds,
                'tds_amount'       => $tdsAmount,
                'applied_amount'   => $totalApplied,
                'refunded_amount'  => $refundedAmount,
                'excess_amount'    => $excessAmount,
                'internal_notes'   => $request->input('internalNotes') ?? $request->input('internal_notes'),
                'attachments'      => $request->input('attachments', []),
                'status'           => 'received',
                'source'           => 'user',
                'created_by'       => $user?->id,
            ]);

            foreach ($invoices as $inv) {
                $invNumber = $inv['invoiceNumber'] ?? ($inv['invoice_number'] ?? ($inv['invoice_no'] ?? '-'));
                $invDate = $inv['invoiceDate'] ?? ($inv['invoice_date'] ?? null);
                $invAmount = (float) ($inv['invoiceAmount'] ?? ($inv['invoice_amount'] ?? 0));
                $amountDue = (float) ($inv['amountDue'] ?? ($inv['amount_due'] ?? 0));
                $applied = (float) ($inv['appliedAmount'] ?? ($inv['applied_amount'] ?? ($inv['applied'] ?? 0)));

                PaymentReceiptInvoice::create([
                    'payment_receipt_id' => $receipt->id,
                    'invoice_number'     => $invNumber,
                    'invoice_date'       => $invDate,
                    'invoice_amount'     => $invAmount,
                    'amount_due'         => $amountDue,
                    'applied_amount'     => $applied,
                ]);
            }

            // If there's excess amount, increase customer's unused credits
            if ($customer && $excessAmount > 0) {
                $customer->increment('unused_credits', $excessAmount);
            }

            DB::commit();

            return $this->success($receipt->load(['invoices', 'customer']), 'Payment receipt created successfully', 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->error('Failed to create payment receipt: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Display the specified payment receipt.
     */
    public function show($id): JsonResponse
    {
        $receipt = PaymentReceipt::with(['invoices', 'customer', 'creator', 'updater'])->find($id);
        if (!$receipt) {
            return $this->error('Payment receipt not found', 404);
        }

        return $this->success($receipt);
    }

    /**
     * Update the specified payment receipt.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $receipt = PaymentReceipt::find($id);
        if (!$receipt) {
            return $this->error('Payment receipt not found', 404);
        }

        $user = auth('api')->user();

        DB::beginTransaction();
        try {
            $customerId = $request->input('customerId') ?? $request->input('customer_id', $receipt->customer_id);
            $customer = $customerId ? AccountsCustomer::find($customerId) : null;

            $amountReceived = $request->has('amount_received') || $request->has('amountReceived')
                ? (float) ($request->input('amountReceived') ?? $request->input('amount_received'))
                : (float) $receipt->amount_received;

            $totalApplied = (float) $receipt->applied_amount;

            if ($request->has('invoices') && is_array($request->input('invoices'))) {
                $receipt->invoices()->delete();
                $totalApplied = 0.00;

                foreach ($request->input('invoices') as $inv) {
                    $invNumber = $inv['invoiceNumber'] ?? ($inv['invoice_number'] ?? '-');
                    $invDate = $inv['invoiceDate'] ?? ($inv['invoice_date'] ?? null);
                    $invAmount = (float) ($inv['invoiceAmount'] ?? ($inv['invoice_amount'] ?? 0));
                    $amountDue = (float) ($inv['amountDue'] ?? ($inv['amount_due'] ?? 0));
                    $applied = (float) ($inv['appliedAmount'] ?? ($inv['applied_amount'] ?? ($inv['applied'] ?? 0)));

                    $totalApplied += $applied;

                    PaymentReceiptInvoice::create([
                        'payment_receipt_id' => $receipt->id,
                        'invoice_number'     => $invNumber,
                        'invoice_date'       => $invDate,
                        'invoice_amount'     => $invAmount,
                        'amount_due'         => $amountDue,
                        'applied_amount'     => $applied,
                    ]);
                }
            }

            $refundedAmount = (float) ($request->input('refundedAmount') ?? $request->input('refunded_amount', $receipt->refunded_amount));
            $excessAmount = max(0.00, $amountReceived - ($totalApplied + $refundedAmount));

            $receipt->update([
                'customer_id'      => $customerId,
                'customer_name'    => $customer?->display_name ?? ($request->input('customer_name', $receipt->customer_name)),
                'payment_number'   => $request->input('paymentNumber') ?? $request->input('payment_number', $receipt->payment_number),
                'payment_date'     => $request->input('paymentDate') ?? $request->input('payment_date', $receipt->payment_date),
                'amount_received'  => $amountReceived,
                'currency'         => $request->input('currency', $receipt->currency),
                'bank_charges'     => (float) ($request->input('bankCharges') ?? $request->input('bank_charges', $receipt->bank_charges)),
                'payment_mode'     => $request->input('paymentMode') ?? $request->input('payment_mode', $receipt->payment_mode),
                'deposit_to'       => $request->input('depositTo') ?? $request->input('deposit_to', $receipt->deposit_to),
                'reference_number' => $request->input('referenceNumber') ?? $request->input('reference_number', $receipt->reference_number),
                'is_tds_deducted'  => $request->has('is_tds_deducted') || $request->has('isTdsDeducted')
                    ? (bool) ($request->input('isTdsDeducted') ?? $request->input('is_tds_deducted'))
                    : $receipt->is_tds_deducted,
                'tds_amount'       => (float) ($request->input('tdsAmount') ?? $request->input('tds_amount', $receipt->tds_amount)),
                'applied_amount'   => $totalApplied,
                'refunded_amount'  => $refundedAmount,
                'excess_amount'    => $excessAmount,
                'internal_notes'   => $request->input('internalNotes') ?? $request->input('internal_notes', $receipt->internal_notes),
                'attachments'      => $request->input('attachments', $receipt->attachments),
                'status'           => strtolower($request->input('status', $receipt->status)),
                'updated_by'       => $user?->id,
            ]);

            DB::commit();

            return $this->success($receipt->fresh(['invoices', 'customer']), 'Payment receipt updated successfully');
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->error('Failed to update payment receipt: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Remove the specified payment receipt (soft delete).
     */
    public function destroy($id): JsonResponse
    {
        $receipt = PaymentReceipt::find($id);
        if (!$receipt) {
            return $this->error('Payment receipt not found', 404);
        }

        $receipt->delete();
        return $this->success(null, 'Payment receipt deleted successfully');
    }

    /**
     * Unified Export (supports format=xlsx, csv, pdf).
     */
    public function export(Request $request)
    {
        $this->authenticateFromToken($request);

        $format = strtolower($request->input('format', 'xlsx'));
        if ($format === 'pdf') {
            return $this->exportPdf($request);
        }

        return $this->exportExcel($request);
    }

    /**
     * Export to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $this->authenticateFromToken($request);

        $receipts = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($receipts);
        $filename = 'payment_receipts_' . now()->format('YmdHis');

        $format = strtolower($request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new PaymentReceiptExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new PaymentReceiptExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export to PDF with dynamic column support.
     */
    public function exportPdf(Request $request)
    {
        $this->authenticateFromToken($request);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $receipts = $this->buildFilteredQuery($request)->get();
        $requestedColumns = $request->input('columns');

        if (!empty($requestedColumns) && is_array($requestedColumns)) {
            [$headings, $rows] = $this->prepareCustomPdfRows($receipts, $requestedColumns);
        } else {
            $export = new PaymentReceiptExport($this->prepareExportRows($receipts));
            $headings = $export->headings();
            $rows = $export->array();
        }

        $filename = 'payment_receipts_' . now()->format('YmdHis') . '.pdf';

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data'     => $rows,
            'headings' => $headings,
            'title'    => 'Payment Receipts Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    /**
     * Import Payment Receipts from Excel / CSV.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $createdBy = $user?->id;

        $importer = new PaymentReceiptImport($companyId, $createdBy);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count'  => $importer->getSkippedCount(),
                'errors'         => $importer->getErrors(),
            ], 'Payment receipts imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import payment receipts: ' . $e->getMessage(), 422);
        }
    }

    // ── Private Helpers ────────────────────────────────────────────────────────

    private function buildFilteredQuery(Request $request)
    {
        $query = PaymentReceipt::query()->latest()->with(['customer', 'invoices']);

        $user = auth('api')->user();
        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)->orWhereNull('company_id');
            });
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhere('deposit_to', 'like', "%{$search}%")
                    ->orWhere('payment_mode', 'like', "%{$search}%");
            });
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('payment_mode')) {
            $query->where('payment_mode', $request->payment_mode);
        }

        if ($request->filled('status')) {
            $query->where('status', strtolower($request->status));
        }

        return $query;
    }

    private function prepareExportRows($receipts): array
    {
        $rows = [];
        foreach ($receipts as $r) {
            $rows[] = [
                $r->payment_number,
                $r->payment_date ? $r->payment_date->format('Y-m-d') : '-',
                $r->customer?->display_name ?? ($r->customer_name ?? '-'),
                number_format((float) ($r->amount_received ?? 0), 2),
                $r->currency ?? 'INR',
                $r->payment_mode ?? 'Cash',
                $r->deposit_to ?? 'Petty cash',
                $r->reference_number ?? '',
                number_format((float) ($r->bank_charges ?? 0), 2),
                $r->is_tds_deducted ? 'Yes' : 'No',
                number_format((float) ($r->tds_amount ?? 0), 2),
                number_format((float) ($r->applied_amount ?? 0), 2),
                number_format((float) ($r->refunded_amount ?? 0), 2),
                number_format((float) ($r->excess_amount ?? 0), 2),
                ucfirst($r->status ?? 'received'),
                $r->internal_notes ?? '',
            ];
        }
        return $rows;
    }

    private function prepareCustomPdfRows($receipts, array $requestedColumns): array
    {
        $headings = [];
        $columnKeys = [];

        foreach ($requestedColumns as $col) {
            $colName = trim((string) $col);
            if ($colName === '') continue;
            $headings[] = $colName;
            $columnKeys[] = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $colName));
        }

        if (empty($headings)) {
            $export = new PaymentReceiptExport($this->prepareExportRows($receipts));
            return [$export->headings(), $export->array()];
        }

        $rows = [];
        foreach ($receipts as $r) {
            $sym = $this->getCurrencySymbol($r->currency ?? 'INR');
            $customerName = $r->customer?->display_name ?? ($r->customer_name ?? '-');

            $row = [];
            foreach ($columnKeys as $normKey) {
                $row[] = match ($normKey) {
                    'paymentnumber', 'payment', 'paymentno' => $r->payment_number,
                    'paymentdate', 'date' => $r->payment_date ? $r->payment_date->format('Y-m-d') : '-',
                    'customername', 'customer' => $customerName,
                    'amountreceived', 'amount' => $sym . number_format((float) ($r->amount_received ?? 0), 2),
                    'currency' => $r->currency ?? 'INR',
                    'paymentmode', 'mode' => $r->payment_mode ?? 'Cash',
                    'depositto', 'account' => $r->deposit_to ?? 'Petty cash',
                    'referencenumber', 'reference', 'referenceno' => $r->reference_number ?? '',
                    'bankcharges' => $sym . number_format((float) ($r->bank_charges ?? 0), 2),
                    'tdsdeducted' => $r->is_tds_deducted ? 'Yes' : 'No',
                    'tdsamount' => $sym . number_format((float) ($r->tds_amount ?? 0), 2),
                    'appliedtoinvoices', 'appliedamount', 'applied' => $sym . number_format((float) ($r->applied_amount ?? 0), 2),
                    'refunded', 'refundedamount' => $sym . number_format((float) ($r->refunded_amount ?? 0), 2),
                    'amountinexcess', 'excessamount', 'excess' => $sym . number_format((float) ($r->excess_amount ?? 0), 2),
                    'status' => ucfirst($r->status ?? 'received'),
                    'internalnotes', 'notes' => $r->internal_notes ?? '',
                    default => $r->{$normKey} ?? ($r->getAttribute($normKey) ?? '-')
                };
            }
            $rows[] = $row;
        }

        return [$headings, $rows];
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
            default => $code ? ($code . ' ') : '₹',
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
            } catch (\Throwable $e) {}
        }

        if (!auth('api')->check()) {
            abort(403, 'Forbidden - Access denied. Please provide a valid token.');
        }
    }
}

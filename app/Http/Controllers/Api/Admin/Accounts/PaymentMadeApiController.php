<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsPaymentMadeExport;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsPaymentMadeImport;
use App\Models\AccountsBill;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsPaymentMadeAttachment;
use App\Models\AccountsTransactionNumberSetting;
use App\Models\AccountsVendor;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class PaymentMadeApiController extends ApiController
{
    private const VALID_STATUSES = [
        'Draft',
        'Paid',
    ];

    private const VALID_TYPES = [
        'bill_payment',
        'vendor_advance',
    ];

    private const CURRENCIES = [
        'INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY',
    ];

    private const PAYMENT_MODES = [
        'Cash',
        'Cheque',
        'Credit Card',
        'Bank Transfer',
        'Bank Remittance',
        'UPI',
        'Net Banking',
    ];

    private const PAID_THROUGH_ACCOUNTS = [
        'Petty cash',
        'Undeposited Funds',
        'Current Account',
        'Savings Account',
        'Bank Account',
    ];

    private const DEPOSIT_TO_ACCOUNTS = [
        'Prepaid expenses',
        'Advance to Vendors',
        'Other Current Assets',
    ];

    private const TDS_TAXES = [
        ['name' => '194C - Individual / HUF (1%)', 'rate' => 1.00],
        ['name' => '194C - Others (2%)', 'rate' => 2.00],
        ['name' => '194H - Commission / Brokerage (5%)', 'rate' => 5.00],
        ['name' => '194I - Rent (10%)', 'rate' => 10.00],
        ['name' => '194J - Professional / Technical Fees (10%)', 'rate' => 10.00],
    ];

    /**
     * List payments made with search, status/type/vendor filters, sorting, pagination, and KPI summary.
     */
    public function index(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $summaryQuery = AccountsPaymentMade::query();
        $this->scopeCompany($summaryQuery, $user);

        if ($search = trim((string) $request->input('search', ''))) {
            $summaryQuery->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhere('payment_mode', 'like', "%{$search}%")
                    ->orWhere('paid_through', 'like', "%{$search}%");
            });
        }

        if ($vendorId = $request->input('vendor_id')) {
            $summaryQuery->where('vendor_id', $vendorId);
        }

        if ($paymentType = $request->input('payment_type')) {
            if (in_array($paymentType, self::VALID_TYPES, true)) {
                $summaryQuery->where('payment_type', $paymentType);
            }
        }

        $summaryRow = (clone $summaryQuery)->selectRaw(
            "COUNT(*) as total_payments,
             SUM(CASE WHEN status = 'Paid' THEN 1 ELSE 0 END) as paid_count,
             SUM(CASE WHEN status = 'Draft' THEN 1 ELSE 0 END) as draft_count,
             COALESCE(SUM(CASE WHEN status = 'Paid' THEN amount_paid ELSE 0 END), 0) as total_paid,
             COALESCE(SUM(amount_paid), 0) as total_amount"
        )->first();

        $query = $this->buildFilteredQuery($request);
        $perPage = max(1, (int) $request->input('per_page', 15));
        $paginated = $query->paginate($perPage);

        $payload = $paginated->toArray();
        $payload['summary'] = [
            'total_payments' => (int) ($summaryRow->total_payments ?? 0),
            'paid_count' => (int) ($summaryRow->paid_count ?? 0),
            'draft_count' => (int) ($summaryRow->draft_count ?? 0),
            'total_paid' => round((float) ($summaryRow->total_paid ?? 0), 2),
            'total_amount' => round((float) ($summaryRow->total_amount ?? 0), 2),
        ];

        return $this->success($payload);
    }

    /**
     * Unified Export for Payments Made (supports format=xlsx, csv, pdf).
     */
    public function export(Request $request)
    {
        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'pdf') {
            return $this->exportPdf($request);
        }

        return $this->exportExcel($request);
    }

    /**
     * Export Payments Made to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $payments = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($payments);
        $filename = 'accounts_payments_made_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsPaymentMadeExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsPaymentMadeExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Payments Made to PDF.
     */
    public function exportPdf(Request $request)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $payments = $this->buildFilteredQuery($request)->get();
        $export = new AccountsPaymentMadeExport($this->prepareExportRows($payments));

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data' => $export->array(),
            'headings' => $export->headings(),
            'title' => 'Payments Made Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download('accounts_payments_made_' . now()->format('YmdHis') . '.pdf');
    }

    /**
     * Download a sample import template for Payments Made (CSV or XLSX).
     */
    public function downloadTemplate(Request $request)
    {
        $sampleRows = [
            [
                'PAY-000001',
                'bill_payment',
                now()->format('Y-m-d'),
                'LocalFix',
                'vendor@localfix.com',
                'REF-1001',
                '3334.00',
                \App\Models\RegionalSetting::getDefaultCurrency(),
                'Cash',
                'Petty cash',
                '',
                '0.00',
                '0.00',
                '',
                '3334.00',
                '0.00',
                '0.00',
                'Draft',
                'Sample payment record',
            ],
        ];

        $format = strtolower((string) $request->input('format', 'csv'));
        if ($format === 'xlsx') {
            return Excel::download(new AccountsPaymentMadeExport($sampleRows), 'payments_made_import_template.xlsx', \Maatwebsite\Excel\Excel::XLSX);
        }

        return Excel::download(new AccountsPaymentMadeExport($sampleRows), 'payments_made_import_template.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    /**
     * Import Payments Made from Excel or CSV.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsPaymentMadeImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count' => $importer->getSkippedCount(),
                'errors' => $importer->getErrors(),
            ], 'Payments imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import payments: ' . $e->getMessage(), 422);
        }
    }

    /**
     * Dropdown options and auto-number preview for Record Payment form.
     */
    public function formOptions(): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $vendors = AccountsVendor::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status'))
            ->select('id', 'name', 'company_name', 'email', 'currency', 'payment_terms')
            ->orderBy('name')
            ->get();

        $numberSetting = AccountsTransactionNumberSetting::forModule($companyId, 'payment_made', 'PAY-');

        return $this->success([
            'vendors' => $vendors,
            'payment_modes' => self::PAYMENT_MODES,
            'paid_through_accounts' => self::PAID_THROUGH_ACCOUNTS,
            'deposit_to_accounts' => self::DEPOSIT_TO_ACCOUNTS,
            'tds_taxes' => self::TDS_TAXES,
            'currencies' => self::CURRENCIES,
            'statuses' => self::VALID_STATUSES,
            'payment_types' => self::VALID_TYPES,
            'number_settings' => $numberSetting,
            'next_payment_number' => $numberSetting->auto_generate ? $numberSetting->formatNextNumber() : '',
        ]);
    }

    /**
     * List unpaid/open bills for a vendor so the Bill Payment form can apply amounts.
     */
    public function vendorUnpaidBills($vendorId): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBill::query()
            ->where('vendor_id', $vendorId)
            ->where('balance_due', '>', 0)
            ->whereNotIn('status', ['Draft', 'Paid', 'Closed'])
            ->select([
                'id',
                'vendor_id',
                'bill_number',
                'order_number',
                'bill_date',
                'due_date',
                'total',
                'amount_paid',
                'balance_due',
                'currency',
                'status',
            ])
            ->orderBy('bill_date', 'asc')
            ->orderBy('id', 'asc');

        $this->scopeCompany($query, $user);

        $bills = $query->get();
        $totalBalanceDue = round((float) $bills->sum('balance_due'), 2);

        return $this->success([
            'bills' => $bills,
            'total_balance_due' => $totalBalanceDue,
        ]);
    }

    /**
     * Store a new payment made (defaults to Draft unless status=Paid is explicitly passed).
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $this->validatePaymentRequest($request, $companyId);
        $paymentType = $validated['payment_type'] ?? 'bill_payment';
        $status = $validated['status'] ?? 'Draft';

        $preparedBills = $paymentType === 'bill_payment'
            ? $this->prepareAppliedBills($validated['bills'] ?? [], $validated['payment_date'])
            : [];

        $amountPaid = round((float) $validated['amount_paid'], 2);
        $appliedAmount = round(array_sum(array_column($preparedBills, 'applied_amount')), 2);
        $refundedAmount = round((float) ($validated['refunded_amount'] ?? 0), 2);

        if ($appliedAmount + $refundedAmount > $amountPaid + 0.0001) {
            return $this->error('Applied and refunded amounts cannot exceed the total amount paid.', 422);
        }

        $excessAmount = round(max(0.0, $amountPaid - ($appliedAmount + $refundedAmount)), 2);

        try {
            $payment = DB::transaction(function () use (
                $request,
                $validated,
                $user,
                $companyId,
                $paymentType,
                $status,
                $preparedBills,
                $amountPaid,
                $appliedAmount,
                $refundedAmount,
                $excessAmount
            ) {
                $numberSetting = AccountsTransactionNumberSetting::forModule($companyId, 'payment_made', 'PAY-');
                $paymentNumber = $validated['payment_number'] ?? $numberSetting->formatNextNumber();

                $vendorData = $this->resolveVendor($validated, $companyId);
                $tds = $this->resolveTds($validated, $paymentType, $amountPaid);

                $payment = AccountsPaymentMade::create([
                    'company_id' => $companyId,
                    'vendor_id' => $vendorData['vendor_id'],
                    'vendor_name' => $vendorData['vendor_name'],
                    'vendor_email' => $vendorData['vendor_email'],
                    'payment_type' => $paymentType,
                    'payment_number' => $paymentNumber,
                    'payment_date' => $validated['payment_date'],
                    'reference_number' => $validated['reference_number'] ?? null,
                    'currency' => $validated['currency'] ?? ($vendorData['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId)),
                    'amount_paid' => $amountPaid,
                    'payment_mode' => $validated['payment_mode'] ?? 'Cash',
                    'paid_through' => $validated['paid_through'] ?? 'Petty cash',
                    'tds_tax_name' => $tds['tds_tax_name'],
                    'tds_rate' => $tds['tds_rate'],
                    'tds_amount' => $tds['tds_amount'],
                    'deposit_to' => $paymentType === 'vendor_advance'
                        ? ($validated['deposit_to'] ?? 'Prepaid expenses')
                        : null,
                    'applied_amount' => $appliedAmount,
                    'refunded_amount' => $refundedAmount,
                    'excess_amount' => $excessAmount,
                    'internal_notes' => $validated['internal_notes'] ?? null,
                    'status' => $status,
                    'source' => 'user',
                    'created_by' => $user?->id,
                    'updated_by' => $user?->id,
                ]);

                if (!empty($preparedBills)) {
                    $payment->bills()->createMany($preparedBills);
                }

                $this->storeAttachments($request, $payment, $user?->id);

                if ($status === 'Paid') {
                    $this->applyPaymentToBills($payment, $user?->id);
                }

                if ($numberSetting->auto_generate && $paymentNumber === $numberSetting->formatNextNumber()) {
                    $numberSetting->incrementNextNumber();
                }

                return $payment->load(['bills.bill', 'attachments', 'vendor', 'company']);
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($this->appendJournalPreview($payment), 'Payment created successfully', 201);
    }

    /**
     * Show a single payment made with applied bills, attachments, vendor, company, and journal preview.
     */
    public function show($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsPaymentMade::with([
            'bills.bill',
            'attachments',
            'vendor',
            'company',
            'creator:id,username,email',
            'updater:id,username,email',
        ]);
        $this->scopeCompany($query, $user);

        $payment = $query->find($id);
        if (!$payment) {
            return $this->error('Payment not found', 404);
        }

        return $this->success($this->appendJournalPreview($payment));
    }

    /**
     * Update an existing payment made, re-syncing linked bills if Paid.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsPaymentMade::with('bills');
        $this->scopeCompany($query, $user);

        $payment = $query->find($id);
        if (!$payment) {
            return $this->error('Payment not found', 404);
        }

        $this->normalizeRequestInputs($request);
        $companyId = $payment->company_id;
        $validated = $this->validatePaymentRequest($request, $companyId, $payment->id);

        if ($request->hasFile('attachments')) {
            $existingCount = $payment->attachments()->count();
            $incomingCount = count($request->file('attachments'));
            if ($existingCount + $incomingCount > 5) {
                return $this->error('A payment can have at most 5 attachments.', 422);
            }
        }

        $paymentType = $validated['payment_type'] ?? $payment->payment_type;
        $newStatus = $validated['status'] ?? $payment->status;
        $amountPaid = array_key_exists('amount_paid', $validated)
            ? round((float) $validated['amount_paid'], 2)
            : round((float) $payment->amount_paid, 2);

        $preparedBills = null;
        if ($paymentType === 'vendor_advance') {
            $preparedBills = [];
        } elseif (array_key_exists('bills', $validated)) {
            $preparedBills = $this->prepareAppliedBills(
                $validated['bills'] ?? [],
                $validated['payment_date'] ?? $payment->payment_date?->format('Y-m-d')
            );
        }

        $appliedAmount = $preparedBills !== null
            ? round(array_sum(array_column($preparedBills, 'applied_amount')), 2)
            : round((float) $payment->applied_amount, 2);
        $refundedAmount = array_key_exists('refunded_amount', $validated)
            ? round((float) $validated['refunded_amount'], 2)
            : round((float) $payment->refunded_amount, 2);

        if ($appliedAmount + $refundedAmount > $amountPaid + 0.0001) {
            return $this->error('Applied and refunded amounts cannot exceed the total amount paid.', 422);
        }

        $excessAmount = round(max(0.0, $amountPaid - ($appliedAmount + $refundedAmount)), 2);

        try {
            $updated = DB::transaction(function () use (
                $request,
                $validated,
                $payment,
                $user,
                $companyId,
                $paymentType,
                $newStatus,
                $preparedBills,
                $amountPaid,
                $appliedAmount,
                $refundedAmount,
                $excessAmount
            ) {
                if ($payment->status === 'Paid') {
                    $this->reversePaymentFromBills($payment, $user?->id);
                }

                $vendorData = $this->resolveVendor($validated, $companyId, $payment);
                $tds = $this->resolveTds($validated, $paymentType, $amountPaid, $payment);

                $payment->update([
                    'vendor_id' => $vendorData['vendor_id'],
                    'vendor_name' => $vendorData['vendor_name'],
                    'vendor_email' => $vendorData['vendor_email'],
                    'payment_type' => $paymentType,
                    'payment_number' => $validated['payment_number'] ?? $payment->payment_number,
                    'payment_date' => $validated['payment_date'] ?? $payment->payment_date,
                    'reference_number' => array_key_exists('reference_number', $validated)
                        ? $validated['reference_number']
                        : $payment->reference_number,
                    'currency' => $validated['currency'] ?? $payment->currency,
                    'amount_paid' => $amountPaid,
                    'payment_mode' => $validated['payment_mode'] ?? $payment->payment_mode,
                    'paid_through' => $validated['paid_through'] ?? $payment->paid_through,
                    'tds_tax_name' => $tds['tds_tax_name'],
                    'tds_rate' => $tds['tds_rate'],
                    'tds_amount' => $tds['tds_amount'],
                    'deposit_to' => $paymentType === 'vendor_advance'
                        ? ($validated['deposit_to'] ?? $payment->deposit_to ?? 'Prepaid expenses')
                        : null,
                    'applied_amount' => $appliedAmount,
                    'refunded_amount' => $refundedAmount,
                    'excess_amount' => $excessAmount,
                    'internal_notes' => array_key_exists('internal_notes', $validated)
                        ? $validated['internal_notes']
                        : $payment->internal_notes,
                    'status' => $newStatus,
                    'updated_by' => $user?->id,
                ]);

                if ($preparedBills !== null) {
                    $payment->bills()->delete();
                    if (!empty($preparedBills)) {
                        $payment->bills()->createMany($preparedBills);
                    }
                }

                $this->storeAttachments($request, $payment, $user?->id);

                $payment->load('bills');
                if ($newStatus === 'Paid') {
                    $this->applyPaymentToBills($payment, $user?->id);
                }

                return $payment->fresh(['bills.bill', 'attachments', 'vendor', 'company']);
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($this->appendJournalPreview($updated), 'Payment updated successfully');
    }

    /**
     * Mark a Draft payment as Paid and apply its amounts to linked bills.
     */
    public function markAsPaid($id): JsonResponse
    {
        return $this->transitionStatus((int) $id, 'Paid');
    }

    /**
     * Update only the payment status (Draft <-> Paid).
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(self::VALID_STATUSES)],
        ]);

        return $this->transitionStatus((int) $id, $validated['status']);
    }

    /**
     * Soft-delete a payment made (reversing linked bill balances if Paid).
     */
    public function destroy($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsPaymentMade::with('bills');
        $this->scopeCompany($query, $user);

        $payment = $query->find($id);
        if (!$payment) {
            return $this->error('Payment not found', 404);
        }

        DB::transaction(function () use ($payment, $user) {
            if ($payment->status === 'Paid') {
                $this->reversePaymentFromBills($payment, $user?->id);
            }
            $payment->delete();
        });

        return $this->success(null, 'Payment deleted successfully');
    }

    /**
     * Delete a single attachment from a payment made.
     */
    public function deleteAttachment($id, $attachmentId): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsPaymentMade::query();
        $this->scopeCompany($query, $user);

        $payment = $query->find($id);
        if (!$payment) {
            return $this->error('Payment not found', 404);
        }

        $attachment = AccountsPaymentMadeAttachment::where('payment_made_id', $payment->id)->find($attachmentId);
        if (!$attachment) {
            return $this->error('Attachment not found', 404);
        }

        if ($attachment->file_path && Storage::disk('public')->exists($attachment->file_path)) {
            Storage::disk('public')->delete($attachment->file_path);
        }

        $attachment->delete();
        return $this->success(null, 'Attachment deleted successfully');
    }

    /**
     * Get Payment Made Number Preferences.
     */
    public function getNumberSettings(): JsonResponse
    {
        $user = auth('api')->user();
        $setting = AccountsTransactionNumberSetting::forModule($user?->company_id, 'payment_made', 'PAY-');

        return $this->success([
            'auto_generate' => $setting->auto_generate,
            'prefix' => $setting->prefix,
            'next_number' => $setting->next_number,
            'restart_fiscal_year' => $setting->restart_fiscal_year,
            'preview' => $setting->auto_generate ? $setting->formatNextNumber() : '',
        ]);
    }

    /**
     * Update Payment Made Number Preferences.
     */
    public function updateNumberSettings(Request $request): JsonResponse
    {
        $map = [
            'autoGenerate' => 'auto_generate',
            'nextNumber' => 'next_number',
            'restartFiscalYear' => 'restart_fiscal_year',
        ];
        foreach ($map as $camel => $snake) {
            if ($request->has($camel) && !$request->has($snake)) {
                $request->merge([$snake => $request->input($camel)]);
            }
        }

        $validated = $request->validate([
            'auto_generate' => 'required|boolean',
            'prefix' => 'nullable|string|max:30',
            'next_number' => 'nullable|string|max:30',
            'restart_fiscal_year' => 'nullable|boolean',
        ]);

        $user = auth('api')->user();
        $setting = AccountsTransactionNumberSetting::forModule($user?->company_id, 'payment_made', 'PAY-');

        $setting->update([
            'auto_generate' => $validated['auto_generate'],
            'prefix' => $validated['prefix'] ?? $setting->prefix,
            'next_number' => $validated['next_number'] ?? $setting->next_number,
            'restart_fiscal_year' => $validated['restart_fiscal_year'] ?? false,
            'updated_by' => $user?->id,
        ]);

        return $this->success([
            'auto_generate' => $setting->auto_generate,
            'prefix' => $setting->prefix,
            'next_number' => $setting->next_number,
            'restart_fiscal_year' => $setting->restart_fiscal_year,
            'preview' => $setting->auto_generate ? $setting->formatNextNumber() : '',
        ], 'Payment number settings updated successfully');
    }

    /**
     * Download a single payment made voucher as PDF (or stream preview if ?preview=1).
     */
    public function downloadPdf(Request $request, $id)
    {
        $user = auth('api')->user();
        $query = AccountsPaymentMade::with(['bills', 'vendor', 'company']);
        $this->scopeCompany($query, $user);

        $payment = $query->find($id);
        if (!$payment) {
            return $this->error('Payment not found', 404);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $pdf = Pdf::loadView('pdf.payment_made', [
            'payment' => $payment,
        ])->setPaper('a4', 'portrait');

        $filename = 'Payment_Made_' . ($payment->payment_number ?: $payment->id) . '.pdf';

        if ($request->boolean('preview')) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    /* ── Private Helpers ────────────────────────────────────────────────────── */

    private function transitionStatus(int $id, string $targetStatus): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsPaymentMade::with('bills');
        $this->scopeCompany($query, $user);

        $payment = $query->find($id);
        if (!$payment) {
            return $this->error('Payment not found', 404);
        }

        if ($payment->status === $targetStatus) {
            return $this->success(
                $this->appendJournalPreview($payment->load(['bills.bill', 'attachments', 'vendor', 'company'])),
                "Payment is already {$targetStatus}."
            );
        }

        try {
            $updated = DB::transaction(function () use ($payment, $targetStatus, $user) {
                if ($targetStatus === 'Paid') {
                    $this->applyPaymentToBills($payment, $user?->id);
                } elseif ($payment->status === 'Paid' && $targetStatus === 'Draft') {
                    $this->reversePaymentFromBills($payment, $user?->id);
                }

                $payment->update([
                    'status' => $targetStatus,
                    'updated_by' => $user?->id,
                ]);

                return $payment->fresh(['bills.bill', 'attachments', 'vendor', 'company']);
            });
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($this->appendJournalPreview($updated), "Payment marked as {$targetStatus} successfully");
    }

    private function buildFilteredQuery(Request $request)
    {
        $user = auth('api')->user();
        $query = AccountsPaymentMade::with(['bills', 'attachments', 'vendor:id,name,company_name,email']);
        $this->scopeCompany($query, $user);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhere('payment_mode', 'like', "%{$search}%")
                    ->orWhere('paid_through', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            if (!in_array(strtolower((string) $status), ['all', 'any'], true)) {
                $query->where('status', $status);
            }
        }

        if ($paymentType = $request->input('payment_type')) {
            if (in_array($paymentType, self::VALID_TYPES, true)) {
                $query->where('payment_type', $paymentType);
            }
        }

        if ($vendorId = $request->input('vendor_id')) {
            $query->where('vendor_id', $vendorId);
        }

        match ($request->input('sort_by', 'date_desc')) {
            'date_asc' => $query->orderBy('payment_date', 'asc')->orderBy('id', 'asc'),
            'amount_desc' => $query->orderBy('amount_paid', 'desc'),
            'amount_asc' => $query->orderBy('amount_paid', 'asc'),
            'payment_number_asc' => $query->orderBy('payment_number', 'asc'),
            'payment_number_desc' => $query->orderBy('payment_number', 'desc'),
            default => $query->orderBy('payment_date', 'desc')->orderBy('id', 'desc'),
        };

        return $query;
    }

    private function prepareExportRows($payments): array
    {
        $rows = [];
        foreach ($payments as $p) {
            $rows[] = [
                $p->payment_number,
                $p->payment_type,
                $p->payment_date ? $p->payment_date->format('Y-m-d') : '',
                $p->vendor_name,
                $p->vendor_email ?? '',
                $p->reference_number ?? '',
                number_format((float) $p->amount_paid, 2, '.', ''),
                $p->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                $p->payment_mode ?? 'Cash',
                $p->paid_through ?? 'Petty cash',
                $p->tds_tax_name ?? '',
                number_format((float) $p->tds_rate, 2, '.', ''),
                number_format((float) $p->tds_amount, 2, '.', ''),
                $p->deposit_to ?? '',
                number_format((float) $p->applied_amount, 2, '.', ''),
                number_format((float) $p->refunded_amount, 2, '.', ''),
                number_format((float) $p->excess_amount, 2, '.', ''),
                $p->status ?? 'Draft',
                $p->internal_notes ?? '',
            ];
        }

        return $rows;
    }

    private function scopeCompany($query, $user): void
    {
        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)->orWhereNull('company_id');
            });
        }
    }

    private function normalizeRequestInputs(Request $request): void
    {
        $aliases = [
            'vendorId' => 'vendor_id',
            'vendorName' => 'vendor_name',
            'vendor' => 'vendor_name',
            'vendorEmail' => 'vendor_email',
            'paymentType' => 'payment_type',
            'paymentNumber' => 'payment_number',
            'paymentDate' => 'payment_date',
            'date' => 'payment_date',
            'referenceNumber' => 'reference_number',
            'amountPaid' => 'amount_paid',
            'paymentMode' => 'payment_mode',
            'paidThrough' => 'paid_through',
            'tdsTaxName' => 'tds_tax_name',
            'tdsTax' => 'tds_tax_name',
            'tdsRate' => 'tds_rate',
            'tdsAmount' => 'tds_amount',
            'depositTo' => 'deposit_to',
            'refundedAmount' => 'refunded_amount',
            'internalNotes' => 'internal_notes',
        ];

        $merged = [];
        foreach ($aliases as $camel => $snake) {
            if ($request->has($camel) && !$request->has($snake)) {
                $merged[$snake] = $request->input($camel);
            }
        }

        if ($request->has('bills') && is_array($request->input('bills'))) {
            $normalizedBills = [];
            foreach ($request->input('bills') as $bill) {
                if (is_array($bill)) {
                    $billAliases = [
                        'billId' => 'bill_id',
                        'billNumber' => 'bill_number',
                        'poNumber' => 'po_number',
                        'orderNumber' => 'po_number',
                        'billDate' => 'bill_date',
                        'billAmount' => 'bill_amount',
                        'amountDue' => 'amount_due',
                        'paymentMadeOn' => 'payment_made_on',
                        'appliedAmount' => 'applied_amount',
                        'payment' => 'applied_amount',
                    ];
                    foreach ($billAliases as $bCamel => $bSnake) {
                        if (isset($bill[$bCamel]) && !isset($bill[$bSnake])) {
                            $bill[$bSnake] = $bill[$bCamel];
                        }
                    }
                }
                $normalizedBills[] = $bill;
            }
            $merged['bills'] = $normalizedBills;
        }

        if (!empty($merged)) {
            $request->merge($merged);
        }
    }

    private function validatePaymentRequest(Request $request, ?int $companyId, ?int $ignoreId = null): array
    {
        $isUpdate = $ignoreId !== null;
        $reqRule = $isUpdate ? 'nullable' : 'required';

        $uniqueNumberRule = Rule::unique('accounts_payments_made', 'payment_number')
            ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at'));
        if ($ignoreId !== null) {
            $uniqueNumberRule->ignore($ignoreId);
        }

        return $request->validate([
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'vendor_name' => $isUpdate ? 'nullable|string|max:255' : 'required_without:vendor_id|string|max:255',
            'vendor_email' => 'nullable|email|max:255',
            'payment_type' => ['nullable', Rule::in(self::VALID_TYPES)],
            'payment_number' => ['nullable', 'string', 'max:100', $uniqueNumberRule],
            'payment_date' => "{$reqRule}|date",
            'reference_number' => 'nullable|string|max:150',
            'currency' => 'nullable|string|max:20',
            'amount_paid' => "{$reqRule}|numeric|min:0.01",
            'payment_mode' => 'nullable|string|max:100',
            'paid_through' => 'nullable|string|max:150',
            'tds_tax_name' => 'nullable|string|max:100',
            'tds_rate' => 'nullable|numeric|min:0|max:100',
            'tds_amount' => 'nullable|numeric|min:0',
            'deposit_to' => 'nullable|string|max:150',
            'refunded_amount' => 'nullable|numeric|min:0',
            'internal_notes' => 'nullable|string',
            'status' => ['nullable', Rule::in(self::VALID_STATUSES)],
            'bills' => 'nullable|array',
            'bills.*.bill_id' => 'nullable|exists:accounts_bills,id',
            'bills.*.bill_number' => 'nullable|string|max:100',
            'bills.*.po_number' => 'nullable|string|max:100',
            'bills.*.bill_date' => 'nullable|date',
            'bills.*.bill_amount' => 'nullable|numeric|min:0',
            'bills.*.amount_due' => 'nullable|numeric|min:0',
            'bills.*.payment_made_on' => 'nullable|date',
            'bills.*.applied_amount' => 'required_with:bills|numeric|min:0',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|max:10240',
        ]);
    }

    private function resolveVendor(array $validated, ?int $companyId, ?AccountsPaymentMade $existing = null): array
    {
        $vendorId = $validated['vendor_id'] ?? $existing?->vendor_id;
        $vendorName = $validated['vendor_name'] ?? $existing?->vendor_name ?? '';
        $vendorEmail = $validated['vendor_email'] ?? $existing?->vendor_email;
        $currency = $existing?->currency;

        if ($vendorId) {
            $vendor = AccountsVendor::find($vendorId);
            if ($vendor) {
                $vendorName = $vendor->name ?: ($vendor->company_name ?? $vendorName);
                $vendorEmail = $vendorEmail ?? $vendor->email;
                $currency = $vendor->currency ?? $currency;
            }
        } elseif ($vendorName !== '') {
            $vendor = AccountsVendor::query()
                ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where(fn ($q) => $q->where('name', $vendorName)->orWhere('company_name', $vendorName))
                ->first();

            if ($vendor) {
                $vendorId = $vendor->id;
                $vendorEmail = $vendorEmail ?? $vendor->email;
                $currency = $vendor->currency ?? $currency;
            }
        }

        return [
            'vendor_id' => $vendorId,
            'vendor_name' => $vendorName,
            'vendor_email' => $vendorEmail,
            'currency' => $currency,
        ];
    }

    private function resolveTds(
        array $validated,
        string $paymentType,
        float $amountPaid,
        ?AccountsPaymentMade $existing = null
    ): array {
        if ($paymentType !== 'vendor_advance') {
            return ['tds_tax_name' => null, 'tds_rate' => 0.0, 'tds_amount' => 0.0];
        }

        $taxName = array_key_exists('tds_tax_name', $validated) ? $validated['tds_tax_name'] : $existing?->tds_tax_name;
        $rate = array_key_exists('tds_rate', $validated) ? (float) $validated['tds_rate'] : (float) ($existing?->tds_rate ?? 0);
        $amount = array_key_exists('tds_amount', $validated)
            ? round((float) $validated['tds_amount'], 2)
            : ($rate > 0 ? round($amountPaid * ($rate / 100), 2) : round((float) ($existing?->tds_amount ?? 0), 2));

        return [
            'tds_tax_name' => $taxName,
            'tds_rate' => round($rate, 2),
            'tds_amount' => $amount,
        ];
    }

    private function prepareAppliedBills(array $billsInput, ?string $defaultPaymentDate): array
    {
        $prepared = [];
        foreach ($billsInput as $item) {
            $applied = round((float) ($item['applied_amount'] ?? 0), 2);
            if ($applied <= 0) {
                continue;
            }

            $bill = !empty($item['bill_id']) ? AccountsBill::find($item['bill_id']) : null;
            $prepared[] = [
                'bill_id' => $bill?->id ?? ($item['bill_id'] ?? null),
                'bill_number' => $bill?->bill_number ?? ($item['bill_number'] ?? '-'),
                'po_number' => $bill?->order_number ?? ($item['po_number'] ?? null),
                'bill_date' => $bill?->bill_date?->format('Y-m-d') ?? ($item['bill_date'] ?? null),
                'bill_amount' => round((float) ($bill?->total ?? ($item['bill_amount'] ?? 0)), 2),
                'amount_due' => round((float) ($bill?->balance_due ?? ($item['amount_due'] ?? 0)), 2),
                'payment_made_on' => $item['payment_made_on'] ?? $defaultPaymentDate,
                'applied_amount' => $applied,
            ];
        }

        return $prepared;
    }

    private function applyPaymentToBills(AccountsPaymentMade $payment, ?int $userId): void
    {
        if ($payment->payment_type !== 'bill_payment') {
            return;
        }

        foreach ($payment->bills as $item) {
            if (!$item->bill_id || (float) $item->applied_amount <= 0) {
                continue;
            }

            $bill = AccountsBill::lockForUpdate()->find($item->bill_id);
            if (!$bill) {
                continue;
            }

            $applied = round((float) $item->applied_amount, 2);
            $balanceDue = round((float) $bill->balance_due, 2);
            if ($applied > $balanceDue + 0.0001) {
                throw new \RuntimeException("Applied amount ({$applied}) exceeds balance due ({$balanceDue}) for bill {$bill->bill_number}.");
            }

            $newAmountPaid = round(((float) $bill->amount_paid) + $applied, 2);
            $newBalanceDue = round(max(0.0, ((float) $bill->total) - $newAmountPaid), 2);
            $newStatus = $newBalanceDue <= 0 ? 'Paid' : 'Partially Paid';

            $bill->update([
                'amount_paid' => $newAmountPaid,
                'balance_due' => $newBalanceDue,
                'status' => $newStatus,
                'updated_by' => $userId,
            ]);
        }
    }

    private function reversePaymentFromBills(AccountsPaymentMade $payment, ?int $userId): void
    {
        if ($payment->payment_type !== 'bill_payment') {
            return;
        }

        foreach ($payment->bills as $item) {
            if (!$item->bill_id || (float) $item->applied_amount <= 0) {
                continue;
            }

            $bill = AccountsBill::lockForUpdate()->find($item->bill_id);
            if (!$bill) {
                continue;
            }

            $applied = round((float) $item->applied_amount, 2);
            $newAmountPaid = round(max(0.0, ((float) $bill->amount_paid) - $applied), 2);
            $newBalanceDue = round(max(0.0, ((float) $bill->total) - $newAmountPaid), 2);

            $newStatus = $bill->status;
            if ($newAmountPaid <= 0) {
                $newStatus = 'Open';
            } elseif ($newBalanceDue > 0) {
                $newStatus = 'Partially Paid';
            }

            $bill->update([
                'amount_paid' => $newAmountPaid,
                'balance_due' => $newBalanceDue,
                'status' => $newStatus,
                'updated_by' => $userId,
            ]);
        }
    }

    private function storeAttachments(Request $request, AccountsPaymentMade $payment, ?int $userId): void
    {
        if (!$request->hasFile('attachments')) {
            return;
        }

        foreach ($request->file('attachments') as $file) {
            $path = $file->store("accounts/payments-made/{$payment->id}", 'public');
            $payment->attachments()->create([
                'file_name' => $file->getClientOriginalName(),
                'file_path' => $path,
                'mime_type' => $file->getClientMimeType(),
                'file_size' => $file->getSize(),
                'uploaded_by' => $userId,
            ]);
        }
    }

    private function appendJournalPreview(AccountsPaymentMade $payment): AccountsPaymentMade
    {
        $entries = [];

        if ($payment->status === 'Paid') {
            $amountPaid = round((float) $payment->amount_paid, 2);
            $paidThrough = $payment->paid_through ?: 'Petty cash';

            if ($payment->payment_type === 'vendor_advance') {
                $depositTo = $payment->deposit_to ?: 'Prepaid expenses';
                $tdsAmount = round((float) $payment->tds_amount, 2);
                $netCredit = round(max(0.0, $amountPaid - $tdsAmount), 2);

                $entries[] = ['account' => $depositTo, 'debit' => $amountPaid, 'credit' => 0.00];
                if ($netCredit > 0) {
                    $entries[] = ['account' => $paidThrough, 'debit' => 0.00, 'credit' => $netCredit];
                }
                if ($tdsAmount > 0) {
                    $entries[] = ['account' => 'TDS Payable', 'debit' => 0.00, 'credit' => $tdsAmount];
                }
            } else {
                $applied = round((float) $payment->applied_amount, 2);
                $excess = round((float) $payment->excess_amount, 2);

                if ($applied > 0) {
                    $entries[] = ['account' => 'Accounts Payable', 'debit' => $applied, 'credit' => 0.00];
                }
                if ($excess > 0) {
                    $entries[] = ['account' => 'Prepaid expenses', 'debit' => $excess, 'credit' => 0.00];
                }
                if ($amountPaid > 0) {
                    $entries[] = ['account' => $paidThrough, 'debit' => 0.00, 'credit' => $amountPaid];
                }
            }
        }

        $payment->setAttribute('journal_entries', $entries);
        return $payment;
    }
}

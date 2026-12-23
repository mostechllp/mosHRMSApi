<?php

namespace App\Imports;

use App\Models\AccountsCustomer;
use App\Models\PaymentReceipt;
use App\Models\PaymentReceiptInvoice;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class PaymentReceiptImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
{
    protected ?int $companyId;
    protected ?int $createdBy;
    protected int $importedCount = 0;
    protected int $skippedCount = 0;
    protected array $errors = [];

    public function __construct(?int $companyId = null, ?int $createdBy = null)
    {
        $this->companyId = $companyId;
        $this->createdBy = $createdBy;
    }

    public function collection(Collection $rows): void
    {
        foreach ($rows as $index => $row) {
            $rowArr = $row->toArray();

            $paymentNumber = $this->val($rowArr, ['payment_number', 'payment #', 'payment_no', 'payment no', 'payment']);
            if (empty($paymentNumber)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': Skipped because Payment # is missing.';
                continue;
            }

            $customerName = $this->val($rowArr, ['customer_name', 'customer name', 'customer']);
            $customerId = null;

            if (!empty($customerName)) {
                $customer = AccountsCustomer::where(function ($q) {
                    if ($this->companyId) {
                        $q->where('company_id', $this->companyId)->orWhereNull('company_id');
                    }
                })->where(function ($q) use ($customerName) {
                    $q->where('display_name', $customerName)
                        ->orWhere('company_name', $customerName);
                })->first();

                if ($customer) {
                    $customerId = $customer->id;
                    $customerName = $customer->display_name;
                }
            }

            $rawDate = $this->val($rowArr, ['payment_date', 'payment date', 'date']);
            $paymentDate = now()->format('Y-m-d');
            if (!empty($rawDate)) {
                try {
                    $paymentDate = Carbon::parse($rawDate)->format('Y-m-d');
                } catch (\Throwable $e) {}
            }

            $amountReceived = is_numeric($this->val($rowArr, ['amount_received', 'amount received', 'amount']))
                ? (float) $this->val($rowArr, ['amount_received', 'amount received', 'amount'])
                : 0.00;

            $currency = $this->val($rowArr, ['currency']) ?: \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null);
            $paymentMode = $this->val($rowArr, ['payment_mode', 'payment mode', 'mode']) ?: 'Cash';
            $depositTo = $this->val($rowArr, ['deposit_to', 'deposit to', 'account']) ?: 'Petty cash';
            $refNumber = $this->val($rowArr, ['reference_number', 'reference #', 'reference no', 'reference']);
            $bankCharges = is_numeric($this->val($rowArr, ['bank_charges', 'bank charges'])) ? (float) $this->val($rowArr, ['bank_charges', 'bank charges']) : 0.00;

            $isTds = in_array(strtolower($this->val($rowArr, ['tds_deducted', 'tds deducted', 'is_tds_deducted']) ?? ''), ['yes', '1', 'true']);
            $tdsAmount = is_numeric($this->val($rowArr, ['tds_amount', 'tds amount'])) ? (float) $this->val($rowArr, ['tds_amount', 'tds amount']) : 0.00;

            $appliedAmount = is_numeric($this->val($rowArr, ['applied_to_invoices', 'applied to invoices', 'applied_amount', 'applied'])) ? (float) $this->val($rowArr, ['applied_to_invoices', 'applied to invoices', 'applied_amount', 'applied']) : 0.00;
            $refundedAmount = is_numeric($this->val($rowArr, ['refunded', 'refunded_amount'])) ? (float) $this->val($rowArr, ['refunded', 'refunded_amount']) : 0.00;
            $excessAmount = max(0.00, $amountReceived - ($appliedAmount + $refundedAmount));

            $status = strtolower($this->val($rowArr, ['status']) ?: 'received');
            $internalNotes = $this->val($rowArr, ['internal_notes', 'internal notes', 'notes']);

            try {
                PaymentReceipt::updateOrCreate(
                    [
                        'company_id'     => $this->companyId,
                        'payment_number' => trim($paymentNumber),
                    ],
                    [
                        'customer_id'      => $customerId,
                        'customer_name'    => $customerName,
                        'payment_date'     => $paymentDate,
                        'amount_received'  => $amountReceived,
                        'currency'         => $currency,
                        'bank_charges'     => $bankCharges,
                        'payment_mode'     => $paymentMode,
                        'deposit_to'       => $depositTo,
                        'reference_number' => $refNumber,
                        'is_tds_deducted'  => $isTds,
                        'tds_amount'       => $tdsAmount,
                        'applied_amount'   => $appliedAmount,
                        'refunded_amount'  => $refundedAmount,
                        'excess_amount'    => $excessAmount,
                        'internal_notes'   => $internalNotes,
                        'status'           => $status,
                        'source'           => 'import',
                        'created_by'       => $this->createdBy,
                    ]
                );

                $this->importedCount++;
            } catch (\Throwable $e) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': ' . $e->getMessage();
            }
        }
    }

    protected function val(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
                return (string) $row[$key];
            }
            $cleanKey = strtolower(preg_replace('/[^a-zA-Z0-9]/', '_', $key));
            foreach ($row as $k => $v) {
                $normK = strtolower(preg_replace('/[^a-zA-Z0-9]/', '_', (string) $k));
                if ($normK === $cleanKey && $v !== null && $v !== '') {
                    return (string) $v;
                }
            }
        }
        return null;
    }

    public function getImportedCount(): int
    {
        return $this->importedCount;
    }

    public function getSkippedCount(): int
    {
        return $this->skippedCount;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}

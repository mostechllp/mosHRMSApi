<?php

namespace App\Imports;

use App\Models\AccountsPaymentMade;
use App\Models\AccountsTransactionNumberSetting;
use App\Models\AccountsVendor;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsPaymentMadeImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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

            $vendorName = $this->val($rowArr, ['vendor_name', 'vendor name', 'vendor']);
            if (empty($vendorName)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': Skipped because Vendor Name is missing.';
                continue;
            }

            $paymentNumber = $this->val($rowArr, ['payment_number', 'payment #', 'payment_no', 'payment no', 'payment']);
            if (empty($paymentNumber)) {
                $setting = AccountsTransactionNumberSetting::forModule($this->companyId, 'payment_made', 'PAY-');
                $paymentNumber = $setting->formatNextNumber();
                $setting->incrementNextNumber();
            } else {
                $paymentNumber = trim($paymentNumber);
            }

            $exists = AccountsPaymentMade::where('company_id', $this->companyId)
                ->where('payment_number', $paymentNumber)
                ->exists();

            if ($exists) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ": Skipped because Payment # '{$paymentNumber}' already exists.";
                continue;
            }

            $vendor = AccountsVendor::query()
                ->when($this->companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $this->companyId)->orWhereNull('company_id')))
                ->where(fn ($q) => $q->where('name', trim($vendorName))->orWhere('company_name', trim($vendorName)))
                ->first();

            $paymentDate = $this->parseDate($this->val($rowArr, ['payment_date', 'payment date', 'date'])) ?? Carbon::today()->toDateString();

            $rawType = strtolower(trim((string) $this->val($rowArr, ['payment_type', 'payment type', 'type'])));
            $paymentType = in_array($rawType, ['vendor_advance', 'vendor advance', 'advance'], true)
                ? 'vendor_advance'
                : 'bill_payment';

            $amountPaid = $this->num($this->val($rowArr, ['amount_paid', 'amount paid', 'amount']));
            $appliedAmount = $this->num($this->val($rowArr, ['applied_amount', 'applied amount', 'applied']));
            $refundedAmount = $this->num($this->val($rowArr, ['refunded_amount', 'refunded amount', 'refunded']));
            $excessAmount = round(max(0.0, $amountPaid - ($appliedAmount + $refundedAmount)), 2);

            $tdsTaxName = $this->val($rowArr, ['tds_tax', 'tds tax', 'tds_tax_name']);
            $tdsRate = $this->num($this->val($rowArr, ['tds_rate', 'tds rate']));
            $tdsAmount = $this->num($this->val($rowArr, ['tds_amount', 'tds amount']));

            $rawStatus = strtolower(trim((string) $this->val($rowArr, ['status'])));
            $status = $rawStatus === 'paid' ? 'Paid' : 'Draft';

            try {
                AccountsPaymentMade::create([
                    'company_id' => $this->companyId,
                    'vendor_id' => $vendor?->id,
                    'vendor_name' => $vendor ? ($vendor->name ?: ($vendor->company_name ?? trim($vendorName))) : trim($vendorName),
                    'vendor_email' => $this->val($rowArr, ['vendor_email', 'vendor email']) ?: $vendor?->email,
                    'payment_type' => $paymentType,
                    'payment_number' => $paymentNumber,
                    'payment_date' => $paymentDate,
                    'reference_number' => $this->val($rowArr, ['reference_number', 'reference #', 'reference']),
                    'currency' => $this->val($rowArr, ['currency']) ?: ($vendor?->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null)),
                    'amount_paid' => $amountPaid,
                    'payment_mode' => $this->val($rowArr, ['payment_mode', 'payment mode', 'mode']) ?: 'Cash',
                    'paid_through' => $this->val($rowArr, ['paid_through', 'paid through']) ?: 'Petty cash',
                    'tds_tax_name' => $tdsTaxName,
                    'tds_rate' => $tdsRate,
                    'tds_amount' => $tdsAmount,
                    'deposit_to' => $this->val($rowArr, ['deposit_to', 'deposit to']) ?: ($paymentType === 'vendor_advance' ? 'Prepaid expenses' : null),
                    'applied_amount' => $appliedAmount,
                    'refunded_amount' => $refundedAmount,
                    'excess_amount' => $excessAmount,
                    'internal_notes' => $this->val($rowArr, ['internal_notes', 'internal notes', 'notes']),
                    'status' => $status,
                    'source' => 'import',
                    'created_by' => $this->createdBy,
                    'updated_by' => $this->createdBy,
                ]);

                $this->importedCount++;
            } catch (\Throwable $e) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': ' . $e->getMessage();
            }
        }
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

    private function val(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && trim((string) $row[$key]) !== '') {
                return trim((string) $row[$key]);
            }
        }

        return null;
    }

    private function num(?string $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        $clean = preg_replace('/[^0-9.\-]/', '', $value);
        return is_numeric($clean) ? round((float) $clean, 2) : 0.0;
    }

    private function parseDate(?string $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }
}

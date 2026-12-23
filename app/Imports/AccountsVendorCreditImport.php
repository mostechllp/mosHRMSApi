<?php

namespace App\Imports;

use App\Models\AccountsTransactionNumberSetting;
use App\Models\AccountsVendor;
use App\Models\AccountsVendorCredit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsVendorCreditImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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

            $vendorName = $this->val($rowArr, ['vendor', 'vendor_name', 'vendor name']);
            if (empty($vendorName)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': Skipped because Vendor is missing.';
                continue;
            }

            $creditDate = $this->parseDate($this->val($rowArr, ['vendor_credit_date', 'date', 'credit_date'])) ?? Carbon::today()->toDateString();

            $creditNoteNumber = $this->val($rowArr, ['credit_note_number', 'credit note #', 'credit_note', 'credit_note_no', 'number']);
            if (empty($creditNoteNumber)) {
                $setting = AccountsTransactionNumberSetting::forModule($this->companyId, 'vendor_credit', 'VC-');
                $creditNoteNumber = $setting->formatNextNumber();
                $setting->incrementNextNumber();
            }

            $exists = AccountsVendorCredit::where('company_id', $this->companyId)
                ->where('credit_note_number', $creditNoteNumber)
                ->whereNull('deleted_at')
                ->exists();

            if ($exists) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ": Skipped because Credit note # '{$creditNoteNumber}' already exists.";
                continue;
            }

            $vendor = AccountsVendor::query()
                ->when($this->companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $this->companyId)->orWhereNull('company_id')))
                ->where(fn ($q) => $q->where('name', trim($vendorName))->orWhere('company_name', trim($vendorName)))
                ->first();

            $subtotal = $this->num($this->val($rowArr, ['subtotal']));
            $discountAmount = $this->num($this->val($rowArr, ['discount', 'discount_amount']));
            $taxType = $this->normalizeTaxType($this->val($rowArr, ['tax_type', 'tax type']));
            $taxName = $this->val($rowArr, ['tax_name', 'tax name']);
            $taxRate = $this->num($this->val($rowArr, ['tax_rate', 'tax rate']));
            $taxAmount = $this->num($this->val($rowArr, ['tax_amount', 'tax amount', 'tax']));
            $adjustment = $this->num($this->val($rowArr, ['adjustment']));
            $totalVal = $this->val($rowArr, ['total', 'amount']);

            if (is_numeric($totalVal)) {
                $total = round((float) $totalVal, 2);
                if ($subtotal <= 0) {
                    $subtotal = $total;
                }
            } else {
                $signedTax = $taxType === 'TDS' ? -$taxAmount : $taxAmount;
                $total = round($subtotal - $discountAmount + $signedTax + $adjustment, 2);
            }

            $status = $this->normalizeStatus($this->val($rowArr, ['status']));
            $creditsUsed = round($this->num($this->val($rowArr, ['credits_used', 'credits used'])), 2);
            $creditsRemaining = AccountsVendorCredit::computeCreditsRemaining($status, $total, $creditsUsed);

            DB::transaction(function () use (
                $rowArr,
                $vendor,
                $vendorName,
                $creditNoteNumber,
                $creditDate,
                $subtotal,
                $discountAmount,
                $taxType,
                $taxName,
                $taxRate,
                $taxAmount,
                $adjustment,
                $total,
                $creditsUsed,
                $creditsRemaining,
                $status
            ) {
                $vendorCredit = AccountsVendorCredit::create([
                    'company_id' => $this->companyId,
                    'vendor_id' => $vendor?->id,
                    'vendor_name' => $vendor?->name ?? trim($vendorName),
                    'vendor_email' => $this->val($rowArr, ['vendor_email', 'email']) ?: $vendor?->email,
                    'credit_note_number' => $creditNoteNumber,
                    'order_number' => $this->val($rowArr, ['order_number', 'order #', 'order_no']),
                    'subject' => $this->val($rowArr, ['subject']),
                    'vendor_credit_date' => $creditDate,
                    'accounts_payable' => $this->val($rowArr, ['accounts_payable', 'accounts payable']) ?: 'Accounts Payable',
                    'status' => $status,
                    'currency' => strtoupper($this->val($rowArr, ['currency']) ?: ($vendor?->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null))),
                    'subtotal' => $subtotal,
                    'discount' => $discountAmount,
                    'discount_type' => 'amount',
                    'discount_amount' => $discountAmount,
                    'tax_type' => $taxType,
                    'tax_name' => $taxName,
                    'tax_rate' => $taxRate,
                    'tax_amount' => $taxAmount,
                    'adjustment' => $adjustment,
                    'total' => $total,
                    'credits_used' => $creditsUsed,
                    'credits_remaining' => $creditsRemaining,
                    'source' => 'import',
                    'created_by' => $this->createdBy,
                    'updated_by' => $this->createdBy,
                ]);

                $vendorCredit->items()->create([
                    'name' => $this->val($rowArr, ['subject']) ?: "Imported Credit ({$creditNoteNumber})",
                    'account' => 'Other Expenses',
                    'qty' => 1,
                    'rate' => $subtotal,
                    'currency' => $vendorCredit->currency,
                    'amount' => $subtotal,
                    'sort_order' => 0,
                ]);

                $this->importedCount++;
            });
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
            $normalized = str_replace([' ', '#'], ['_', ''], strtolower($key));
            foreach ([$key, $normalized] as $candidate) {
                if (isset($row[$candidate]) && trim((string) $row[$candidate]) !== '') {
                    return trim((string) $row[$candidate]);
                }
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
        return is_numeric($clean) ? (float) $clean : 0.0;
    }

    private function parseDate(?string $value): ?string
    {
        if (!$value) {
            return null;
        }

        try {
            if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', trim($value))) {
                return Carbon::createFromFormat('d/m/Y', trim($value))->format('Y-m-d');
            }
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function normalizeTaxType(?string $value): ?string
    {
        if (!$value) {
            return null;
        }
        $upper = strtoupper(trim($value));
        return in_array($upper, ['TDS', 'TCS'], true) ? $upper : null;
    }

    private function normalizeStatus(?string $value): string
    {
        $clean = strtolower(trim((string) $value));
        return match ($clean) {
            'open' => AccountsVendorCredit::STATUS_OPEN,
            'closed' => AccountsVendorCredit::STATUS_CLOSED,
            default => AccountsVendorCredit::STATUS_DRAFT,
        };
    }
}

<?php

namespace App\Imports;

use App\Models\AccountsBill;
use App\Models\AccountsTransactionNumberSetting;
use App\Models\AccountsVendor;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsBillImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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

            $billDate = $this->parseDate($this->val($rowArr, ['bill_date', 'bill date', 'date'])) ?? Carbon::today()->toDateString();
            $dueDate = $this->parseDate($this->val($rowArr, ['due_date', 'due date']));

            $billNumber = $this->val($rowArr, ['bill_number', 'bill number', 'bill', 'bill #']);
            if (empty($billNumber)) {
                $setting = AccountsTransactionNumberSetting::forModule($this->companyId, 'bill', 'BILL-');
                $billNumber = $setting->formatNextNumber();
                $setting->incrementNextNumber();
            }

            $exists = AccountsBill::where('company_id', $this->companyId)
                ->where('bill_number', $billNumber)
                ->exists();

            if ($exists) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ": Skipped because Bill # '{$billNumber}' already exists.";
                continue;
            }

            $vendor = AccountsVendor::query()
                ->when($this->companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $this->companyId)->orWhereNull('company_id')))
                ->where(fn ($q) => $q->where('name', trim($vendorName))->orWhere('company_name', trim($vendorName)))
                ->first();

            $subtotal = $this->num($this->val($rowArr, ['subtotal']));
            $discount = $this->num($this->val($rowArr, ['discount']));
            $taxType = $this->normalizeTaxType($this->val($rowArr, ['tax_type', 'tax type']));
            $taxRate = $this->num($this->val($rowArr, ['tax_rate', 'tax rate']));
            $taxTotal = $this->num($this->val($rowArr, ['tax_total', 'tax total', 'tax']));
            $adjustment = $this->num($this->val($rowArr, ['adjustment']));
            $totalVal = $this->val($rowArr, ['total', 'amount']);

            if (is_numeric($totalVal)) {
                $total = (float) $totalVal;
            } else {
                $signedTax = $taxType === 'TDS' ? -$taxTotal : $taxTotal;
                $total = round($subtotal - $discount + $signedTax + $adjustment, 2);
            }

            $amountPaid = $this->num($this->val($rowArr, ['amount_paid', 'amount paid']));
            $balanceDue = round(max(0, $total - $amountPaid), 2);
            $status = $this->normalizeStatus($this->val($rowArr, ['status']));

            DB::transaction(function () use (
                $rowArr,
                $vendor,
                $vendorName,
                $billNumber,
                $billDate,
                $dueDate,
                $subtotal,
                $discount,
                $taxType,
                $taxRate,
                $taxTotal,
                $adjustment,
                $total,
                $amountPaid,
                $balanceDue,
                $status
            ) {
                $bill = AccountsBill::create([
                    'company_id' => $this->companyId,
                    'vendor_id' => $vendor?->id,
                    'vendor_name' => $vendor?->name ?? trim($vendorName),
                    'vendor_email' => $this->val($rowArr, ['vendor_email', 'vendor email', 'email']) ?: $vendor?->email,
                    'bill_number' => trim($billNumber),
                    'order_number' => $this->val($rowArr, ['order_number', 'order number', 'order #', 'order']),
                    'subject' => $this->val($rowArr, ['subject']),
                    'bill_date' => $billDate,
                    'due_date' => $dueDate,
                    'payment_terms' => $this->val($rowArr, ['payment_terms', 'payment terms']) ?: 'Due on Receipt',
                    'accounts_payable' => $this->val($rowArr, ['accounts_payable', 'accounts payable']) ?: 'Accounts Payable',
                    'status' => $status,
                    'currency' => $this->val($rowArr, ['currency']) ?: ($vendor?->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null)),
                    'subtotal' => $subtotal ?: $total,
                    'discount' => $discount,
                    'discount_type' => 'amount',
                    'discount_amount' => $discount,
                    'tax_type' => $taxType,
                    'tax_name' => $this->val($rowArr, ['tax_name', 'tax name']),
                    'tax_rate' => $taxRate,
                    'tax_total' => $taxTotal,
                    'adjustment' => $adjustment,
                    'total' => $total,
                    'amount_paid' => $amountPaid,
                    'balance_due' => $balanceDue,
                    'notes' => $this->val($rowArr, ['notes']),
                    'terms' => $this->val($rowArr, ['terms', 'terms_and_conditions', 'terms and conditions']),
                    'created_by' => $this->createdBy,
                    'updated_by' => $this->createdBy,
                ]);

                $itemName = $this->val($rowArr, ['item', 'item_name', 'item name']);
                if (!empty($itemName)) {
                    $qty = $this->num($this->val($rowArr, ['qty', 'quantity']), 1);
                    $rate = $this->num($this->val($rowArr, ['rate', 'price']), $total);
                    $itemDiscount = $this->num($this->val($rowArr, ['item_discount', 'disc']), 0);
                    $amount = round($qty * $rate * (1 - ($itemDiscount / 100)), 2);

                    $bill->items()->create([
                        'name' => trim($itemName),
                        'description' => $this->val($rowArr, ['description']),
                        'account' => $this->val($rowArr, ['account']),
                        'customer' => $this->val($rowArr, ['customer']),
                        'qty' => $qty,
                        'rate' => $rate,
                        'discount' => $itemDiscount,
                        'currency' => $bill->currency,
                        'tax' => 0,
                        'tax_amount' => 0,
                        'amount' => $amount,
                        'sort_order' => 0,
                    ]);
                }
            });

            $this->importedCount++;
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

    private function num(?string $value, float $default = 0.0): float
    {
        return is_numeric($value) ? (float) $value : $default;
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

    private function normalizeStatus(?string $status): string
    {
        $allowed = ['Draft', 'Open', 'Partially Paid', 'Paid', 'Overdue', 'Closed'];
        foreach ($allowed as $option) {
            if (strcasecmp((string) $status, $option) === 0) {
                return $option;
            }
        }
        return 'Draft';
    }

    private function normalizeTaxType(?string $taxType): ?string
    {
        if (strcasecmp((string) $taxType, 'TDS') === 0) {
            return 'TDS';
        }
        if (strcasecmp((string) $taxType, 'TCS') === 0) {
            return 'TCS';
        }
        return null;
    }
}

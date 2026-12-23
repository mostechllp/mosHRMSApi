<?php

namespace App\Imports;

use App\Models\AccountsCustomer;
use App\Models\AccountsItem;
use App\Models\AccountsQuote;
use App\Models\AccountsQuoteItem;
use App\Models\AccountsQuoteNumberPreference;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsQuoteImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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
            $rowNum = $index + 2;

            $customerName = $this->val($rowArr, ['customer', 'customer_name', 'customer name', 'display_name', 'display name']);
            $trimmedCustomer = $customerName !== null ? trim($customerName) : '';

            $customer = null;
            if ($trimmedCustomer !== '') {
                $lowerCustomer = mb_strtolower($trimmedCustomer);
                $customer = AccountsCustomer::where(function ($q) {
                        if ($this->companyId) {
                            $q->where('company_id', $this->companyId)->orWhereNull('company_id');
                        }
                    })
                    ->where(function ($q) use ($lowerCustomer) {
                        $q->whereRaw('LOWER(TRIM(display_name)) = ?', [$lowerCustomer])
                            ->orWhereRaw('LOWER(TRIM(company_name)) = ?', [$lowerCustomer]);
                    })
                    ->first();
            }

            $customerId = $customer?->id;
            $resolvedCustomerName = $customer?->display_name
                ?? ($trimmedCustomer !== '' ? $trimmedCustomer : 'Walk-in Customer');

            $quoteDateRaw = $this->val($rowArr, ['quote_date', 'quote date', 'date']);
            $expiryDateRaw = $this->val($rowArr, ['expiry_date', 'expiry date', 'expiry']);
            $quoteDate = $this->parseDate($quoteDateRaw) ?? now()->format('Y-m-d');
            $expiryDate = $this->parseDate($expiryDateRaw) ?? Carbon::parse($quoteDate)->addDays(30)->format('Y-m-d');

            $currency = strtoupper(trim($this->val($rowArr, ['currency']) ?: ($customer?->base_currency ?? \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null))));
            $status = strtolower(trim($this->val($rowArr, ['status']) ?: AccountsQuote::STATUS_DRAFT));
            if (!in_array($status, AccountsQuote::STATUSES, true)) {
                $status = AccountsQuote::STATUS_DRAFT;
            }

            $itemName = $this->val($rowArr, ['item', 'item_name', 'item name']) ?: 'Imported Item';
            $qty = ($v = $this->parseNumeric($this->val($rowArr, ['qty', 'quantity']))) !== null ? max(0.01, $v) : 1.00;
            $rate = $this->parseNumeric($this->val($rowArr, ['rate', 'unit_price', 'price'])) ?? 0.00;

            $lineAmount = round($qty * $rate, 2);
            $discountAmount = ($v = $this->parseNumeric($this->val($rowArr, ['discount', 'discount_amount']))) !== null ? max(0, $v) : 0.00;
            $adjustment = $this->parseNumeric($this->val($rowArr, ['adjustment'])) ?? 0.00;

            // Fall back to subtotal or total when rate is omitted (e.g. re-importing exported quotes)
            $providedSubtotal = $this->parseNumeric($this->val($rowArr, ['subtotal']));
            $providedTotal = $this->parseNumeric($this->val($rowArr, ['total', 'amount']));
            if ($rate == 0.00) {
                $fallbackAmount = ($providedSubtotal !== null && $providedSubtotal > 0) ? $providedSubtotal : $providedTotal;
                if ($fallbackAmount !== null && $fallbackAmount > 0) {
                    $lineAmount = round($fallbackAmount, 2);
                    $rate = $qty > 0 ? round($lineAmount / $qty, 2) : $lineAmount;
                }
            }

            $explicitGstPercent = $this->parseNumeric($this->val($rowArr, ['gst_percent', 'gst %']));
            if ($explicitGstPercent !== null) {
                $gstPercent = max(0, min(100, $explicitGstPercent));
                $lineGst = round($lineAmount * ($gstPercent / 100), 2);
            } elseif ($providedSubtotal !== null) {
                $lineGst = max(0, $this->parseNumeric($this->val($rowArr, ['gst', 'gst_total', 'gst_amount', 'tax'])) ?? 0.00);
                $gstPercent = $lineAmount > 0 ? min(100, round(($lineGst / $lineAmount) * 100, 2)) : 0.00;
            } else {
                $gstPercent = max(0, min(100, $this->parseNumeric($this->val($rowArr, ['gst', 'tax'])) ?? 0.00));
                $lineGst = round($lineAmount * ($gstPercent / 100), 2);
            }

            $total = round($lineAmount - $discountAmount + $lineGst + $adjustment, 2);
            $quoteNumberInput = $this->val($rowArr, ['quote_number', 'quote #', 'quote_no', 'quote', 'number']);

            $catalogItem = AccountsItem::where(function ($q) {
                if ($this->companyId) {
                    $q->where('company_id', $this->companyId)->orWhereNull('company_id');
                }
            })->where('name', trim($itemName))->first();

            try {
                DB::transaction(function () use (
                    $quoteNumberInput,
                    $customerId,
                    $resolvedCustomerName,
                    $quoteDate,
                    $expiryDate,
                    $currency,
                    $lineAmount,
                    $discountAmount,
                    $lineGst,
                    $adjustment,
                    $total,
                    $status,
                    $rowArr,
                    $catalogItem,
                    $itemName,
                    $qty,
                    $rate,
                    $gstPercent
                ) {
                    $quoteNumber = $quoteNumberInput
                        ? trim($quoteNumberInput)
                        : AccountsQuoteNumberPreference::generateAndIncrement($this->companyId, Carbon::parse($quoteDate));

                    $quote = AccountsQuote::updateOrCreate(
                        [
                            'company_id'   => $this->companyId,
                            'quote_number' => $quoteNumber,
                        ],
                        [
                            'customer_id'          => $customerId,
                            'customer_name'        => $resolvedCustomerName,
                            'reference_number'     => $this->val($rowArr, ['reference_number', 'reference #', 'reference']),
                            'quote_date'           => $quoteDate,
                            'expiry_date'          => $expiryDate,
                            'currency'             => $currency,
                            'subtotal'             => $lineAmount,
                            'discount_type'        => 'fixed',
                            'discount_value'       => $discountAmount,
                            'discount_amount'      => $discountAmount,
                            'gst_total'            => $lineGst,
                            'adjustment'           => $adjustment,
                            'total'                => $total,
                            'status'               => $status,
                            'customer_notes'       => $this->val($rowArr, ['customer_notes', 'customer notes', 'notes']) ?: 'Looking forward to your business.',
                            'terms_and_conditions' => $this->val($rowArr, ['terms_and_conditions', 'terms & conditions', 'terms']),
                            'source'               => 'import',
                            'created_by'           => $this->createdBy,
                            'updated_by'           => $this->createdBy,
                        ]
                    );

                    $quote->items()->delete();
                    AccountsQuoteItem::create([
                        'quote_id'    => $quote->id,
                        'item_id'     => $catalogItem?->id,
                        'item_name'   => trim($itemName),
                        'description' => $this->val($rowArr, ['description', 'item_description']),
                        'quantity'    => $qty,
                        'rate'        => $rate,
                        'currency'    => $currency,
                        'gst_percent' => $gstPercent,
                        'gst_amount'  => $lineGst,
                        'amount'      => $lineAmount,
                        'sort_order'  => 0,
                    ]);
                });

                $this->importedCount++;
            } catch (\Throwable $e) {
                $this->skippedCount++;
                $this->errors[] = "Row {$rowNum}: " . $e->getMessage();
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

    private function parseNumeric(?string $value): ?float
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $cleaned = str_replace([',', ' '], '', trim($value));
        return is_numeric($cleaned) ? (float) $cleaned : null;
    }

    private function parseDate(?string $value): ?string
    {
        if (empty($value)) {
            return null;
        }
        $trimmed = trim($value);
        try {
            if (is_numeric($trimmed)) {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $trimmed)->format('Y-m-d');
            }
            if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $trimmed)) {
                return Carbon::createFromFormat('d/m/Y', $trimmed)->format('Y-m-d');
            }
            return Carbon::parse($trimmed)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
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
}

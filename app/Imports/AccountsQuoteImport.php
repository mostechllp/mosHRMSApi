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
            if (empty($customerName)) {
                $this->skippedCount++;
                $this->errors[] = "Row {$rowNum}: Skipped because Customer is missing.";
                continue;
            }

            $customer = AccountsCustomer::where(function ($q) {
                    if ($this->companyId) {
                        $q->where('company_id', $this->companyId)->orWhereNull('company_id');
                    }
                })
                ->where(function ($q) use ($customerName) {
                    $q->where('display_name', trim($customerName))
                        ->orWhere('company_name', trim($customerName));
                })
                ->first();

            if (!$customer) {
                $this->skippedCount++;
                $this->errors[] = "Row {$rowNum}: Customer '{$customerName}' not found.";
                continue;
            }

            $quoteDateRaw = $this->val($rowArr, ['quote_date', 'quote date', 'date']);
            $expiryDateRaw = $this->val($rowArr, ['expiry_date', 'expiry date', 'expiry']);
            $quoteDate = $this->parseDate($quoteDateRaw) ?? now()->format('Y-m-d');
            $expiryDate = $this->parseDate($expiryDateRaw) ?? Carbon::parse($quoteDate)->addDays(30)->format('Y-m-d');

            $currency = strtoupper($this->val($rowArr, ['currency']) ?: ($customer->base_currency ?? 'INR'));
            $status = strtolower($this->val($rowArr, ['status']) ?: AccountsQuote::STATUS_DRAFT);
            if (!in_array($status, AccountsQuote::STATUSES, true)) {
                $status = AccountsQuote::STATUS_DRAFT;
            }

            $itemName = $this->val($rowArr, ['item', 'item_name', 'item name']) ?: 'Imported Item';
            $qty = is_numeric($v = $this->val($rowArr, ['qty', 'quantity'])) ? max(0.01, (float) $v) : 1.00;
            $rate = is_numeric($v = $this->val($rowArr, ['rate', 'unit_price', 'price'])) ? (float) $v : 0.00;
            $gstPercent = is_numeric($v = $this->val($rowArr, ['gst_percent', 'gst %', 'gst', 'tax'])) ? (float) $v : 0.00;

            $lineAmount = round($qty * $rate, 2);
            $lineGst = round($lineAmount * ($gstPercent / 100), 2);

            $discountAmount = is_numeric($v = $this->val($rowArr, ['discount', 'discount_amount'])) ? max(0, (float) $v) : 0.00;
            $adjustment = is_numeric($v = $this->val($rowArr, ['adjustment'])) ? (float) $v : 0.00;

            // If a total was provided without rate, fall back to total as line amount
            $providedTotal = $this->val($rowArr, ['total', 'amount']);
            if ($rate == 0.00 && is_numeric($providedTotal) && (float) $providedTotal > 0) {
                $lineAmount = round((float) $providedTotal, 2);
                $rate = $qty > 0 ? round($lineAmount / $qty, 2) : $lineAmount;
            }

            $total = round($lineAmount - $discountAmount + $lineGst + $adjustment, 2);
            $quoteNumberInput = $this->val($rowArr, ['quote_number', 'quote #', 'quote_no', 'number']);

            $catalogItem = AccountsItem::where(function ($q) {
                if ($this->companyId) {
                    $q->where('company_id', $this->companyId)->orWhereNull('company_id');
                }
            })->where('name', trim($itemName))->first();

            try {
                DB::transaction(function () use (
                    $quoteNumberInput,
                    $customer,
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
                            'customer_id'          => $customer->id,
                            'customer_name'        => $customer->display_name,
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

    private function parseDate(?string $value): ?string
    {
        if (empty($value)) {
            return null;
        }
        try {
            return Carbon::parse($value)->format('Y-m-d');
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

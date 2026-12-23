<?php

namespace App\Imports;

use App\Models\AccountsCustomer;
use App\Models\AccountsRecurringInvoice;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsRecurringInvoiceImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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

            $profileName = $this->val($rowArr, ['profile_name', 'profile name', 'name']);
            $customerName = $this->val($rowArr, ['customer', 'customer_name', 'customer name']);

            if (empty($profileName) || empty($customerName)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': Skipped because Profile Name or Customer is missing.';
                continue;
            }

            $customer = AccountsCustomer::query()
                ->when($this->companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $this->companyId)->orWhereNull('company_id')))
                ->where('display_name', trim($customerName))
                ->first();

            $startDate = $this->parseDate($this->val($rowArr, ['start_date', 'start date'])) ?? Carbon::today()->toDateString();
            $endDate = $this->parseDate($this->val($rowArr, ['end_date', 'end date']));
            $neverExpiresRaw = strtolower((string) $this->val($rowArr, ['never_expires', 'never expires']));
            $neverExpires = empty($endDate) && !in_array($neverExpiresRaw, ['false', '0', 'no'], true);

            $repeatEvery = $this->normalizeRepeat($this->val($rowArr, ['repeat_every', 'repeat every', 'frequency']));
            $status = $this->normalizeStatus($this->val($rowArr, ['status']));

            $subtotal = $this->num($this->val($rowArr, ['subtotal']));
            $discount = $this->num($this->val($rowArr, ['discount']));
            $taxTotal = $this->num($this->val($rowArr, ['tax_total', 'tax total', 'tax']));
            $adjustment = $this->num($this->val($rowArr, ['adjustment']));
            $totalVal = $this->val($rowArr, ['total', 'amount']);
            $total = is_numeric($totalVal) ? (float) $totalVal : round($subtotal + $taxTotal - $discount + $adjustment, 2);

            DB::transaction(function () use ($rowArr, $customer, $customerName, $profileName, $repeatEvery, $startDate, $endDate, $neverExpires, $status, $subtotal, $discount, $taxTotal, $adjustment, $total) {
                $profile = AccountsRecurringInvoice::create([
                    'company_id' => $this->companyId,
                    'customer_id' => $customer?->id,
                    'customer_name' => $customer?->display_name ?? trim($customerName),
                    'customer_email' => $this->val($rowArr, ['customer_email', 'customer email', 'email']) ?: $customer?->email,
                    'profile_name' => trim($profileName),
                    'order_number' => $this->val($rowArr, ['order_number', 'order number', 'order #']),
                    'subject' => $this->val($rowArr, ['subject']),
                    'repeat_every' => $repeatEvery,
                    'start_date' => $startDate,
                    'end_date' => $neverExpires ? null : $endDate,
                    'never_expires' => $neverExpires,
                    'next_invoice_date' => $this->parseDate($this->val($rowArr, ['next_invoice_date', 'next invoice date'])) ?? $startDate,
                    'payment_terms' => $this->val($rowArr, ['payment_terms', 'payment terms']) ?: 'Due on Receipt',
                    'accounts_receivable' => 'Accounts Receivable',
                    'salesperson' => $this->val($rowArr, ['salesperson']),
                    'status' => $status,
                    'currency' => $this->val($rowArr, ['currency']) ?: \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null),
                    'subtotal' => $subtotal ?: $total,
                    'discount' => $discount,
                    'discount_type' => 'amount',
                    'discount_amount' => $discount,
                    'tax_total' => $taxTotal,
                    'adjustment' => $adjustment,
                    'total' => $total,
                    'notes' => $this->val($rowArr, ['notes', 'customer_notes']),
                    'terms' => $this->val($rowArr, ['terms', 'terms_and_conditions']),
                    'created_by' => $this->createdBy,
                    'updated_by' => $this->createdBy,
                ]);

                $itemName = $this->val($rowArr, ['item', 'item_name', 'item name']);
                if (!empty($itemName)) {
                    $qty = $this->num($this->val($rowArr, ['qty', 'quantity']), 1);
                    $rate = $this->num($this->val($rowArr, ['rate', 'price']), $total);
                    $profile->items()->create([
                        'name' => trim($itemName),
                        'description' => $this->val($rowArr, ['description']),
                        'qty' => $qty,
                        'rate' => $rate,
                        'currency' => $profile->currency,
                        'tax' => 0,
                        'tax_amount' => $taxTotal,
                        'amount' => round($qty * $rate, 2),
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

    private function normalizeRepeat(?string $value): string
    {
        foreach (['Week', 'Month', 'Year'] as $option) {
            if (strcasecmp((string) $value, $option) === 0) {
                return $option;
            }
        }
        return 'Month';
    }

    private function normalizeStatus(?string $status): string
    {
        foreach (['Active', 'Stopped', 'Expired', 'Draft'] as $option) {
            if (strcasecmp((string) $status, $option) === 0) {
                return $option;
            }
        }
        return 'Active';
    }
}

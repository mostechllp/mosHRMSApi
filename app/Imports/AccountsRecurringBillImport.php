<?php

namespace App\Imports;

use App\Models\AccountsRecurringBill;
use App\Models\AccountsVendor;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsRecurringBillImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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

            $profileName = $this->val($rowArr, ['profile_name', 'profile name', 'profile']);
            $vendorName = $this->val($rowArr, ['vendor', 'vendor_name', 'vendor name']);

            if (empty($profileName) || empty($vendorName)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': Skipped because Profile Name or Vendor is missing.';
                continue;
            }

            $vendor = AccountsVendor::query()
                ->when($this->companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $this->companyId)->orWhereNull('company_id')))
                ->where(fn ($q) => $q->where('name', trim($vendorName))->orWhere('company_name', trim($vendorName)))
                ->first();

            $repeatEvery = $this->normalizeRepeat($this->val($rowArr, ['repeat_every', 'repeat every', 'recurring_period', 'recurring period']));
            $startDate = $this->parseDate($this->val($rowArr, ['start_on', 'start on', 'start_date', 'start date'])) ?? Carbon::today()->toDateString();
            $endDate = $this->parseDate($this->val($rowArr, ['ends_on', 'ends on', 'end_date', 'end date']));
            $neverExpiresRaw = $this->val($rowArr, ['never_expires', 'never expires']);
            $neverExpires = $neverExpiresRaw !== null
                ? in_array(strtolower($neverExpiresRaw), ['1', 'true', 'yes'], true)
                : empty($endDate);

            $nextBillDate = $this->parseDate($this->val($rowArr, ['next_bill_date', 'next bill date']))
                ?? $this->computeNextDate($startDate, $repeatEvery);

            $subtotal = $this->num($this->val($rowArr, ['subtotal']));
            $totalVal = $this->val($rowArr, ['total', 'amount']);
            $total = is_numeric($totalVal) ? (float) $totalVal : $subtotal;
            $status = $this->normalizeStatus($this->val($rowArr, ['status']));

            DB::transaction(function () use (
                $rowArr,
                $vendor,
                $vendorName,
                $profileName,
                $repeatEvery,
                $startDate,
                $endDate,
                $neverExpires,
                $nextBillDate,
                $subtotal,
                $total,
                $status
            ) {
                $profile = AccountsRecurringBill::create([
                    'company_id' => $this->companyId,
                    'vendor_id' => $vendor?->id,
                    'vendor_name' => $vendor?->name ?? trim($vendorName),
                    'vendor_email' => $this->val($rowArr, ['vendor_email', 'vendor email', 'email']) ?: $vendor?->email,
                    'profile_name' => trim($profileName),
                    'repeat_every' => $repeatEvery,
                    'start_date' => $startDate,
                    'end_date' => $neverExpires ? null : $endDate,
                    'never_expires' => $neverExpires,
                    'next_bill_date' => $nextBillDate,
                    'accounts_payable' => $this->val($rowArr, ['accounts_payable', 'accounts payable']) ?: 'Accounts Payable',
                    'payment_terms' => $this->val($rowArr, ['payment_terms', 'payment terms']) ?: 'Due on Receipt',
                    'status' => $status,
                    'currency' => $this->val($rowArr, ['currency']) ?: ($vendor?->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null)),
                    'subtotal' => $subtotal ?: $total,
                    'discount' => 0,
                    'discount_type' => 'percentage',
                    'discount_amount' => 0,
                    'tax_total' => 0,
                    'adjustment' => 0,
                    'total' => $total,
                    'notes' => $this->val($rowArr, ['notes']),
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
                        'account' => $this->val($rowArr, ['account']),
                        'qty' => $qty,
                        'rate' => $rate,
                        'currency' => $profile->currency,
                        'tax' => 0,
                        'tax_amount' => 0,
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

    private function normalizeStatus(?string $status): string
    {
        $allowed = ['Active', 'Stopped', 'Draft'];
        foreach ($allowed as $option) {
            if (strcasecmp((string) $status, $option) === 0) {
                return $option;
            }
        }
        return 'Active';
    }

    private function normalizeRepeat(?string $repeat): string
    {
        $map = [
            'day' => 'Day',
            'daily' => 'Day',
            'week' => 'Week',
            'weekly' => 'Week',
            'month' => 'Month',
            'monthly' => 'Month',
            'year' => 'Year',
            'yearly' => 'Year',
        ];
        return $map[strtolower((string) $repeat)] ?? 'Week';
    }

    private function computeNextDate(string $startDate, string $repeatEvery): string
    {
        $date = Carbon::parse($startDate);
        return match ($repeatEvery) {
            'Day' => $date->addDay()->toDateString(),
            'Month' => $date->addMonth()->toDateString(),
            'Year' => $date->addYear()->toDateString(),
            default => $date->addWeek()->toDateString(),
        };
    }
}

<?php

namespace App\Imports;

use App\Models\AccountsCustomer;
use App\Models\AccountsRecurringExpense;
use App\Models\AccountsVendor;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsRecurringExpenseImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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
            $expenseAccount = $this->val($rowArr, ['expense_account', 'expense account', 'account']);
            $amountVal = $this->val($rowArr, ['amount', 'total']);

            if (empty($profileName) || empty($expenseAccount) || !is_numeric($amountVal)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': Skipped because Profile Name, Expense Account, or valid Amount is missing.';
                continue;
            }

            $repeatEvery = $this->normalizeRepeat($this->val($rowArr, ['repeat_every', 'repeat every', 'frequency']));
            $startDate = $this->parseDate($this->val($rowArr, ['start_date', 'start date', 'start_on'])) ?? Carbon::today()->toDateString();
            $endDate = $this->parseDate($this->val($rowArr, ['end_date', 'end date', 'ends_on']));
            $neverExpiresRaw = $this->val($rowArr, ['never_expires', 'never expires']);
            $neverExpires = $neverExpiresRaw !== null
                ? in_array(strtolower($neverExpiresRaw), ['1', 'true', 'yes'], true)
                : empty($endDate);

            $nextDate = $this->parseDate($this->val($rowArr, ['next_expense_date', 'next expense date', 'next_date']))
                ?? $this->computeNextDate($startDate, $repeatEvery);

            $vendorName = $this->val($rowArr, ['vendor', 'vendor_name', 'vendor name']);
            $customerName = $this->val($rowArr, ['customer', 'customer_name', 'customer name']);

            $vendor = null;
            if (!empty($vendorName)) {
                $vendor = AccountsVendor::query()
                    ->when($this->companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $this->companyId)->orWhereNull('company_id')))
                    ->where(fn ($q) => $q->where('name', trim($vendorName))->orWhere('company_name', trim($vendorName)))
                    ->first();
            }

            $customer = null;
            if (!empty($customerName)) {
                $customer = AccountsCustomer::query()
                    ->when($this->companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $this->companyId)->orWhereNull('company_id')))
                    ->where('display_name', trim($customerName))
                    ->first();
            }

            $billableRaw = $this->val($rowArr, ['billable', 'is_billable', 'is billable']);
            $isBillable = $billableRaw !== null
                ? in_array(strtolower($billableRaw), ['1', 'true', 'yes'], true)
                : !empty($customerName);

            $status = $this->normalizeStatus($this->val($rowArr, ['status']));

            DB::transaction(function () use (
                $rowArr,
                $profileName,
                $expenseAccount,
                $amountVal,
                $repeatEvery,
                $startDate,
                $endDate,
                $neverExpires,
                $nextDate,
                $vendor,
                $vendorName,
                $customer,
                $customerName,
                $isBillable,
                $status
            ) {
                AccountsRecurringExpense::create([
                    'company_id' => $this->companyId,
                    'vendor_id' => $vendor?->id,
                    'vendor_name' => $vendor?->name ?? $vendorName,
                    'customer_id' => $customer?->id,
                    'customer_name' => $customer?->display_name ?? $customerName,
                    'profile_name' => trim($profileName),
                    'repeat_every' => $repeatEvery,
                    'start_date' => $startDate,
                    'end_date' => $neverExpires ? null : $endDate,
                    'never_expires' => $neverExpires,
                    'next_expense_date' => $nextDate,
                    'expense_account' => trim($expenseAccount),
                    'paid_through' => $this->val($rowArr, ['paid_through', 'paid through']) ?: 'Bank Account',
                    'amount' => round((float) $amountVal, 2),
                    'currency' => $this->val($rowArr, ['currency']) ?: \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null),
                    'is_billable' => $isBillable,
                    'status' => $status,
                    'notes' => $this->val($rowArr, ['notes']),
                    'created_by' => $this->createdBy,
                    'updated_by' => $this->createdBy,
                ]);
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

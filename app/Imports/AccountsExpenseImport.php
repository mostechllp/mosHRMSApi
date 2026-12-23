<?php

namespace App\Imports;

use App\Models\AccountsCustomer;
use App\Models\AccountsExpense;
use App\Models\AccountsVendor;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsExpenseImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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

            $expenseAccount = $this->val($rowArr, ['expense_account', 'expense account', 'account', 'category']);
            $amountVal = $this->val($rowArr, ['amount', 'total']);

            if (empty($expenseAccount) || !is_numeric($amountVal)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': Skipped because Expense Account or valid Amount is missing.';
                continue;
            }

            $expenseDate = $this->parseDate($this->val($rowArr, ['date', 'expense_date', 'expense date'])) ?? Carbon::today()->toDateString();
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

            $expenseType = strtolower((string) $this->val($rowArr, ['type', 'expense_type', 'expense type'])) === 'mileage'
                ? 'mileage'
                : 'standard';

            $status = $this->normalizeStatus($this->val($rowArr, ['status']));

            DB::transaction(function () use (
                $rowArr,
                $expenseAccount,
                $amountVal,
                $expenseDate,
                $vendor,
                $vendorName,
                $customer,
                $customerName,
                $isBillable,
                $expenseType,
                $status
            ) {
                AccountsExpense::create([
                    'company_id' => $this->companyId,
                    'vendor_id' => $vendor?->id,
                    'vendor_name' => $vendor?->name ?? $vendorName,
                    'customer_id' => $customer?->id,
                    'customer_name' => $customer?->display_name ?? $customerName,
                    'expense_type' => $expenseType,
                    'expense_date' => $expenseDate,
                    'expense_account' => trim($expenseAccount),
                    'paid_through' => $this->val($rowArr, ['paid_through', 'paid through']) ?: 'Undeposited Funds',
                    'amount' => round((float) $amountVal, 2),
                    'currency' => $this->val($rowArr, ['currency']) ?: \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null),
                    'invoice_number' => $this->val($rowArr, ['invoice_number', 'invoice number', 'invoice #', 'invoice']),
                    'project' => $this->val($rowArr, ['project']),
                    'is_billable' => $isBillable,
                    'status' => $status,
                    'notes' => $this->val($rowArr, ['notes', 'description']),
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
        $allowed = ['Paid', 'Draft', 'Unbilled', 'Invoiced'];
        foreach ($allowed as $option) {
            if (strcasecmp((string) $status, $option) === 0) {
                return $option;
            }
        }
        return 'Paid';
    }
}

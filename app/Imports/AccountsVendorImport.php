<?php

namespace App\Imports;

use App\Models\AccountsVendor;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsVendorImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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

            $salutation = $this->val($rowArr, ['salutation']);
            $firstName = $this->val($rowArr, ['first_name', 'first name']);
            $lastName = $this->val($rowArr, ['last_name', 'last name']);
            $companyName = $this->val($rowArr, ['company_name', 'company name', 'company']);

            $displayName = $this->val($rowArr, ['display_name', 'display name', 'name', 'vendor_name', 'vendor name', 'vendor']);
            if (empty($displayName)) {
                $fullName = trim(implode(' ', array_filter([$firstName, $lastName])));
                $displayName = $fullName ?: $companyName;
            }

            if (empty($displayName)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': Skipped because Display Name is missing.';
                continue;
            }

            $displayName = trim($displayName);
            $workPhone = $this->val($rowArr, ['work_phone', 'work phone', 'phone', 'telephone']);
            $openingBalanceRaw = $this->val($rowArr, ['opening_balance', 'opening balance']);
            $statusRaw = strtolower($this->val($rowArr, ['status']) ?? '');

            $data = [
                'company_id'      => $this->companyId,
                'salutation'      => $salutation,
                'first_name'      => $firstName,
                'last_name'       => $lastName,
                'company_name'    => $companyName,
                'name'            => $displayName,
                'display_name'    => $displayName,
                'email'           => $this->val($rowArr, ['email', 'email_address', 'email address']),
                'country'         => $this->val($rowArr, ['country', 'country_region', 'country region']) ?: 'India',
                'work_phone'      => $workPhone,
                'phone'           => $workPhone,
                'mobile'          => $this->val($rowArr, ['mobile', 'mobile_phone', 'mobile phone']),
                'vendor_language' => $this->val($rowArr, ['vendor_language', 'vendor language', 'language']) ?: 'English',
                'gstin_pan'       => $this->val($rowArr, ['gstin_pan', 'gstin / pan', 'gstin/pan', 'gstin', 'pan', 'tax_id']),
                'currency'        => strtoupper($this->val($rowArr, ['currency', 'base_currency', 'base currency']) ?: \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null)),
                'opening_balance' => is_numeric($openingBalanceRaw) ? (float) $openingBalanceRaw : 0.00,
                'payment_terms'   => $this->val($rowArr, ['payment_terms', 'payment terms']) ?: 'Due on receipt',
                'status'          => $statusRaw === 'inactive' ? 'inactive' : 'active',
                'source'          => 'import',
                'remarks'         => $this->val($rowArr, ['remarks', 'internal_notes', 'internal notes', 'notes']),
            ];

            try {
                $existing = AccountsVendor::query()
                    ->where('company_id', $this->companyId)
                    ->where(function ($q) use ($displayName) {
                        $q->where('display_name', $displayName)
                            ->orWhere('name', $displayName);
                    })
                    ->first();

                if ($existing) {
                    $data['updated_by'] = $this->createdBy;
                    $existing->update($data);
                } else {
                    $data['created_by'] = $this->createdBy;
                    AccountsVendor::create($data);
                }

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

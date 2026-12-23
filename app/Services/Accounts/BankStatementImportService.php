<?php

namespace App\Services\Accounts;

use App\Models\AccountsBankAccount;
use App\Models\AccountsBankTransaction;
use App\Models\AccountsDocument;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class BankStatementImportService
{
    /**
     * Associate a statement document with a bank account and import transactions.
     *
     * @param  array<int, array<string, mixed>>  $manualRows
     * @return array{imported_count: int, document: AccountsDocument}
     */
    public function importToBank(
        AccountsDocument $document,
        AccountsBankAccount $bankAccount,
        array $manualRows = [],
        ?int $userId = null
    ): array {
        $rows = !empty($manualRows)
            ? $this->normalizeManualRows($manualRows)
            : $this->extractRowsFromSpreadsheet($document);

        $importedCount = DB::transaction(function () use ($document, $bankAccount, $rows, $userId) {
            $document->update([
                'bank_account_id' => $bankAccount->id,
                'updated_by' => $userId,
            ]);

            $count = 0;
            foreach ($rows as $row) {
                AccountsBankTransaction::create([
                    'company_id' => $document->company_id,
                    'bank_account_id' => $bankAccount->id,
                    'document_id' => $document->id,
                    'transaction_date' => $row['transaction_date'],
                    'description' => $row['description'],
                    'reference_number' => $row['reference_number'],
                    'transaction_type' => $row['transaction_type'],
                    'amount' => $row['amount'],
                    'running_balance' => $row['running_balance'],
                    'currency' => $row['currency'] ?? $bankAccount->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($bankAccount->company_id ?? null),
                    'status' => 'uncategorized',
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
                $count++;
            }

            return $count;
        });

        return [
            'imported_count' => $importedCount,
            'document' => $document->fresh(['bankAccount:id,account_name,bank_name,currency']),
        ];
    }

    /**
     * Normalize transaction rows supplied directly by the frontend.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function normalizeManualRows(array $rows): array
    {
        $normalized = [];

        foreach ($rows as $row) {
            $date = $this->parseDate($row['transaction_date'] ?? $row['date'] ?? null);
            if (!$date) {
                continue;
            }

            $debit = $this->parseAmount($row['debit'] ?? $row['withdrawal'] ?? null);
            $credit = $this->parseAmount($row['credit'] ?? $row['deposit'] ?? null);
            $rawAmount = $this->parseAmount($row['amount'] ?? null);

            if ($debit > 0) {
                $type = 'debit';
                $amount = $debit;
            } elseif ($credit > 0) {
                $type = 'credit';
                $amount = $credit;
            } else {
                $type = strtolower((string) ($row['transaction_type'] ?? $row['type'] ?? 'debit'));
                if (!in_array($type, ['debit', 'credit'], true)) {
                    $type = $rawAmount < 0 ? 'debit' : 'credit';
                }
                $amount = abs($rawAmount);
            }

            if ($amount <= 0) {
                continue;
            }

            $normalized[] = [
                'transaction_date' => $date,
                'description' => isset($row['description']) ? mb_substr(trim((string) $row['description']), 0, 500) : null,
                'reference_number' => isset($row['reference_number']) ? mb_substr(trim((string) $row['reference_number']), 0, 100) : null,
                'transaction_type' => $type,
                'amount' => $amount,
                'running_balance' => isset($row['running_balance']) ? $this->parseAmount($row['running_balance']) : null,
                'currency' => $row['currency'] ?? null,
            ];
        }

        return $normalized;
    }

    /**
     * Extract transaction rows from CSV/XLSX/XLS bank statement files.
     *
     * @return array<int, array<string, mixed>>
     */
    private function extractRowsFromSpreadsheet(AccountsDocument $document): array
    {
        $ext = strtolower((string) $document->file_extension);
        if (!in_array($ext, ['csv', 'xlsx', 'xls'], true)) {
            return [];
        }

        $disk = Storage::disk('public');
        if (!$disk->exists($document->file_path)) {
            return [];
        }

        $sheets = Excel::toArray(new class {}, $disk->path($document->file_path));
        $sheetRows = $sheets[0] ?? [];
        if (count($sheetRows) < 2) {
            return [];
        }

        $headers = array_map(
            fn ($h) => strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '_', (string) $h), '_')),
            $sheetRows[0]
        );

        $mappedRows = [];
        foreach (array_slice($sheetRows, 1) as $rawRow) {
            if (!is_array($rawRow) || count(array_filter($rawRow, fn ($v) => $v !== null && $v !== '')) === 0) {
                continue;
            }

            $assoc = [];
            foreach ($headers as $idx => $key) {
                if ($key !== '') {
                    $assoc[$key] = $rawRow[$idx] ?? null;
                }
            }

            $mappedRows[] = [
                'transaction_date' => $assoc['transaction_date'] ?? $assoc['date'] ?? $assoc['txn_date'] ?? $assoc['value_date'] ?? null,
                'description' => $assoc['description'] ?? $assoc['particulars'] ?? $assoc['narration'] ?? $assoc['details'] ?? null,
                'reference_number' => $assoc['reference_number'] ?? $assoc['reference'] ?? $assoc['ref_no'] ?? $assoc['cheque_no'] ?? null,
                'debit' => $assoc['debit'] ?? $assoc['withdrawal'] ?? $assoc['dr'] ?? null,
                'credit' => $assoc['credit'] ?? $assoc['deposit'] ?? $assoc['cr'] ?? null,
                'amount' => $assoc['amount'] ?? null,
                'transaction_type' => $assoc['transaction_type'] ?? $assoc['type'] ?? null,
                'running_balance' => $assoc['running_balance'] ?? $assoc['balance'] ?? $assoc['closing_balance'] ?? null,
            ];
        }

        return $this->normalizeManualRows($mappedRows);
    }

    private function parseDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            try {
                return Carbon::createFromTimestamp(((int) $value - 25569) * 86400)->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        }

        try {
            return Carbon::parse((string) $value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    private function parseAmount(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        $cleaned = str_replace([',', ' '], '', (string) $value);

        return is_numeric($cleaned) ? round((float) $cleaned, 2) : 0.0;
    }
}

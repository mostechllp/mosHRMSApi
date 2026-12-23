<?php

namespace App\Imports;

use App\Models\AccountsCreditNote;
use App\Models\AccountsCreditNoteItem;
use App\Models\AccountsCreditNoteNumberPreference;
use App\Models\AccountsCustomer;
use App\Models\AccountsItem;
use App\Models\Employee;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsCreditNoteImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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

            $dateRaw = $this->val($rowArr, ['credit_note_date', 'credit note date', 'date']);
            $creditNoteDate = $this->parseDate($dateRaw) ?? now()->format('Y-m-d');

            $currency = strtoupper($this->val($rowArr, ['currency']) ?: ($customer->base_currency ?? \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null)));
            $status = strtolower($this->val($rowArr, ['status']) ?: AccountsCreditNote::STATUS_DRAFT);
            if (!in_array($status, AccountsCreditNote::STATUSES, true)) {
                $status = AccountsCreditNote::STATUS_DRAFT;
            }

            $salespersonInput = $this->val($rowArr, ['salesperson', 'salesperson_name', 'salesperson name']);
            $salesperson = null;
            if ($salespersonInput) {
                $salesperson = Employee::withInactive()
                    ->when($this->companyId, function ($q) {
                        $q->whereHas('user', fn ($uq) => $uq->where('company_id', $this->companyId));
                    })
                    ->whereRaw("TRIM(CONCAT(first_name, ' ', COALESCE(last_name, ''))) = ?", [trim($salespersonInput)])
                    ->first();
            }

            $itemName = $this->val($rowArr, ['item', 'item_name', 'item name']) ?: 'Imported Item';
            $qty = is_numeric($v = $this->val($rowArr, ['qty', 'quantity'])) ? max(0.01, (float) $v) : 1.00;
            $rate = is_numeric($v = $this->val($rowArr, ['rate', 'unit_price', 'price'])) ? (float) $v : 0.00;
            $gstPercent = is_numeric($v = $this->val($rowArr, ['gst_percent', 'gst %', 'gst', 'tax'])) ? (float) $v : 0.00;

            $lineAmount = round($qty * $rate, 2);
            $lineGst = round($lineAmount * ($gstPercent / 100), 2);

            $discountAmount = is_numeric($v = $this->val($rowArr, ['discount', 'discount_amount'])) ? max(0, (float) $v) : 0.00;
            $adjustment = is_numeric($v = $this->val($rowArr, ['adjustment'])) ? (float) $v : 0.00;

            $providedTotal = $this->val($rowArr, ['total', 'amount']);
            if ($rate == 0.00 && is_numeric($providedTotal) && (float) $providedTotal > 0) {
                $lineAmount = round((float) $providedTotal, 2);
                $rate = $qty > 0 ? round($lineAmount / $qty, 2) : $lineAmount;
            }

            $total = round($lineAmount - $discountAmount + $lineGst + $adjustment, 2);
            $creditsRemaining = AccountsCreditNote::computeCreditsRemaining($status, $total, 0.00);
            $cnNumberInput = $this->val($rowArr, ['credit_note_number', 'credit note #', 'credit_note_no', 'number']);

            $catalogItem = AccountsItem::where(function ($q) {
                if ($this->companyId) {
                    $q->where('company_id', $this->companyId)->orWhereNull('company_id');
                }
            })->where('name', trim($itemName))->first();

            $account = $this->val($rowArr, ['account', 'sales_account', 'sales account'])
                ?: ($catalogItem?->sales_account ?? 'Sales');

            $accountsReceivable = $this->val($rowArr, ['accounts_receivable', 'accounts receivable', 'receivable_account'])
                ?: ($customer->receivable_account ?? 'Accounts Receivable');

            try {
                DB::transaction(function () use (
                    $cnNumberInput,
                    $customer,
                    $creditNoteDate,
                    $accountsReceivable,
                    $salesperson,
                    $salespersonInput,
                    $currency,
                    $lineAmount,
                    $discountAmount,
                    $lineGst,
                    $adjustment,
                    $total,
                    $creditsRemaining,
                    $status,
                    $rowArr,
                    $catalogItem,
                    $itemName,
                    $account,
                    $qty,
                    $rate,
                    $gstPercent
                ) {
                    $cnNumber = $cnNumberInput
                        ? trim($cnNumberInput)
                        : AccountsCreditNoteNumberPreference::generateAndIncrement($this->companyId, Carbon::parse($creditNoteDate));

                    $creditNote = AccountsCreditNote::updateOrCreate(
                        [
                            'company_id'         => $this->companyId,
                            'credit_note_number' => $cnNumber,
                        ],
                        [
                            'customer_id'          => $customer->id,
                            'customer_name'        => $customer->display_name,
                            'reference_number'     => $this->val($rowArr, ['reference_number', 'reference #', 'reference']),
                            'subject'              => $this->val($rowArr, ['subject']),
                            'credit_note_date'     => $creditNoteDate,
                            'accounts_receivable'  => $accountsReceivable,
                            'salesperson_id'       => $salesperson?->id,
                            'salesperson_name'     => $salesperson
                                ? trim($salesperson->first_name . ' ' . ($salesperson->last_name ?? ''))
                                : ($salespersonInput ? trim($salespersonInput) : null),
                            'currency'             => $currency,
                            'subtotal'             => $lineAmount,
                            'discount_type'        => 'fixed',
                            'discount_value'       => $discountAmount,
                            'discount_amount'      => $discountAmount,
                            'gst_total'            => $lineGst,
                            'adjustment'           => $adjustment,
                            'total'                => $total,
                            'credits_used'         => 0.00,
                            'credits_remaining'    => $creditsRemaining,
                            'status'               => $status,
                            'customer_notes'       => $this->val($rowArr, ['customer_notes', 'customer notes', 'notes']),
                            'terms_and_conditions' => $this->val($rowArr, ['terms_and_conditions', 'terms & conditions', 'terms']),
                            'source'               => 'import',
                            'created_by'           => $this->createdBy,
                            'updated_by'           => $this->createdBy,
                        ]
                    );

                    $creditNote->items()->delete();
                    AccountsCreditNoteItem::create([
                        'credit_note_id' => $creditNote->id,
                        'item_id'        => $catalogItem?->id,
                        'item_name'      => trim($itemName),
                        'description'    => $this->val($rowArr, ['description', 'item_description']),
                        'account'        => $account,
                        'quantity'       => $qty,
                        'rate'           => $rate,
                        'currency'       => $currency,
                        'gst_percent'    => $gstPercent,
                        'gst_amount'     => $lineGst,
                        'amount'         => $lineAmount,
                        'sort_order'     => 0,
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
            if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', trim($value))) {
                return Carbon::createFromFormat('d/m/Y', trim($value))->format('Y-m-d');
            }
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

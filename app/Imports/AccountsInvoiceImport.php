<?php

namespace App\Imports;

use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsTransactionNumberSetting;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsInvoiceImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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

            $customerName = $this->val($rowArr, ['customer', 'customer_name', 'customer name']);
            if (empty($customerName)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': Skipped because Customer is missing.';
                continue;
            }

            $invoiceDate = $this->parseDate($this->val($rowArr, ['invoice_date', 'invoice date'])) ?? Carbon::today()->toDateString();
            $dueDate = $this->parseDate($this->val($rowArr, ['due_date', 'due date']));

            $invoiceNumber = $this->val($rowArr, ['invoice_number', 'invoice number', 'invoice', 'invoice #']);
            if (empty($invoiceNumber)) {
                $setting = AccountsTransactionNumberSetting::forModule($this->companyId, 'invoice', 'INV-');
                $invoiceNumber = $setting->formatNextNumber();
                $setting->incrementNextNumber();
            }

            $exists = AccountsInvoice::where('company_id', $this->companyId)
                ->where('invoice_number', $invoiceNumber)
                ->exists();

            if ($exists) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ": Skipped because Invoice # '{$invoiceNumber}' already exists.";
                continue;
            }

            $customer = AccountsCustomer::query()
                ->when($this->companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $this->companyId)->orWhereNull('company_id')))
                ->where('display_name', trim($customerName))
                ->first();

            $subtotal = $this->num($this->val($rowArr, ['subtotal']));
            $discount = $this->num($this->val($rowArr, ['discount']));
            $taxTotal = $this->num($this->val($rowArr, ['tax_total', 'tax total', 'tax']));
            $adjustment = $this->num($this->val($rowArr, ['adjustment']));
            $totalVal = $this->val($rowArr, ['total', 'amount']);
            $total = is_numeric($totalVal) ? (float) $totalVal : round($subtotal + $taxTotal - $discount + $adjustment, 2);
            $amountPaid = $this->num($this->val($rowArr, ['amount_paid', 'amount paid']));
            $balanceDue = round($total - $amountPaid, 2);

            $status = $this->normalizeStatus($this->val($rowArr, ['status']));

            DB::transaction(function () use ($rowArr, $customer, $customerName, $invoiceNumber, $invoiceDate, $dueDate, $subtotal, $discount, $taxTotal, $adjustment, $total, $amountPaid, $balanceDue, $status) {
                $invoice = AccountsInvoice::create([
                    'company_id' => $this->companyId,
                    'customer_id' => $customer?->id,
                    'customer_name' => $customer?->display_name ?? trim($customerName),
                    'customer_email' => $this->val($rowArr, ['customer_email', 'customer email', 'email']) ?: $customer?->email,
                    'invoice_number' => trim($invoiceNumber),
                    'order_number' => $this->val($rowArr, ['order_number', 'order number', 'order #', 'order']),
                    'subject' => $this->val($rowArr, ['subject']),
                    'invoice_date' => $invoiceDate,
                    'due_date' => $dueDate,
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
                    'amount_paid' => $amountPaid,
                    'balance_due' => $balanceDue,
                    'notes' => $this->val($rowArr, ['notes', 'customer_notes']),
                    'terms' => $this->val($rowArr, ['terms', 'terms_and_conditions']),
                    'created_by' => $this->createdBy,
                    'updated_by' => $this->createdBy,
                ]);

                $itemName = $this->val($rowArr, ['item', 'item_name', 'item name']);
                if (!empty($itemName)) {
                    $qty = $this->num($this->val($rowArr, ['qty', 'quantity']), 1);
                    $rate = $this->num($this->val($rowArr, ['rate', 'price']), $total);
                    $invoice->items()->create([
                        'name' => trim($itemName),
                        'description' => $this->val($rowArr, ['description']),
                        'qty' => $qty,
                        'rate' => $rate,
                        'currency' => $invoice->currency,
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

    private function normalizeStatus(?string $status): string
    {
        $allowed = ['Draft', 'Sent', 'Unpaid', 'Overdue', 'Partially Paid', 'Paid'];
        foreach ($allowed as $option) {
            if (strcasecmp((string) $status, $option) === 0) {
                return $option;
            }
        }
        return 'Draft';
    }
}

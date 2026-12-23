<?php

namespace App\Imports;

use App\Models\AccountsItem;
use App\Models\AccountsPurchaseOrder;
use App\Models\AccountsPurchaseOrderItem;
use App\Models\AccountsTransactionNumberSetting;
use App\Models\AccountsVendor;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AccountsPurchaseOrderImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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
        $groupedOrders = [];

        foreach ($rows as $index => $row) {
            $rowArr = $row->toArray();

            $vendorName = $this->val($rowArr, ['vendor', 'vendor_name', 'vendor name']);
            $poNumber = $this->val($rowArr, ['po_number', 'po #', 'po_no', 'po no', 'purchase_order', 'purchase order #', 'purchase order']);

            if (empty($poNumber) && empty($vendorName)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': Skipped because PO # and Vendor are missing.';
                continue;
            }

            if (empty($poNumber)) {
                $setting = AccountsTransactionNumberSetting::forModule($this->companyId, 'purchase_order', 'PO-');
                $poNumber = $setting->formatNextNumber();
                $setting->incrementNextNumber();
            }

            $poNumber = trim($poNumber);

            if (!isset($groupedOrders[$poNumber])) {
                $groupedOrders[$poNumber] = [
                    'row_num' => $index + 2,
                    'header'  => $rowArr,
                    'items'   => [],
                ];
            }

            $itemName = $this->val($rowArr, ['item_name', 'item name', 'item', 'name']);
            if (!empty($itemName)) {
                $groupedOrders[$poNumber]['items'][] = $rowArr;
            }
        }

        foreach ($groupedOrders as $poNumber => $data) {
            $header = $data['header'];
            $items = $data['items'];

            $vendorName = $this->val($header, ['vendor', 'vendor_name', 'vendor name']);
            if (empty($vendorName)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . $data['row_num'] . " (PO #{$poNumber}): Skipped because Vendor is missing.";
                continue;
            }

            $vendor = AccountsVendor::query()
                ->when($this->companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $this->companyId)->orWhereNull('company_id')))
                ->where(fn ($q) => $q->where('display_name', trim($vendorName))->orWhere('name', trim($vendorName))->orWhere('company_name', trim($vendorName)))
                ->first();

            $poDate = $this->parseDate($this->val($header, ['po_date', 'po date', 'date'])) ?? Carbon::today()->toDateString();
            $deliveryDate = $this->parseDate($this->val($header, ['delivery_date', 'delivery date']));
            $deliveryAddress = $this->val($header, ['delivery_address', 'delivery address', 'address']) ?: ($vendor?->country ?? 'Default Address');
            $currency = strtoupper($this->val($header, ['currency']) ?: ($vendor?->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null)));
            $discount = $this->num($this->val($header, ['discount']));
            $discountType = strtolower((string) $this->val($header, ['discount_type', 'discount type'])) === 'amount' ? 'amount' : 'percentage';
            $taxType = $this->normalizeTaxType($this->val($header, ['tax_type', 'tax type']));
            $taxName = $this->val($header, ['tax_name', 'tax name']);
            $taxRate = $this->num($this->val($header, ['tax_rate', 'tax rate']));
            $adjustment = $this->num($this->val($header, ['adjustment']));
            $status = $this->normalizeStatus($this->val($header, ['status']));

            try {
                DB::transaction(function () use (
                    $header,
                    $items,
                    $poNumber,
                    $vendor,
                    $vendorName,
                    $deliveryAddress,
                    $poDate,
                    $deliveryDate,
                    $currency,
                    $discount,
                    $discountType,
                    $taxType,
                    $taxName,
                    $taxRate,
                    $adjustment,
                    $status
                ) {
                    $po = AccountsPurchaseOrder::updateOrCreate(
                        [
                            'company_id' => $this->companyId,
                            'po_number'  => $poNumber,
                        ],
                        [
                            'vendor_id'           => $vendor?->id,
                            'vendor_name'         => $vendor?->display_name ?: ($vendor?->name ?? trim($vendorName)),
                            'vendor_email'        => $this->val($header, ['vendor_email', 'vendor email', 'email']) ?: $vendor?->email,
                            'delivery_address'    => $deliveryAddress,
                            'reference_number'    => $this->val($header, ['reference_number', 'reference #', 'reference no', 'reference']),
                            'po_date'             => $poDate,
                            'delivery_date'       => $deliveryDate,
                            'payment_terms'       => $this->val($header, ['payment_terms', 'payment terms']) ?: ($vendor?->payment_terms ?? 'Due on receipt'),
                            'shipment_preference' => $this->val($header, ['shipment_preference', 'shipment preference']),
                            'status'              => $status,
                            'currency'            => $currency,
                            'source'              => 'import',
                            'notes'               => $this->val($header, ['notes']),
                            'terms'               => $this->val($header, ['terms', 'terms_and_conditions', 'terms & conditions']),
                            'created_by'          => $this->createdBy,
                            'updated_by'          => $this->createdBy,
                        ]
                    );

                    $subtotal = 0.0;
                    if (!empty($items)) {
                        $po->items()->delete();
                        foreach ($items as $idx => $it) {
                            $itName = trim((string) $this->val($it, ['item_name', 'item name', 'item', 'name']));
                            $qty = $this->num($this->val($it, ['qty', 'quantity'])) ?: 1.0;
                            $rate = $this->num($this->val($it, ['rate', 'price']));
                            $lineAmount = round($qty * $rate, 2);
                            $subtotal += $lineAmount;

                            $accountsItem = AccountsItem::query()
                                ->when($this->companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $this->companyId)->orWhereNull('company_id')))
                                ->where('name', $itName)
                                ->first();

                            AccountsPurchaseOrderItem::create([
                                'purchase_order_id' => $po->id,
                                'item_id'           => $accountsItem?->id,
                                'name'              => $itName,
                                'description'       => $this->val($it, ['description']),
                                'account'           => $this->val($it, ['account']) ?: ($accountsItem?->purchase_account ?? 'Cost of Goods Sold'),
                                'qty'               => $qty,
                                'rate'              => $rate,
                                'discount'          => 0.00,
                                'currency'          => $this->val($it, ['currency']) ?: $currency,
                                'tax'               => 0.00,
                                'tax_amount'        => 0.00,
                                'amount'            => $lineAmount,
                                'sort_order'        => $idx,
                            ]);
                        }
                    } else {
                        $subtotal = $this->num($this->val($header, ['subtotal', 'total']));
                    }

                    $discountAmount = $discountType === 'percentage'
                        ? round($subtotal * ($discount / 100), 2)
                        : round($discount, 2);

                    $taxableBase = max(0, $subtotal - $discountAmount);
                    $taxTotal = $taxRate > 0 ? round($taxableBase * ($taxRate / 100), 2) : $this->num($this->val($header, ['tax_total', 'tax total']));
                    $signedTax = $taxType === 'TDS' ? -$taxTotal : $taxTotal;

                    $totalVal = $this->val($header, ['total']);
                    $calculatedTotal = round($subtotal - $discountAmount + $signedTax + $adjustment, 2);
                    $total = (empty($items) && is_numeric($totalVal)) ? (float) $totalVal : $calculatedTotal;

                    $po->update([
                        'subtotal'        => round($subtotal, 2),
                        'discount'        => $discount,
                        'discount_type'   => $discountType,
                        'discount_amount' => $discountAmount,
                        'tax_type'        => $taxType,
                        'tax_name'        => $taxName,
                        'tax_rate'        => $taxRate,
                        'tax_total'       => $taxTotal,
                        'adjustment'      => $adjustment,
                        'total'           => $total,
                    ]);
                });

                $this->importedCount++;
            } catch (\Throwable $e) {
                $this->skippedCount++;
                $this->errors[] = "PO #{$poNumber}: " . $e->getMessage();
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

    protected function num(?string $value): float
    {
        if ($value === null || trim($value) === '') {
            return 0.0;
        }
        $clean = preg_replace('/[^0-9.\-]/', '', $value);
        return is_numeric($clean) ? (float) $clean : 0.0;
    }

    protected function parseDate(?string $value): ?string
    {
        if (!$value) {
            return null;
        }
        try {
            if (is_numeric($value)) {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
            }
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function normalizeTaxType(?string $value): ?string
    {
        $upper = strtoupper(trim((string) $value));
        return in_array($upper, ['TDS', 'TCS'], true) ? $upper : null;
    }

    protected function normalizeStatus(?string $value): string
    {
        $map = [
            'draft'     => 'Draft',
            'issued'    => 'Issued',
            'open'      => 'Issued',
            'received'  => 'Received',
            'billed'    => 'Billed',
            'closed'    => 'Closed',
            'cancelled' => 'Cancelled',
        ];

        $key = strtolower(trim((string) $value));
        return $map[$key] ?? 'Draft';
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

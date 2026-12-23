<?php

namespace App\Imports;

use App\Models\AccountsCustomer;
use App\Models\AccountsItem;
use App\Models\DeliveryChallan;
use App\Models\DeliveryChallanItem;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class DeliveryChallanImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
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
        // Group rows by challan number so multiple item rows form a single delivery challan
        $groupedChallans = [];

        foreach ($rows as $index => $row) {
            $rowArr = $row->toArray();

            $challanNumber = $this->val($rowArr, ['challan_number', 'challan #', 'challan_no', 'challan no', 'challan']);
            if (empty($challanNumber)) {
                $this->skippedCount++;
                $this->errors[] = 'Row ' . ($index + 2) . ': Skipped because Challan # is missing.';
                continue;
            }

            $challanNumber = trim($challanNumber);
            if (!isset($groupedChallans[$challanNumber])) {
                $groupedChallans[$challanNumber] = [
                    'header' => $rowArr,
                    'items'  => [],
                ];
            }

            $itemName = $this->val($rowArr, ['item_name', 'item name', 'item']);
            if (!empty($itemName)) {
                $groupedChallans[$challanNumber]['items'][] = $rowArr;
            }
        }

        foreach ($groupedChallans as $challanNumber => $data) {
            $header = $data['header'];
            $items = $data['items'];

            $customerName = $this->val($header, ['customer_name', 'customer name', 'customer']);
            $customerId = null;

            if (!empty($customerName)) {
                $customer = AccountsCustomer::where(function ($q) {
                    if ($this->companyId) {
                        $q->where('company_id', $this->companyId)->orWhereNull('company_id');
                    }
                })->where(function ($q) use ($customerName) {
                    $q->where('display_name', $customerName)
                        ->orWhere('company_name', $customerName);
                })->first();

                if ($customer) {
                    $customerId = $customer->id;
                    $customerName = $customer->display_name;
                }
            }

            $rawDate = $this->val($header, ['challan_date', 'challan date', 'date']);
            $challanDate = now()->format('Y-m-d');
            if (!empty($rawDate)) {
                try {
                    $challanDate = Carbon::parse($rawDate)->format('Y-m-d');
                } catch (\Throwable $e) {}
            }

            $challanType = $this->val($header, ['challan_type', 'challan type', 'type']) ?: 'Job work';
            $subject = $this->val($header, ['subject']);
            $currency = $this->val($header, ['currency']) ?: \App\Models\RegionalSetting::getDefaultCurrency($this->companyId ?? null);
            $customerNotes = $this->val($header, ['customer_notes', 'customer notes', 'notes']);
            $terms = $this->val($header, ['terms_and_conditions', 'terms & conditions', 'terms']);
            $status = strtolower($this->val($header, ['status']) ?: 'draft');

            try {
                // Upsert Delivery Challan
                $challan = DeliveryChallan::updateOrCreate(
                    [
                        'company_id'     => $this->companyId,
                        'challan_number' => $challanNumber,
                    ],
                    [
                        'customer_id'          => $customerId,
                        'customer_name'        => $customerName,
                        'challan_date'         => $challanDate,
                        'challan_type'         => $challanType,
                        'subject'              => $subject,
                        'customer_notes'       => $customerNotes,
                        'terms_and_conditions' => $terms,
                        'currency'             => $currency,
                        'status'               => $status,
                        'source'               => 'import',
                        'created_by'           => $this->createdBy,
                    ]
                );

                if (!empty($items)) {
                    // Replace existing items on re-import
                    $challan->items()->delete();

                    $subtotal = 0.00;
                    $totalGst = 0.00;

                    foreach ($items as $it) {
                        $itName = $this->val($it, ['item_name', 'item name', 'item']);
                        $itDesc = $this->val($it, ['description']);
                        $qty = is_numeric($this->val($it, ['quantity', 'qty'])) ? (float) $this->val($it, ['quantity', 'qty']) : 1.00;
                        $rate = is_numeric($this->val($it, ['rate', 'price'])) ? (float) $this->val($it, ['rate', 'price']) : 0.00;
                        $gstRate = is_numeric($this->val($it, ['gst_%', 'gst %', 'gst_rate', 'gst rate', 'gst'])) ? (float) $this->val($it, ['gst_%', 'gst %', 'gst_rate', 'gst rate', 'gst']) : 0.00;
                        $itCurrency = $this->val($it, ['currency']) ?: $currency;

                        // Resolve AccountsItem id if matched
                        $accountsItem = AccountsItem::where(function ($q) {
                            if ($this->companyId) {
                                $q->where('company_id', $this->companyId)->orWhereNull('company_id');
                            }
                        })->where('name', $itName)->first();

                        $lineNet = $qty * $rate;
                        $lineGst = $lineNet * ($gstRate / 100);
                        $lineTotal = $lineNet + $lineGst;

                        $subtotal += $lineNet;
                        $totalGst += $lineGst;

                        DeliveryChallanItem::create([
                            'delivery_challan_id' => $challan->id,
                            'item_id'             => $accountsItem?->id,
                            'item_name'           => $itName,
                            'description'         => $itDesc,
                            'quantity'            => $qty,
                            'rate'                => $rate,
                            'currency'            => $itCurrency,
                            'gst_rate'            => $gstRate,
                            'gst_amount'          => $lineGst,
                            'amount'              => $lineTotal,
                        ]);
                    }

                    $challan->update([
                        'subtotal'   => $subtotal,
                        'gst_amount' => $totalGst,
                        'total'      => $subtotal + $totalGst,
                    ]);
                }

                $this->importedCount++;
            } catch (\Throwable $e) {
                $this->skippedCount++;
                $this->errors[] = 'Challan #' . $challanNumber . ': ' . $e->getMessage();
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

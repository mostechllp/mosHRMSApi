<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class AccountsPurchaseOrderExport implements FromArray, WithHeadings, WithStyles, ShouldAutoSize, WithTitle
{
    protected array $rows;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return [
            'PO #',
            'Date',
            'Delivery Date',
            'Vendor',
            'Vendor Email',
            'Delivery Address',
            'Reference #',
            'Payment Terms',
            'Shipment Preference',
            'Status',
            'Currency',
            'Item Name',
            'Description',
            'Account',
            'Qty',
            'Rate',
            'Item Amount',
            'Subtotal',
            'Discount',
            'Discount Type',
            'Tax Type',
            'Tax Name',
            'Tax Rate',
            'Tax Total',
            'Adjustment',
            'Total',
            'Notes',
            'Terms & Conditions',
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => [
                    'bold' => true,
                    'color' => ['rgb' => 'FFFFFF'],
                ],
                'fill' => [
                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '1E3A5F'],
                ],
            ],
        ];
    }

    public function title(): string
    {
        return 'Purchase Orders';
    }
}

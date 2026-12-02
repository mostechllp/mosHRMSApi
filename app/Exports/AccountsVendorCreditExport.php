<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class AccountsVendorCreditExport implements FromArray, WithHeadings, WithStyles, ShouldAutoSize, WithTitle
{
    protected array $rows;
    protected array $headings;

    public function __construct(array $rows, ?array $headings = null)
    {
        $this->rows = $rows;
        $this->headings = $headings ?? [
            'Credit Note #',
            'Vendor',
            'Vendor Email',
            'Order #',
            'Subject',
            'Date',
            'Accounts Payable',
            'Status',
            'Currency',
            'Subtotal',
            'Discount',
            'Tax Type',
            'Tax Name',
            'Tax Rate',
            'Tax Amount',
            'Adjustment',
            'Total',
            'Credits Used',
            'Credits Remaining',
        ];
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return $this->headings;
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
        return 'Vendor Credits';
    }
}

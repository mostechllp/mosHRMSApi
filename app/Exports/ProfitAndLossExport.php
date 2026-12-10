<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ProfitAndLossExport implements FromArray, WithHeadings, WithStyles, ShouldAutoSize, WithTitle
{
    protected array $rows;
    protected array $headings;
    protected string $sheetTitle;

    public function __construct(array $rows, array $headings = ['Account', 'Total'], string $sheetTitle = 'Profit and Loss')
    {
        $this->rows = array_map(fn (array $row) => array_map([$this, 'sanitizeCell'], $row), $rows);
        $this->headings = array_map([$this, 'sanitizeCell'], $headings);
        $this->sheetTitle = substr($sheetTitle, 0, 31);
    }

    private function sanitizeCell(mixed $value): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }
        // Allow plain signed numbers (e.g. -23002.00) while neutralizing formula injection payloads.
        if (is_numeric($value)) {
            return $value;
        }
        if (preg_match('/^[=+\-@]/', $value)) {
            return "'" . $value;
        }

        return $value;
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
        return $this->sheetTitle;
    }
}

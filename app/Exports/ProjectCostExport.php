<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ProjectCostExport implements FromArray, WithHeadings, WithStyles, ShouldAutoSize, WithTitle
{
    protected array $rows;
    protected string $title;
    protected string $currency;

    public function __construct(array $rows, string $title = 'Project Cost Report', ?string $currency = null)
    {
        $this->rows = $rows;
        $this->title = $title;
        $this->currency = strtoupper(trim($currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return [
            'Project Name',
            'Client',
            'Status',
            'Employees',
            'Hours',
            'Cost (' . $this->currency . ')',
            'Budget (' . $this->currency . ')',
            'Variance (' . $this->currency . ')',
        ];
    }

    public function title(): string
    {
        return $this->title;
    }

    public function styles(Worksheet $sheet): array
    {
        $lastRow = count($this->rows) + 1; // 1 header row + data rows

        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
                'fill' => ['fillType' => 'solid', 'startColor' => ['argb' => 'FF1E3A8A']], // Dark Navy
            ],
            $lastRow => [
                'font' => ['bold' => true],
                'fill' => ['fillType' => 'solid', 'startColor' => ['argb' => 'FFE2E8F0']], // Summary Row
            ],
        ];
    }
}


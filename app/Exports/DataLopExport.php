<?php

namespace App\Exports;

use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class DataLopExport extends DefaultValueBinder implements FromGenerator, WithColumnWidths, WithCustomValueBinder, WithHeadings, WithStrictNullComparison, WithStyles, WithTitle
{
    public function __construct(private readonly iterable $rows) {}

    public function generator(): Generator
    {
        yield from $this->rows;
    }

    public function headings(): array
    {
        return ['ID IHLD', 'Incident', 'Reported Date', 'Nama LOP', 'STO', 'Branch', 'Area', 'Program', 'Segmen', 'Budget Type', 'Status Dompis', 'Status AISS', 'BOQ', 'Jumlah Item BOQ', 'Nilai BOQ', 'Deskripsi Pekerjaan', 'Dibuat Oleh', 'Tanggal Dibuat (WIB)'];
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if ($value !== null && ($cell->getRow() === 1 || ! in_array($cell->getColumn(), ['C', 'N', 'O', 'R'], true))) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function columnWidths(): array
    {
        return ['A' => 24, 'B' => 26, 'C' => 18, 'D' => 55, 'E' => 14, 'F' => 25, 'G' => 12, 'H' => 25, 'I' => 25, 'J' => 16, 'K' => 23, 'L' => 25, 'M' => 24, 'N' => 20, 'O' => 24, 'P' => 65, 'Q' => 26, 'R' => 26];
    }

    public function styles(Worksheet $sheet): array
    {
        $last = $sheet->getHighestRow();
        $sheet->setShowGridlines(false);
        $sheet->freezePane('C2');
        $sheet->setAutoFilter('A1:R'.$last);
        $sheet->getStyle('A1:R'.$last)->getFont()->setName('Arial')->setSize(11);
        $sheet->getStyle('A1:R'.$last)->getAlignment()->setVertical('center');
        $sheet->getRowDimension(1)->setRowHeight(30);
        if ($last > 1) {
            $sheet->getStyle('A2:B'.$last)->getNumberFormat()->setFormatCode('@');
            $sheet->getStyle('A2:B'.$last)->getAlignment()->setHorizontal('left');
            $sheet->getStyle('D2:M'.$last)->getNumberFormat()->setFormatCode('@');
            $sheet->getStyle('D2:M'.$last)->getAlignment()->setHorizontal('left');
            $sheet->getStyle('P2:Q'.$last)->getAlignment()->setHorizontal('left');
            $sheet->getStyle('C2:C'.$last)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            $sheet->getStyle('N2:N'.$last)->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle('O2:O'.$last)->getNumberFormat()->setFormatCode('"Rp" #,##0');
            $sheet->getStyle('R2:R'.$last)->getNumberFormat()->setFormatCode('dd/mm/yyyy hh:mm');
            foreach (['D', 'P'] as $column) {
                $sheet->getStyle($column.'2:'.$column.$last)->getAlignment()->setWrapText(true);
            }
        }

        return [1 => [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '1E293B']],
            'alignment' => ['horizontal' => 'center'],
        ]];
    }

    public function title(): string
    {
        return 'Data LOP';
    }
}

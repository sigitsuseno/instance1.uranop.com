<?php

namespace App\Modules\Attendance\Exports;

use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class EmployeeOvertimeRosterExport implements FromArray, WithHeadings, WithStrictNullComparison, WithStyles, WithColumnWidths, WithEvents
{
    protected array $rows;
    protected array $dates;
    protected string $periodLabel;

    public function __construct(array $rows, array $dates, string $periodLabel)
    {
        $this->rows = $rows;
        $this->dates = $dates;
        $this->periodLabel = $periodLabel;
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        $days = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];

        $row1 = ['ROSTER ABSENSI & LEMBUR'];
        $row2 = ['PERIODE: '.strtoupper($this->periodLabel)];
        $row3 = [''];

        $headers = ['Nama Karyawan', 'NIP'];
        foreach ($this->dates as $date) {
            $d = Carbon::parse($date);
            $label = $d->format('d/m').' '.$days[$d->format('w')];
            $headers[] = $label;
            $headers[] = $label.' OT';
        }

        return [$row1, $row2, $row3, $headers];
    }

    public function columnWidths(): array
    {
        $widths = ['A' => 37, 'B' => 10];

        $lastCol = $this->lastColumn();
        $col = 'C';
        while (true) {
            $widths[$col] = 10;
            if ($col === $lastCol) {
                break;
            }
            $col++;
        }

        return $widths;
    }

    public function styles(Worksheet $sheet)
    {
        return [];
    }

    public function registerEvents(): array
    {
        $lastCol = $this->lastColumn();
        $dataStartRow = 5;
        $lastRow = count($this->rows) + $dataStartRow - 1;

        return [
            AfterSheet::class => function (AfterSheet $event) use ($lastCol, $dataStartRow, $lastRow) {
                $sheet = $event->sheet->getDelegate();

                $sheet->getStyle("A4:{$lastCol}4")->getFont()->setBold(true)->setSize(10);
                $sheet->getStyle("A4:{$lastCol}4")->getFill()
                    ->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE8EAED');
                $sheet->getStyle("A4:{$lastCol}4")->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                if (count($this->rows) > 0) {
                    $sheet->getStyle("A4:{$lastCol}{$lastRow}")->getBorders()
                        ->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

                    $col = 'C';
                    while (true) {
                        $sheet->getStyle("{$col}{$dataStartRow}:{$col}{$lastRow}")
                            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                        if ($col === $lastCol) {
                            break;
                        }
                        $col++;
                    }
                }
            },
        ];
    }

    protected function lastColumn(): string
    {
        return Coordinate::stringFromColumnIndex(2 + (count($this->dates) * 2));
    }
}

<?php

namespace App\Modules\Attendance\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class AbsensiDetailExport implements FromArray, WithTitle, WithColumnWidths, WithEvents
{
    protected array $rows;

    public function __construct(array $rows)
    {
        $this->rows = array_values($rows);
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function title(): string
    {
        return 'Detail Absensi';
    }

    public function columnWidths(): array
    {
        return [
            'A' => 8.284,
            'B' => 36.277,
            'C' => 20.138,
            'D' => 12.568,
            'E' => 13.568,
            'F' => 11.569,
            'G' => 12.854,
        ];
    }

    /**
     * Format menit menjadi jam. Daily cells memakai '-' saat 0,
     * sedangkan baris TOTAL memakai '0 jam' (mengikuti file acuan).
     */
    public static function formatHours(?int $minutes, bool $dashOnZero = true): string
    {
        $minutes = (int) $minutes;

        if ($minutes === 0) {
            return $dashOnZero ? '-' : '0 jam';
        }

        $hours = rtrim(rtrim(number_format($minutes / 60, 2, '.', ''), '0'), '.');

        return $hours . ' jam';
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastCol = 'F';
                $headerRow = null;

                foreach ($this->rows as $index => $row) {
                    $excelRow = $index + 1;

                    if (($row[0] ?? null) === 'NIP') {
                        $headerRow = $excelRow;

                        $sheet->getStyle("A{$excelRow}:{$lastCol}{$excelRow}")->getFont()
                            ->setName('Calibri')->setSize(10)->setBold(true);
                        $sheet->getStyle("A{$excelRow}:{$lastCol}{$excelRow}")->getFill()
                            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE5E7EB');
                        $sheet->getStyle("A{$excelRow}:{$lastCol}{$excelRow}")->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                            ->setVertical(Alignment::VERTICAL_CENTER);
                        $sheet->getRowDimension($excelRow)->setRowHeight(20);

                        continue;
                    }

                    if (($row[0] ?? null) !== 'TOTAL') {
                        continue;
                    }

                    if ($headerRow !== null) {
                        $sheet->getStyle("A{$headerRow}:{$lastCol}{$excelRow}")->getFont()
                            ->setName('Calibri')->setSize(10);
                        $sheet->getStyle("A{$headerRow}:{$lastCol}{$excelRow}")->getBorders()
                            ->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

                        $firstDataRow = $headerRow + 1;
                        $lastDataRow = $excelRow - 1;

                        if ($lastDataRow >= $firstDataRow) {
                            $sheet->getStyle("A{$firstDataRow}:A{$lastDataRow}")->getAlignment()
                                ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                                ->setVertical(Alignment::VERTICAL_BOTTOM);
                            $sheet->getStyle("D{$firstDataRow}:G{$lastDataRow}")->getAlignment()
                                ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                                ->setVertical(Alignment::VERTICAL_BOTTOM);
                        }
                    }

                    $sheet->getStyle("A{$excelRow}:G{$excelRow}")->getFont()
                        ->setName('Calibri')->setSize(10)->setBold(true);
                    $sheet->getStyle("A{$excelRow}:G{$excelRow}")->getFill()
                        ->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF3F4F6');
                    $sheet->getStyle("A{$excelRow}:G{$excelRow}")->getAlignment()
                        ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                        ->setVertical(Alignment::VERTICAL_BOTTOM);
                    $sheet->getRowDimension($excelRow)->setRowHeight(22);
                    $sheet->mergeCells("A{$excelRow}:E{$excelRow}");

                    $headerRow = null;
                }
            },
        ];
    }
}

<?php

namespace App\Modules\Leave\Exports;

use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

/**
 * Export rekap cuti bulanan — meniru bentuk berkas
 * sample_data/REKAP CUTI 2026-2027 .xlsx (sheet REKAP CUTI).
 *
 * Data disiapkan oleh App\Modules\Leave\Services\LeaveRecapService.
 */
class LeaveRecapExport implements FromArray, WithColumnWidths, WithEvents, WithTitle
{
    private const NOTES = [
        '> Suami/isteri, orang tua/mertua atau anak atau menantu meninggal dunia: 2 hari',
        '> Anggota keluarga dalam satu rumah meninggal dunia (Diluar suami,istri,anak,mertua) : 1 hari',
        '> Hajatan, Khitan, Baptis : 2 hari',
    ];

    private const PP_WIDTHS = [8.57, 10, 10, 8, 9.14];

    /** @var array<int, array<int, mixed>> */
    private array $rows = [];

    /** @var array<int, array{header_row: int, data_end: int}> */
    private array $blocks = [];

    private int $monthCount;

    /** Kolom pertama PP (1-based). */
    private int $ppStartIndex;

    private string $lastMonthCol;

    private string $lastCol;

    public function __construct(private array $data)
    {
        $this->monthCount = max(1, count($data['months']));
        $this->ppStartIndex = 9 + $this->monthCount;
        $this->lastMonthCol = Coordinate::stringFromColumnIndex(8 + $this->monthCount);
        $this->lastCol = Coordinate::stringFromColumnIndex(8 + $this->monthCount + 5);

        $this->buildRows();
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function title(): string
    {
        return 'REKAP CUTI';
    }

    public function columnWidths(): array
    {
        $widths = [
            'A' => 5.57, 'B' => 6.14, 'C' => 39.71, 'D' => 19,
            'E' => 17.86, 'F' => 7.86, 'G' => 8.57, 'H' => 8.57,
        ];

        for ($i = 0; $i < $this->monthCount; $i++) {
            $widths[Coordinate::stringFromColumnIndex(9 + $i)] = 6.14;
        }

        for ($j = 0; $j < 5; $j++) {
            $widths[Coordinate::stringFromColumnIndex($this->ppStartIndex + $j)] = self::PP_WIDTHS[$j];
        }

        return $widths;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastRow = max(count($this->rows), 4);

                $sheet->getStyle('A1:'.$this->lastCol.$lastRow)->getFont()
                    ->setName('Calibri')
                    ->setSize(10);

                $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(18);
                $sheet->getStyle('A2')->getFont()->setName('Arial')->setBold(true)->setSize(11);
                $sheet->getStyle('F1:F3')->getFont()->setName('Arial')->setBold(true)->setSize(8);
                $sheet->getStyle('E4')->getNumberFormat()->setFormatCode('DD/MM/YYYY');
                $sheet->getStyle('P1')->getFont()->setBold(true)->setSize(14);
                $sheet->getStyle('P1')->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER)
                    ->setWrapText(true);
                $sheet->mergeCells('P1:S3');

                foreach ([1 => 23.25, 2 => 18.75, 3 => 21.75, 4 => 21.75] as $row => $height) {
                    $sheet->getRowDimension($row)->setRowHeight($height);
                }

                foreach ($this->blocks as $block) {
                    $this->styleBlock($sheet, $block['header_row'], $block['data_end']);
                }

                $sheet->getPageSetup()
                    ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                    ->setFitToWidth(1)
                    ->setFitToHeight(0);
            },
        ];
    }

    private function styleBlock($sheet, int $headerRow, int $dataEnd): void
    {
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'H'] as $column) {
            $sheet->mergeCells("{$column}{$headerRow}:{$column}".($headerRow + 2));
        }
        $sheet->mergeCells("G{$headerRow}:G".($headerRow + 1));
        $sheet->mergeCells("I{$headerRow}:{$this->lastMonthCol}{$headerRow}");

        $ppStartCol = Coordinate::stringFromColumnIndex($this->ppStartIndex);
        $sheet->mergeCells("{$ppStartCol}{$headerRow}:{$this->lastCol}{$headerRow}");

        for ($i = 0; $i < $this->monthCount; $i++) {
            $column = Coordinate::stringFromColumnIndex(9 + $i);
            $sheet->mergeCells("{$column}".($headerRow + 1).":{$column}".($headerRow + 2));
        }

        for ($j = 0; $j < 5; $j++) {
            $column = Coordinate::stringFromColumnIndex($this->ppStartIndex + $j);
            $sheet->mergeCells("{$column}".($headerRow + 1).":{$column}".($headerRow + 2));
        }

        $sheet->getStyle("A{$headerRow}:{$this->lastCol}".($headerRow + 2))->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN],
            ],
        ]);

        $dataStart = $headerRow + 3;

        if ($dataEnd >= $dataStart) {
            $dataRange = "A{$dataStart}:{$this->lastCol}{$dataEnd}";
            $sheet->getStyle($dataRange)->applyFromArray([
                'borders' => [
                    'allBorders' => ['borderStyle' => Border::BORDER_THIN],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ]);
            $sheet->getStyle("C{$dataStart}:D{$dataEnd}")->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_LEFT);
            $sheet->getStyle("E{$dataStart}:E{$dataEnd}")->getNumberFormat()
                ->setFormatCode('DD/MM/YYYY');

            for ($row = $dataStart; $row <= $dataEnd; $row++) {
                $sheet->getRowDimension($row)->setRowHeight(15);
            }
        }

        $sheet->getRowDimension($headerRow)->setRowHeight(15);
        $sheet->getRowDimension($headerRow + 1)->setRowHeight(21.75);
        $sheet->getRowDimension($headerRow + 2)->setRowHeight(16.5);
    }

    private function buildRows(): void
    {
        $sections = $this->data['sections'];
        $firstLabel = $sections[0]['label'] ?? '';

        $row1 = $this->blankRow();
        $row1[0] = $this->data['company'] ?? '';
        $row1[5] = self::NOTES[0];
        $row1[15] = 'UU NO 6 TH 2023';

        $row2 = $this->blankRow();
        $row2[0] = $this->data['title'];
        $row2[5] = self::NOTES[1];

        $row3 = $this->blankRow();
        $row3[0] = $firstLabel;
        $row3[5] = self::NOTES[2];

        $row4 = $this->blankRow();
        $row4[4] = Date::PHPToExcel($this->data['print_date']);

        $this->rows = [$row1, $row2, $row3, $row4];

        foreach ($sections as $index => $section) {
            if ($index > 0) {
                $this->rows[] = $this->blankRow();

                $labelRow = $this->blankRow();
                $labelRow[0] = $section['label'];
                $this->rows[] = $labelRow;
            }

            $headerRow = count($this->rows) + 1;

            $this->rows[] = $this->headerRowOne();
            $this->rows[] = $this->headerRowTwo();
            $this->rows[] = $this->headerRowThree();

            foreach ($section['rows'] as $row) {
                $this->rows[] = $this->dataRow($row);
            }

            $this->blocks[] = [
                'header_row' => $headerRow,
                'data_end' => count($this->rows),
            ];
        }
    }

    private function blankRow(): array
    {
        return array_fill(0, 8 + $this->monthCount + 5, '');
    }

    private function headerRowOne(): array
    {
        $row = $this->blankRow();
        $row[0] = 'No';
        $row[1] = 'ID';
        $row[2] = 'Nama';
        $row[3] = 'Divisi';
        $row[4] = 'Tgl masuk';
        $row[5] = 'MASA KERJA';
        $row[6] = 'Hak Cuti';
        $row[7] = 'SISA CUTI';
        $row[8] = 'Rekap Penggunaan Cuti Tahunan (12)';
        $row[$this->ppStartIndex - 1] = 'PERATURAN PERUSAHAAN (PP)';

        return $row;
    }

    private function headerRowTwo(): array
    {
        $row = $this->blankRow();

        foreach ($this->data['months'] as $index => $month) {
            $row[8 + $index] = $month['label'];
        }

        foreach ($this->data['pp_columns'] as $index => $column) {
            $row[$this->ppStartIndex - 1 + $index] = $column['label'];
        }

        return $row;
    }

    private function headerRowThree(): array
    {
        $row = $this->blankRow();
        $row[6] = $this->data['default_quota'] ?? '';

        foreach ($this->data['pp_columns'] as $index => $column) {
            $row[$this->ppStartIndex - 1 + $index] = $column['days'];
        }

        return $row;
    }

    private function dataRow(array $data): array
    {
        $row = $this->blankRow();

        $row[0] = $data['no'];
        $row[1] = $data['nip'];
        $row[2] = $data['name'];
        $row[3] = $data['position'];
        $row[4] = $data['join_date'] ? Date::PHPToExcel(Carbon::parse($data['join_date'])) : '';
        $row[5] = $data['months_of_service'] ?? '';
        $row[6] = (float) $data['quota'];
        $row[7] = (float) $data['balance'];

        foreach ($this->data['months'] as $index => $month) {
            $value = (int) ($data['monthly'][$month['key']] ?? 0);
            $row[8 + $index] = $value > 0 ? $value : '';
        }

        foreach ($this->data['pp_columns'] as $index => $column) {
            $value = (int) ($data['pp'][$column['key']] ?? 0);
            $row[$this->ppStartIndex - 1 + $index] = $value > 0 ? $value : '';
        }

        return $row;
    }
}

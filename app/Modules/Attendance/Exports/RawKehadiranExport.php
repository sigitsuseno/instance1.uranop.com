<?php

namespace App\Modules\Attendance\Exports;

use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

/**
 * Export Raw Kehadiran — meniru bentuk berkas
 * sample_data/25 APRIL-24 MEI'26.xlsx:
 *
 *   Baris 1: Pegawai (A–F) | Data scanlog (G–K)
 *   Baris 2: PIN | NIP | Nama | Jabatan | Departemen | Kantor |
 *            Tanggal | Scan 1 | Scan 2 | Scan 3 | Scan 4
 */
class RawKehadiranExport implements FromArray, WithColumnWidths, WithCustomValueBinder, WithEvents, WithHeadings, WithTitle
{
    private const LAST_COL = 'K';
    private const FIRST_DATA_ROW = 3;

    /** PIN/NIP ditulis sebagai teks agar nol di depan tidak hilang. */
    private const TEXT_COLUMNS = ['A', 'B'];

    public function __construct(private array $rows, private string $sheetTitle)
    {
        $this->sheetTitle = mb_substr($this->sheetTitle, 0, 31);
    }

    public function bindValue(Cell $cell, $value)
    {
        if (in_array($cell->getColumn(), self::TEXT_COLUMNS, true)) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return (new DefaultValueBinder)->bindValue($cell, $value);
    }

    public function title(): string
    {
        return $this->sheetTitle;
    }

    public function headings(): array
    {
        return [
            ['Pegawai', '', '', '', '', '', 'Data scanlog', '', '', '', ''],
            ['PIN', 'NIP', 'Nama', 'Jabatan', 'Departemen', 'Kantor', 'Tanggal', 'Scan 1', 'Scan 2', 'Scan 3', 'Scan 4'],
        ];
    }

    public function array(): array
    {
        return array_map(function (array $row) {
            return [
                $row['pin'],
                $row['nip'],
                $row['name'],
                $row['position'],
                $row['department'],
                '',
                Carbon::parse($row['date'])->format('d-m-Y'),
                ...array_pad($row['scans'], 4, ''),
            ];
        }, $this->rows);
    }

    public function columnWidths(): array
    {
        // Mengikuti sample: kolom Pegawai (A–G) lebar 14, scanlog (H–K) lebar 7.
        return [
            'A' => 14, 'B' => 14, 'C' => 14, 'D' => 14, 'E' => 14, 'F' => 14, 'G' => 14,
            'H' => 7, 'I' => 7, 'J' => 7, 'K' => 7,
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastRow = max($sheet->getHighestRow(), self::FIRST_DATA_ROW - 1);

                $sheet->getStyle('A1:'.self::LAST_COL.$lastRow)->applyFromArray([
                    'font' => [
                        'name' => 'Segoe UI',
                        'size' => 8,
                    ],
                ]);

                $sheet->getStyle('A1:'.self::LAST_COL.'1')->getFont()->setBold(true);
                $sheet->getStyle('A1:'.self::LAST_COL.'2')
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                if ($lastRow >= self::FIRST_DATA_ROW) {
                    $sheet->getStyle('A2:'.self::LAST_COL.$lastRow)->getBorders()
                        ->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
                }
            },
        ];
    }
}

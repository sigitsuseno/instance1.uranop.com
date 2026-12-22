<?php

namespace App\Modules\Employee\Exports;

use App\Modules\Employee\Models\EmployeeSalary;
use DateTimeInterface;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Export riwayat gaji karyawan (/admin/employees/salaries).
 *
 * Bentuk berkas mengikuti sample_data/template_gaji.xlsx:
 *   Baris 1 : judul "Gaji Karyawan" (merge A1:H1)
 *   Baris 2 : NIP | NAMA | GAJI POKOK | TUNJANGAN | PREMI | INSENTIF |
 *             TANGGAL EFEKTIF | END_DATE
 *   Baris 3 : data, satu baris = satu record gaji
 *
 * Catatan pemetaan:
 *   - "TUNJANGAN" diambil dari kolom `tunjangan`.
 *   - "INSENTIF" belum punya kolom di tabel `employee_salaries`, jadi selalu
 *     ditulis 0 supaya bentuk berkasnya tetap sama.
 *   - Filter yang sedang aktif di halaman (pencarian, tipe perubahan, status)
 *     ikut dipakai, sehingga yang diexport sama dengan yang terlihat.
 */
class EmployeeSalaryExport implements FromQuery, WithColumnFormatting, WithColumnWidths, WithCustomStartCell, WithCustomValueBinder, WithEvents, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    private const LAST_COL = 'H';
    private const HEADING_ROW = 2;

    /**
     * NIP ditulis sebagai teks: bisa berawalan nol. Tanpa ini Excel
     * mengubahnya menjadi angka.
     */
    private const TEXT_COLUMNS = ['A'];

    protected array $filters;

    public function __construct(array $filters = [])
    {
        $this->filters = $filters;
    }

    public function title(): string
    {
        return 'Gaji Karyawan';
    }

    public function startCell(): string
    {
        return 'A'.self::HEADING_ROW;
    }

    /**
     * Tanggal dikirim sebagai serial number Excel agar format kolom G/H
     * (dd-mm-yyyy) benar-benar dipakai dan tidak muncul jam.
     */
    public function bindValue(Cell $cell, $value)
    {
        if (in_array($cell->getColumn(), self::TEXT_COLUMNS, true)) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        if ($value instanceof DateTimeInterface) {
            $cell->setValueExplicit(ExcelDate::PHPToExcel($value), DataType::TYPE_NUMERIC);

            return true;
        }

        return (new DefaultValueBinder)->bindValue($cell, $value);
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_TEXT,
            'C' => '#,##0',
            'D' => '#,##0',
            'E' => '#,##0',
            'F' => '#,##0',
            'G' => 'dd-mm-yyyy',
            'H' => 'dd-mm-yyyy',
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 12,
            'B' => 34,
            'C' => 14,
            'D' => 16,
            'E' => 14,
            'F' => 13,
            'G' => 16,
            'H' => 14,
        ];
    }

    public function query()
    {
        $filters = $this->filters;

        $query = EmployeeSalary::query()
            ->with('employee')
            // Join hanya untuk pengurutan nama; baris gaji milik karyawan yang
            // sudah di-soft-delete tidak ikut diexport.
            ->join('employees', 'employees.id', '=', 'employee_salaries.employee_id')
            ->whereNull('employees.deleted_at')
            ->select('employee_salaries.*');

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->whereHas('employee', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('employee_code', 'like', "%{$search}%")
                    ->orWhere('nik', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['employee_id'])) {
            $query->where('employee_salaries.employee_id', $filters['employee_id']);
        }

        if (! empty($filters['change_type'])) {
            $query->where('employee_salaries.change_type', $filters['change_type']);
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('employee_salaries.is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        return $query
            ->orderBy('employees.name')
            ->orderByDesc('employee_salaries.effective_date')
            ->orderByDesc('employee_salaries.id');
    }

    public function headings(): array
    {
        return [
            'NIP',
            'NAMA',
            'GAJI POKOK',
            'TUNJANGAN',
            'PREMI',
            'INSENTIF',
            'TANGGAL EFEKTIF',
            'END_DATE',
        ];
    }

    public function map($salary): array
    {
        $employee = $salary->employee;

        return [
            $employee?->nip ?: ($employee?->employee_code ?? ''),
            $employee?->name ?? '',
            (float) $salary->base_salary,
            (float) $salary->tunjangan,
            (float) $salary->premi,
            0,
            $salary->effective_date,
            $salary->end_date,
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                $lastRow = max($sheet->getHighestRow(), self::HEADING_ROW);

                // Judul di baris 1, digabung selebar tabel.
                $sheet->setCellValue('A1', 'Gaji Karyawan');
                $sheet->mergeCells('A1:'.self::LAST_COL.'1');
                $sheet->getStyle('A1:'.self::LAST_COL.'1')->applyFromArray([
                    'font' => [
                        'name' => 'Calibri',
                        'size' => 14,
                        'bold' => true,
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(24);

                $headingRow = self::HEADING_ROW;
                $sheet->getStyle('A'.$headingRow.':'.self::LAST_COL.$headingRow)->applyFromArray([
                    'font' => [
                        'name' => 'Calibri',
                        'size' => 11,
                        'bold' => true,
                        'color' => ['rgb' => '000000'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => 'D9E1F2'],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                        'wrapText' => true,
                    ],
                ]);

                $lastCell = self::LAST_COL.$lastRow;
                $sheet->getStyle('A'.$headingRow.':'.$lastCell)->applyFromArray([
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => 'BFBFBF'],
                        ],
                    ],
                ]);

                if ($lastRow > $headingRow) {
                    $dataFirst = $headingRow + 1;
                    $sheet->getStyle('A'.$dataFirst.':'.$lastCell)->applyFromArray([
                        'font' => [
                            'name' => 'Calibri',
                            'size' => 11,
                        ],
                        'alignment' => [
                            'vertical' => Alignment::VERTICAL_CENTER,
                        ],
                    ]);

                    $alignments = [
                        'A' => Alignment::HORIZONTAL_LEFT,
                        'B' => Alignment::HORIZONTAL_LEFT,
                        'C' => Alignment::HORIZONTAL_RIGHT,
                        'D' => Alignment::HORIZONTAL_RIGHT,
                        'E' => Alignment::HORIZONTAL_RIGHT,
                        'F' => Alignment::HORIZONTAL_RIGHT,
                        'G' => Alignment::HORIZONTAL_CENTER,
                        'H' => Alignment::HORIZONTAL_CENTER,
                    ];

                    foreach ($alignments as $column => $horizontal) {
                        $sheet->getStyle("{$column}{$dataFirst}:{$column}{$lastRow}")
                            ->getAlignment()->setHorizontal($horizontal);
                    }
                }

                $sheet->getStyle('A'.$headingRow.':'.self::LAST_COL.$headingRow)
                    ->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

                // Header tetap terlihat saat scroll.
                $sheet->freezePane('A'.($headingRow + 1));
            },
        ];
    }
}

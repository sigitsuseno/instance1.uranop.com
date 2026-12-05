<?php

namespace App\Modules\Employee\Exports;

use App\Modules\Employee\Models\EmployeeSalary;
use DateTimeInterface;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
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
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

/**
 * Export riwayat gaji karyawan (/admin/employees/salaries).
 *
 * Satu baris = satu record gaji, dengan kolom mengikuti template berkas
 * gaji yang dipakai HR:
 *   NIP | Gaji Pokok | Tunjangan Skill | Insentive | Premi |
 *   Tanggal Efektif | Tanggal Akhir | Nomer Surat | Alasan
 *
 * Catatan pemetaan:
 *   - "Tunjangan Skill" diambil dari kolom `tunjangan`.
 *   - "Insentive" belum punya kolom di tabel `employee_salaries`, jadi selalu
 *     ditulis 0 supaya bentuk berkasnya tetap sama.
 *   - Filter yang sedang aktif di halaman (pencarian, tipe perubahan, status)
 *     ikut dipakai, sehingga yang diexport sama dengan yang terlihat.
 */
class EmployeeSalaryExport implements FromQuery, WithColumnFormatting, WithColumnWidths, WithCustomValueBinder, WithEvents, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    private const LAST_COL = 'I';

    /**
     * NIP dan Nomer Surat ditulis sebagai teks: NIP bisa berawalan nol dan
     * nomor surat memuat garis miring. Tanpa ini Excel mengubahnya menjadi
     * angka/tanggal.
     */
    private const TEXT_COLUMNS = ['A', 'H'];

    protected array $filters;

    public function __construct(array $filters = [])
    {
        $this->filters = $filters;
    }

    public function title(): string
    {
        return 'GAJI KARYAWAN';
    }

    /**
     * Tanggal dikirim sebagai serial number Excel agar format kolom F/G
     * (DD/MM/YYYY) benar-benar dipakai dan tidak muncul jam.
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
            'B' => '#,##0',
            'C' => '#,##0',
            'D' => '#,##0',
            'E' => '#,##0',
            'F' => NumberFormat::FORMAT_DATE_DDMMYYYY,
            'G' => NumberFormat::FORMAT_DATE_DDMMYYYY,
            'H' => NumberFormat::FORMAT_TEXT,
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 18,
            'B' => 16,
            'C' => 16,
            'D' => 16,
            'E' => 16,
            'F' => 14,
            'G' => 14,
            'H' => 26,
            'I' => 40,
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
            'Gaji Pokok',
            'Tunjangan Skill',
            'Insentive',
            'Premi',
            'Tanggal Efektif',
            'Tanggal Akhir',
            'Nomer Surat',
            'Alasan',
        ];
    }

    public function map($salary): array
    {
        $employee = $salary->employee;

        return [
            $employee?->nip ?: ($employee?->employee_code ?? ''),
            (float) $salary->base_salary,
            (float) $salary->tunjangan,
            0,
            (float) $salary->premi,
            $salary->effective_date,
            $salary->end_date,
            $salary->letter_number ?? '',
            $salary->reason ?? '',
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                $lastRow = max($sheet->getHighestRow(), 1);

                $sheet->getStyle('A1:'.self::LAST_COL.'1')->applyFromArray([
                    'font' => [
                        'size' => 10,
                        'bold' => true,
                        'color' => ['rgb' => 'FFFFFF'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => '4472C4'],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                        'wrapText' => true,
                    ],
                ]);

                $sheet->getRowDimension(1)->setRowHeight(20);

                $sheet->getStyle('A1:'.self::LAST_COL.$lastRow)->applyFromArray([
                    'font' => [
                        'size' => 10,
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => '000000'],
                        ],
                    ],
                ]);

                if ($lastRow >= 2) {
                    $sheet->getStyle('A2:'.self::LAST_COL.$lastRow)
                        ->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

                    $alignments = [
                        'A' => Alignment::HORIZONTAL_LEFT,
                        'B' => Alignment::HORIZONTAL_RIGHT,
                        'C' => Alignment::HORIZONTAL_RIGHT,
                        'D' => Alignment::HORIZONTAL_RIGHT,
                        'E' => Alignment::HORIZONTAL_RIGHT,
                        'F' => Alignment::HORIZONTAL_CENTER,
                        'G' => Alignment::HORIZONTAL_CENTER,
                        'H' => Alignment::HORIZONTAL_LEFT,
                        'I' => Alignment::HORIZONTAL_LEFT,
                    ];

                    foreach ($alignments as $column => $horizontal) {
                        $sheet->getStyle("{$column}2:{$column}{$lastRow}")
                            ->getAlignment()->setHorizontal($horizontal);
                    }
                }

                // Siap cetak: landscape folio, header berulang di tiap halaman.
                $sheet->getPageSetup()
                    ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                    ->setPaperSize(PageSetup::PAPERSIZE_FOLIO)
                    ->setFitToWidth(1)
                    ->setFitToHeight(0);
                $sheet->getPageSetup()->setFitToPage(true);
                $sheet->getPageMargins()->setTop(0.5)->setRight(0.3)->setBottom(0.5)->setLeft(0.3);

                $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 1);
                $sheet->freezePane('A2');
            },
        ];
    }
}

<?php

namespace App\Modules\Employee\Imports;

use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeSalary;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Throwable;

/**
 * Import riwayat gaji karyawan (/admin/employees/salaries/import).
 *
 * Format berkas mengikuti sample_data/template_gaji.xlsx:
 *   Baris 1 : judul "Gaji Karyawan"
 *   Baris 2 : NIP | NAMA | GAJI POKOK | TUNJANGAN | PREMI | INSENTIF |
 *             TANGGAL EFEKTIF | END_DATE
 *   Baris 3 : data
 *
 * Semua baris disimpan sebagai riwayat. Status aktif (is_active) ditentukan
 * dari rentang tanggal terhadap hari ini: aktif jika effective_date <= hari ini
 * dan end_date kosong atau >= hari ini.
 */
class EmployeeSalaryImport implements ToCollection, WithHeadingRow
{
    protected const HEADING_ROW = 2;

    protected array $stats = [
        'total' => 0,
        'success' => 0,
        'failed' => 0,
    ];

    protected array $failed = [];
    protected array $employeeCache = [];

    public function headingRow(): int
    {
        return self::HEADING_ROW;
    }

    public function collection(Collection $rows)
    {
        $prepared = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + self::HEADING_ROW + 1;
            $data = $row instanceof Collection ? $row->toArray() : (array) $row;

            // Skip baris yang benar-benar kosong
            $isEmptyRow = true;
            foreach ($data as $value) {
                if ($value !== null && trim((string) $value) !== '') {
                    $isEmptyRow = false;
                    break;
                }
            }

            if ($isEmptyRow) {
                continue;
            }

            $this->stats['total']++;

            // Validasi NIP
            $nip = trim((string) ($data['nip'] ?? ''));
            if ($nip === '') {
                $this->stats['failed']++;
                $this->failed[] = [
                    'row' => $rowNumber,
                    'nik' => '-',
                    'errors' => ['NIP wajib diisi'],
                ];
                continue;
            }

            $employee = $this->resolveEmployee($nip);

            if (! $employee) {
                $this->stats['failed']++;
                $this->failed[] = [
                    'row' => $rowNumber,
                    'nik' => $nip,
                    'errors' => ["Karyawan dengan NIP/Employee Code {$nip} tidak ditemukan"],
                ];
                continue;
            }

            $prepared[] = [
                'row' => $rowNumber,
                'nip' => $nip,
                'employee' => $employee,
                'base_salary' => (float) ($data['gaji_pokok'] ?? 0),
                'tunjangan' => (float) ($data['tunjangan'] ?? $data['tunjangan_skill'] ?? 0),
                'allowance_meal' => (float) ($data['tunjangan_makan'] ?? 0),
                'premi' => (float) ($data['premi'] ?? 0),
                'letter_number' => trim((string) ($data['nomer_surat'] ?? '')),
                'reason' => trim((string) ($data['alasan'] ?? '')),
                'effective_date' => $this->parseDate($data['tanggal_efektif'] ?? null),
                'end_date' => $this->parseDate($data['end_date'] ?? $data['tanggal_akhir'] ?? null),
            ];
        }

        $today = Carbon::today();

        // Proses per karyawan, urut tanggal efektif, agar previous_basic_salary
        // dan change_type dihitung dari riwayat sebelumnya yang benar.
        $groups = collect($prepared)->groupBy(fn ($item) => $item['employee']->id);

        foreach ($groups as $items) {
            $ordered = $items->sortBy(function ($item) {
                return $item['effective_date']?->timestamp ?? PHP_INT_MAX;
            })->values();

            $employee = $ordered->first()['employee'];
            $created = 0;

            try {
                DB::beginTransaction();

                foreach ($ordered as $item) {
                    /** @var Carbon|null $effectiveDate */
                    $effectiveDate = $item['effective_date'];
                    /** @var Carbon|null $endDate */
                    $endDate = $item['end_date'];

                    $previous = $effectiveDate
                        ? EmployeeSalary::where('employee_id', $employee->id)
                            ->whereNotNull('effective_date')
                            ->where('effective_date', '<', $effectiveDate->toDateString())
                            ->orderByDesc('effective_date')
                            ->orderByDesc('id')
                            ->first()
                        : null;

                    $previousBasicSalary = $previous ? (float) $previous->base_salary : 0;
                    $baseSalary = $item['base_salary'];

                    if (! $previous) {
                        $changeType = 'initial';
                    } elseif ($baseSalary > $previousBasicSalary) {
                        $changeType = 'increase';
                    } elseif ($baseSalary < $previousBasicSalary) {
                        $changeType = 'decrease';
                    } else {
                        $changeType = 'adjustment';
                    }

                    EmployeeSalary::create([
                        'employee_id'           => $employee->id,
                        'base_salary'           => $baseSalary,
                        'tunjangan'             => $item['tunjangan'],
                        'allowance_meal'        => $item['allowance_meal'],
                        'premi'                 => $item['premi'],
                        'previous_basic_salary' => $previousBasicSalary,
                        'effective_date'        => $effectiveDate?->format('Y-m-d'),
                        'end_date'              => $endDate?->format('Y-m-d'),
                        'change_type'           => $changeType,
                        'letter_number'         => $item['letter_number'],
                        'reason'                => $item['reason'],
                        'is_active'             => $this->isActiveOn($effectiveDate, $endDate, $today),
                        'created_by'            => Auth::id(),
                    ]);

                    $created++;
                }

                // Samakan status aktif seluruh riwayat karyawan ini dengan
                // rentang tanggalnya masing-masing.
                $this->recomputeActive($employee->id, $today);

                DB::commit();
                $this->stats['success'] += $created;
            } catch (Throwable $e) {
                DB::rollBack();
                $this->stats['failed'] += $ordered->count();

                foreach ($ordered as $item) {
                    $this->failed[] = [
                        'row' => $item['row'],
                        'nik' => $item['nip'],
                        'errors' => [$e->getMessage()],
                    ];
                }

                Log::error('EmployeeSalaryImport error: ' . $e->getMessage(), [
                    'employee_id' => $employee->id,
                    'rows' => $ordered->pluck('row')->all(),
                ]);
            }
        }
    }

    protected function resolveEmployee(string $nip): ?Employee
    {
        if (! array_key_exists($nip, $this->employeeCache)) {
            $employee = Employee::where('employee_code', $nip)
                ->orWhere('nik', $nip)
                ->orWhere('nip', $nip)
                ->first();

            if (! $employee) {
                Log::warning("Employee lookup failed for nip/employee_code: '{$nip}'");
            }

            $this->employeeCache[$nip] = $employee;
        }

        return $this->employeeCache[$nip];
    }

    protected function isActiveOn(?Carbon $effectiveDate, ?Carbon $endDate, Carbon $today): bool
    {
        $starts = $effectiveDate === null || $effectiveDate->lte($today);
        $ends = $endDate === null || $endDate->gte($today);

        return $starts && $ends;
    }

    /**
     * Tandai riwayat gaji karyawan aktif/nonaktif berdasarkan tanggal hari ini.
     */
    protected function recomputeActive(int $employeeId, Carbon $today): void
    {
        $todayStr = $today->toDateString();

        EmployeeSalary::where('employee_id', $employeeId)
            ->where(function ($q) use ($todayStr) {
                $q->where('effective_date', '>', $todayStr)
                    ->orWhere('end_date', '<', $todayStr);
            })
            ->update([
                'is_active' => false,
                'updated_at' => now(),
            ]);

        EmployeeSalary::where('employee_id', $employeeId)
            ->where(function ($q) use ($todayStr) {
                $q->whereNull('effective_date')
                    ->orWhere('effective_date', '<=', $todayStr);
            })
            ->where(function ($q) use ($todayStr) {
                $q->whereNull('end_date')
                    ->orWhere('end_date', '>=', $todayStr);
            })
            ->update([
                'is_active' => true,
                'updated_at' => now(),
            ]);
    }

    protected function parseDate($value): ?Carbon
    {
        if (empty($value)) {
            return null;
        }

        try {
            if (is_numeric($value)) {
                return Carbon::instance(Date::excelToDateTimeObject($value))->startOfDay();
            }

            return Carbon::parse($value)->startOfDay();
        } catch (\Exception $e) {
            return null;
        }
    }

    public function getResult(): array
    {
        if (count($this->failed) > 0) {
            Log::warning('Salary Import Failed Rows', $this->failed);
        }

        return [
            'stats' => $this->stats,
            'failed' => $this->failed,
        ];
    }
}

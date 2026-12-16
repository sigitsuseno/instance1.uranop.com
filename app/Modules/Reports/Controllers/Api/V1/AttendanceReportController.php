<?php

namespace App\Modules\Reports\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Attendance\Models\AttendancePrepare;
use App\Modules\Attendance\Models\EmployeeOvertime;
use App\Modules\Employee\Models\Employee;
use App\Modules\KaryawanTitipan\Models\KaryawanTitipan;
use App\Modules\KaryawanTitipan\Models\KaryawanTitipanRoster;
use App\Modules\Payroll\Models\PayPeriod;
use App\Modules\Schedule\Models\Holiday;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AttendanceReportController extends Controller
{
    /**
     * Laporan Kehadiran — API Matrix Roster Harian.
     */
    public function index(Request $request)
    {
        $data = $this->buildData($request);

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }

    /**
     * GET /api/v1/laporan/kehadiran/export
     * Export matrix kehadiran ke Excel.
     */
    public function export(Request $request)
    {
        $data = $this->buildData($request);

        $period = PayPeriod::find($request->integer('period_id'));
        $label = $period ? $period->name : 'Laporan_Kehadiran';
        $filename = 'Laporan_Kehadiran_' . str_replace(' ', '_', $label) . '.xlsx';

        // Group into 3 sections (same as frontend)
        $kelompok = [
            'A. JAKARTA'  => ['GRP-JKT'],
            'B. ALL IN'   => ['GRP-ALLIN', 'GRP-GD', 'GRP-SPR', 'GRP-SPC'],
            'C. PRINTING' => ['GRP-PS1', 'GRP-SS'],
        ];

        $sections = [];
        foreach ($kelompok as $labelSection => $codes) {
            $sectionData = $data['records']->filter(fn($r) =>
                !empty($r['group_codes']) && array_intersect($r['group_codes'], $codes)
            )->values()->toArray();

            $sections[] = [
                'label' => $labelSection,
                'data'  => $sectionData,
            ];
        }

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Modules\Reports\Exports\AttendanceMatrixExport(
                $sections,
                $data['dates'],
                $label
            ),
            $filename
        );
    }

    // ─── Shared Data Builder ────────────────────────────────────

    private function buildData(Request $request): array
    {
        $periodId = $request->integer('period_id');
        $groups   = $request->input('groups', []);

        // ── 1. Daftar periode
        $periods = PayPeriod::orderBy('start_date', 'desc')->get()
            ->map(fn(PayPeriod $p) => [
                'id'         => $p->id,
                'name'       => $p->name,
                'start_date' => $p->start_date->format('Y-m-d'),
                'end_date'   => $p->end_date->format('Y-m-d'),
            ])->values();

        // ── 2. Periode terpilih
        $period = $periodId
            ? PayPeriod::find($periodId)
            : PayPeriod::orderBy('start_date', 'desc')->first();

        if (! $period) {
            return [
                'periods' => $periods,
                'dates'   => [],
                'records' => collect(),
                'filters' => ['groups' => $groups, 'period_id' => $periodId],
            ];
        }

        $startDate = Carbon::parse($period->start_date);
        $endDate   = Carbon::parse($period->end_date);

        $today = Carbon::today();
        if ($endDate->gt($today)) {
            $endDate = $today;
        }

        // ── 3. Generate daftar tanggal
        $dates = [];
        $d = $startDate->copy();
        while ($d->lte($endDate)) {
            $dates[] = [
                'date'       => $d->format('Y-m-d'),
                'day'        => $d->format('d'),
                'day_name'   => $d->translatedFormat('D'),
                'is_weekend' => $d->isSunday(),
            ];
            $d->addDay();
        }

        $dateStrings = array_column($dates, 'date');

        // ── 4. Query att_prepares
        $prepares = AttendancePrepare::whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->get()->groupBy('employee_id');

        // ── 4a. Query employee_overtime (uang_makan, one record per day)
        $employeeOvertimes = EmployeeOvertime::whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->get()->groupBy('employee_id');

        // ── 5. Query karyawan
        $employees = Employee::query()
            ->activeInPeriod($startDate, $endDate)
            ->when(! empty($groups), fn($q) => $q->whereHas('groups', fn($gq) => $gq->whereIn('reference_code', $groups)))
            ->with(['groups'])
            ->orderBy('employee_code')
            ->get();

        // ── 6. Query hari libur
        $holidays = Holiday::whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->get()->keyBy(fn(Holiday $h) => $h->date->format('Y-m-d'));

        // ── 7. Bangun matrix records
        $records = $employees->map(function (Employee $employee) use ($prepares, $employeeOvertimes, $holidays, $dateStrings) {
            $empPrepares = $prepares->get($employee->id, collect())
                ->keyBy(fn(AttendancePrepare $p) => $p->date->format('Y-m-d'));

            $empOvertimes = $employeeOvertimes->get($employee->id, collect())
                ->keyBy(fn(EmployeeOvertime $eo) => $eo->date->format('Y-m-d'));

            $totalUangMakan = 0;
            $totalInsentif = 0;
            $attendance = [];
            foreach ($dateStrings as $dateStr) {
                $prep      = $empPrepares->get($dateStr);
                $eo        = $empOvertimes->get($dateStr);
                $holiday   = $holidays->get($dateStr);
                $carbon    = Carbon::parse($dateStr);
                $isWeekend = $carbon->isSunday();
                $isHoliday = $isWeekend || $holiday !== null;

                if ($prep) {
                    $status = $this->mapStatus($prep->status, $isWeekend, $holiday !== null);
                } else {
                    // Libur hanya untuk hari di luar Minggu; hari Minggu tetap Off
                    $status = $isWeekend ? 'Off' : ($holiday ? 'Libur' : '-');
                }

                // Uang Makan & Insentif dari tabel employee_overtime
                $uangMakan = $eo ? (float) $eo->nominal : 0;
                $insentif  = $eo ? (float) $eo->insentif : 0;

                $totalUangMakan += $uangMakan;
                $totalInsentif  += $insentif;

                $attendance[$dateStr] = [
                    'status'       => $status,
                    'is_holiday'   => $isHoliday,
                    'holiday_name' => $holiday?->name,
                    'lm'           => $prep?->lm ?? null,
                    'overtime'     => $prep?->overtime ?? null,
                    'uang_makan'   => $uangMakan,
                    'insentif'     => $insentif,
                ];
            }

            return [
                'id'               => $employee->id,
                'employee_code'    => $employee->employee_code,
                'name'             => $employee->name,
                'group_codes'      => $employee->groups->pluck('reference_code')->toArray(),
                'attendance'       => $attendance,
                'total_uang_makan' => $totalUangMakan,
                'total_insentif'   => $totalInsentif,
            ];
        });

        // ── 8. Karyawan Titipan → Section A. JAKARTA (hanya jika GRP-JKT dipilih)
        $includeTitipan = empty($groups) || in_array('GRP-JKT', $groups);

        if ($includeTitipan) {
            $titipanEmployees = KaryawanTitipan::where('status', 'aktif')->get();

            $titipanRecords = $titipanEmployees->map(function ($employee) use ($dateStrings, $startDate, $endDate) {
                $rosterRecords = KaryawanTitipanRoster::where('karyawan_titipan_id', $employee->id)
                    ->whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                    ->get()
                    ->keyBy(fn($r) => $r->date->format('Y-m-d'));

                $uangMakanRate = (int) ($employee->component['uang_makan'] ?? 0);
                $totalUangMakan = 0;
                $attendance = [];

                foreach ($dateStrings as $dateStr) {
                    $roster = $rosterRecords->get($dateStr);
                    $status = $this->mapTitipanStatus($roster?->status ?? '-');

                    $uangMakanDaily = ($status === 'H') ? $uangMakanRate : 0;
                    $totalUangMakan += $uangMakanDaily;

                    $attendance[$dateStr] = [
                        'status'     => $status,
                        'is_holiday' => false,
                        'uang_makan' => $uangMakanDaily,
                    ];
                }

                return [
                    'id'               => 'titipan_' . $employee->id,
                    'employee_code'    => $employee->employee_code,
                    'name'             => $employee->nama,
                    'group_codes'      => ['GRP-JKT'],
                    'attendance'       => $attendance,
                    'total_uang_makan' => $totalUangMakan,
                    'is_titipan'       => true,
                ];
            });

            // Gabungkan records reguler + titipan, lalu urutkan per employee_code
            // (termasuk titipan) supaya tiap section di UI dan export terurut sama.
            $records = $records->concat($titipanRecords)
                ->sortBy(fn ($r) => (string) $r['employee_code'], SORT_STRING)
                ->values();
        }

        return [
            'periods' => $periods,
            'dates'   => $dates,
            'records' => $records,
            'filters' => [
                'groups'    => $groups,
                'period_id' => $period->id,
            ],
        ];
    }

    // ─── Status Mapping ──────────────────────────────────────────

    private function mapStatus(string $statusRaw, bool $isWeekend, bool $isHolidayDate): string
    {
        // Libur hanya untuk hari di luar Minggu; hari Minggu tetap Off.
        $liburAtauOff = $isWeekend ? 'Off' : 'Libur';
        $isLiburDay = $isWeekend || $isHolidayDate;

        return match (true) {
            $statusRaw === 'hadir' && $isLiburDay => $liburAtauOff,
            $statusRaw === 'hadir'                => 'H',
            $statusRaw === 'absent'               => 'Alfa',
            $statusRaw === 'libur',
            $statusRaw === 'off'                  => $liburAtauOff,
            $statusRaw === 'skt'                  => 'Sakit',
            str_starts_with($statusRaw, 'c')      => 'Cuti',
            $statusRaw === 'imt',
            $statusRaw === 'ipa'                  => $isLiburDay ? $liburAtauOff : 'H',
            str_starts_with($statusRaw, 'i')      => 'Izin',
            default                               => '-',
        };
    }

    private function mapTitipanStatus(string $statusRaw): string
    {
        return match ($statusRaw) {
            'A' => 'Alfa',
            'C' => 'Cuti',
            'S' => 'Sakit',
            'I' => 'Izin',
            default => $statusRaw,
        };
    }
}
